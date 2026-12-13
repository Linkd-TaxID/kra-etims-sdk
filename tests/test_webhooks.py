import base64
import inspect
import json
from pathlib import Path
from unittest.mock import AsyncMock, Mock

import httpx
import pytest
from pydantic import SecretStr

from kra_etims import AsyncKRAeTIMSClient, KRAeTIMSClient
from kra_etims.exceptions import KRAAuthorizationError, WebhookVerificationError
from kra_etims.webhooks import verify_webhook_request, verify_webhook_signature

# Imported from Linkd-TaxID/taxID@c7fdf3e0f42560dd7cb98918f1ac7cae19f0069a
# (src/test/resources/webhook-signatures.json).
VECTORS = json.loads((Path(__file__).parent / "fixtures" / "webhook-signatures.json").read_text())
BASE_URL = "https://taxid.test"
WEBHOOKS_URL = BASE_URL + "/v2/etims/webhooks"


@pytest.mark.parametrize("vector", VECTORS)
def test_middleware_legacy_signature_covers_the_exact_body(vector):
    body = base64.b64decode(vector["bodyBase64"])
    signature = vector["headers"]["X-TIaaS-Signature"]
    secret = vector["secretBase64"]
    assert verify_webhook_signature(body, signature, secret)
    assert not verify_webhook_signature(body + b" ", signature, secret)
    assert not verify_webhook_signature(body, signature, base64.b64encode(b"Z" * 32).decode())
    assert not verify_webhook_signature(body, signature, base64.b64encode(b"short").decode())
    assert not verify_webhook_signature(body, signature, secret + "!")
    assert not verify_webhook_signature(body, signature + ", " + signature, secret)
    assert not verify_webhook_signature(body, vector["headers"]["X-TaxID-Signature"], secret)
    assert not verify_webhook_signature(body, None, secret)


@pytest.fixture
def signed_request():
    vector = VECTORS[0]
    return (
        base64.b64decode(vector["bodyBase64"]),
        vector["headers"].copy(),
        vector["secretBase64"],
        int(vector["headers"]["X-TaxID-Timestamp"]),
    )


@pytest.mark.parametrize("vector", VECTORS)
def test_v1_verifies_middleware_vectors(vector):
    headers = vector["headers"]
    verified = verify_webhook_request(
        base64.b64decode(vector["bodyBase64"]),
        {name.lower(): value for name, value in headers.items()},
        SecretStr(vector["secretBase64"]),
        clock=lambda: int(headers["X-TaxID-Timestamp"]),
    )
    assert verified.signature_version == "v1"
    assert verified.event_id == headers["X-TaxID-Event-Id"]


def test_v1_only_platform_callback_checks_for_duplicate(signed_request):
    body, headers, secret, timestamp = signed_request
    del headers["X-TIaaS-Signature"]
    verified = verify_webhook_request(
        body, httpx.Headers(headers), secret, require_v1=True, clock=lambda: timestamp,
    )
    has_processed = Mock(side_effect=[False, True])
    assert not verified.is_duplicate(has_processed)
    assert verified.is_duplicate(has_processed)
    assert has_processed.call_count == 2
    has_processed.assert_called_with(headers["X-TaxID-Event-Id"])


async def test_async_receiver_checks_only_authenticated_event_ids(signed_request):
    body, headers, secret, timestamp = signed_request
    has_processed = AsyncMock(return_value=True)
    verified = verify_webhook_request(body, headers, secret, clock=lambda: timestamp)
    assert await verified.is_duplicate_async(has_processed)
    has_processed.assert_awaited_once_with(headers["X-TaxID-Event-Id"])

    del headers["X-TaxID-Signature"], headers["X-TaxID-Timestamp"]
    legacy = verify_webhook_request(body, headers, secret)
    assert legacy.signature_version == "legacy"
    assert legacy.event_id is None
    assert not await legacy.is_duplicate_async(has_processed)
    assert has_processed.await_count == 1


def test_platform_requires_v1_even_with_a_valid_legacy_signature(signed_request):
    body, headers, secret, _ = signed_request
    del headers["X-TaxID-Signature"], headers["X-TaxID-Timestamp"]
    with pytest.raises(WebhookVerificationError):
        verify_webhook_request(body, headers, secret, require_v1=True)


@pytest.mark.parametrize(
    "name", ["X-TaxID-Signature", "X-TaxID-Timestamp", "X-TaxID-Event-Id"],
)
def test_incomplete_v1_never_falls_back_to_legacy(signed_request, name):
    body, headers, secret, timestamp = signed_request
    del headers[name]
    with pytest.raises(WebhookVerificationError):
        verify_webhook_request(body, headers, secret, clock=lambda: timestamp)


@pytest.mark.parametrize(
    ("name", "value"),
    [
        ("X-TaxID-Signature", "v2=" + "a" * 64),
        ("X-TaxID-Signature", "v1=" + "a" * 64),
        ("X-TaxID-Timestamp", " 1796600000"),
        ("X-TaxID-Timestamp", "9" * 5000),
        ("X-TaxID-Event-Id", "b52b1ab6-83c7-4c61-bcfd-0aa00fc6bbdf"),
        ("X-TaxID-Event-Id", "B52B1AB6-83C7-4C61-BCFD-0AA00FC6BBDE"),
    ],
)
def test_invalid_v1_never_falls_back_to_legacy(signed_request, name, value):
    body, headers, secret, timestamp = signed_request
    headers[name] = value
    with pytest.raises(WebhookVerificationError):
        verify_webhook_request(body, headers, secret, clock=lambda: timestamp)


@pytest.mark.parametrize("combine", [False, True])
def test_v1_rejects_repeated_signing_headers(signed_request, combine):
    body, headers, secret, timestamp = signed_request
    duplicate = {**headers, "x-taxid-event-id": headers["X-TaxID-Event-Id"]}
    with pytest.raises(WebhookVerificationError):
        verify_webhook_request(
            body, httpx.Headers(duplicate) if combine else duplicate, secret, clock=lambda: timestamp,
        )


def test_v1_rejects_a_tampered_body_and_timestamp(signed_request):
    body, headers, secret, timestamp = signed_request
    with pytest.raises(WebhookVerificationError):
        verify_webhook_request(body + b"\n", headers, secret, clock=lambda: timestamp)
    headers["X-TaxID-Timestamp"] = str(timestamp + 1)
    with pytest.raises(WebhookVerificationError):
        verify_webhook_request(body, headers, secret, clock=lambda: timestamp)


@pytest.mark.parametrize("offset", [-300, 300])
def test_v1_accepts_tolerance_boundary_in_both_directions(signed_request, offset):
    body, headers, secret, timestamp = signed_request
    verified = verify_webhook_request(body, headers, secret, clock=lambda: timestamp + offset)
    assert verified.event_id == headers["X-TaxID-Event-Id"]


@pytest.mark.parametrize("offset", [-301, 301])
def test_stale_or_future_v1_requires_configured_tolerance(signed_request, offset):
    body, headers, secret, timestamp = signed_request

    def clock():
        return timestamp + offset

    with pytest.raises(WebhookVerificationError):
        verify_webhook_request(body, headers, secret, clock=clock)
    assert verify_webhook_request(
        body, headers, secret, clock=clock, tolerance_seconds=301,
    ).signature_version == "v1"


@pytest.mark.parametrize("tolerance", [-1, float("inf"), float("nan")])
def test_v1_rejects_invalid_tolerance(signed_request, tolerance):
    body, headers, secret, timestamp = signed_request
    with pytest.raises(ValueError, match="tolerance"):
        verify_webhook_request(body, headers, secret, clock=lambda: timestamp, tolerance_seconds=tolerance)


@pytest.mark.parametrize("key", [b"short key", b"Z" * 32])
def test_v1_requires_the_correct_32_byte_key(signed_request, key):
    body, headers, _, timestamp = signed_request
    with pytest.raises(WebhookVerificationError):
        verify_webhook_request(body, headers, base64.b64encode(key).decode(), clock=lambda: timestamp)


@pytest.mark.parametrize("async_mode", [False, True])
async def test_branch_webhook_operations(httpx_mock, async_mode):
    delivery = {
        "id": 42, "eventType": "webhook.test", "status": "FAILED", "attemptCount": 3,
        "payloadSha256": "a" * 64, "lastError": "test receiver unavailable",
        "parentDeliveryId": None, "createdAt": "2026-12-01T06:00:00Z", "completedAt": None,
    }
    status = {"configured": False, "createdAt": None, "rotatedAt": None}
    secret = VECTORS[0]["secretBase64"]
    httpx_mock.add_response(method="GET", url=WEBHOOKS_URL + "/signing-secret", json=status)
    httpx_mock.add_response(
        method="POST", url=WEBHOOKS_URL + "/signing-secret",
        json={"secret": secret, "algorithm": "HmacSHA256", "signatureHeader": "X-TIaaS-Signature",
              "createdAt": delivery["createdAt"], "rotatedAt": None},
    )
    httpx_mock.add_response(method="POST", url=WEBHOOKS_URL + "/test", json=delivery)
    httpx_mock.add_response(
        method="GET", url=WEBHOOKS_URL + "/deliveries?page=2&size=5",
        json={"content": [delivery], "number": 2, "size": 5, "totalElements": 11, "totalPages": 3},
    )
    httpx_mock.add_response(
        method="POST", url=WEBHOOKS_URL + "/deliveries/42/retry",
        json={**delivery, "id": 43, "status": "DELIVERED", "parentDeliveryId": 42},
    )
    client_type = AsyncKRAeTIMSClient if async_mode else KRAeTIMSClient
    client = client_type(api_key="branch-credential", base_url=BASE_URL)
    webhooks = client.webhooks

    async def wait(result):
        return await result if inspect.isawaitable(result) else result

    try:
        assert not (await wait(webhooks.signing_secret_status())).configured
        issued = await wait(webhooks.issue_signing_secret())
        assert secret not in repr(issued)
        assert issued.secret.get_secret_value() == secret
        assert await wait(webhooks.test()) == (await wait(webhooks.deliveries(page=2, size=5))).content[0]
        assert (await wait(webhooks.retry(42))).parentDeliveryId == 42
    finally:
        if async_mode:
            await client.aclose()
        else:
            client.close()
    assert all("Idempotency-Key" not in r.headers for r in httpx_mock.get_requests())


def test_delegated_secret_access_uses_middleware_authorization(httpx_mock):
    httpx_mock.add_response(
        method="POST", url=WEBHOOKS_URL + "/signing-secret", status_code=403,
        json={"status": "ERROR", "code": "INSUFFICIENT_SCOPE", "message": "Scope denied"},
    )
    with KRAeTIMSClient(api_key="delegated-credential", base_url=BASE_URL) as client:
        with pytest.raises(KRAAuthorizationError) as denied:
            client.webhooks.issue_signing_secret()
        assert denied.value.code == "INSUFFICIENT_SCOPE"
