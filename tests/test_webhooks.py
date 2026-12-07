import base64
import inspect
import json
from pathlib import Path

import pytest

from kra_etims import AsyncKRAeTIMSClient, KRAeTIMSClient
from kra_etims.exceptions import KRAAuthorizationError
from kra_etims.webhooks import verify_webhook_signature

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
