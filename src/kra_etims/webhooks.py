"""Webhook request verification and branch delivery operations."""
from __future__ import annotations

import base64
import hmac
import math
import re
import time
from collections.abc import Awaitable, Callable, Mapping
from dataclasses import dataclass
from datetime import datetime
from typing import TYPE_CHECKING, Literal
from urllib.parse import urlencode

from pydantic import BaseModel, ConfigDict, SecretStr

from .exceptions import WebhookVerificationError

if TYPE_CHECKING:
    from .async_client import AsyncKRAeTIMSClient
    from .client import KRAeTIMSClient

_WEBHOOKS_PATH = "/v2/etims/webhooks"
_LEGACY_SIGNATURE = re.compile(r"sha256=[0-9a-f]{64}")
_V1_SIGNATURE = re.compile(r"v1=[0-9a-f]{64}")
_UNIX_SECONDS = re.compile(r"(?:0|[1-9][0-9]{0,18})")
_EVENT_ID = re.compile(r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}")
_LEGACY_HEADER = "x-tiaas-signature"
_SIGNATURE_HEADER = "x-taxid-signature"
_TIMESTAMP_HEADER = "x-taxid-timestamp"
_EVENT_ID_HEADER = "x-taxid-event-id"
_SIGNING_HEADERS = {_LEGACY_HEADER, _SIGNATURE_HEADER, _TIMESTAMP_HEADER, _EVENT_ID_HEADER}


def _decode_signing_secret(secret_base64: str | SecretStr) -> bytes | None:
    if isinstance(secret_base64, SecretStr):
        secret_base64 = secret_base64.get_secret_value()
    try:
        key = base64.b64decode(secret_base64, validate=True)
    except ValueError:
        return None
    return key if len(key) == 32 else None


def verify_webhook_signature(
    raw_body: bytes, signature: str | None, secret_base64: str | SecretStr,
) -> bool:
    """Verify the legacy X-TIaaS-Signature header over the exact request bytes."""
    if signature is None or _LEGACY_SIGNATURE.fullmatch(signature) is None:
        return False
    key = _decode_signing_secret(secret_base64)
    if key is None:
        return False
    expected = hmac.digest(key, raw_body, "sha256").hex()
    return hmac.compare_digest(expected, signature[7:])


@dataclass(frozen=True)
class VerifiedWebhook:
    """The accepted signature version and the v1-authenticated event ID."""

    signature_version: Literal["v1", "legacy"]
    event_id: str | None = None

    def is_duplicate(self, has_processed: Callable[[str], bool]) -> bool:
        """Check whether this signed event ID has an already committed result."""
        return self.event_id is not None and has_processed(self.event_id)

    async def is_duplicate_async(self, has_processed: Callable[[str], Awaitable[bool]]) -> bool:
        """Check for an already committed result using an async lookup."""
        return self.event_id is not None and await has_processed(self.event_id)


def _signing_headers(headers: Mapping[str, str]) -> dict[str, str]:
    normalized = {}
    for name, value in headers.items():
        name = name.lower()
        if name not in _SIGNING_HEADERS:
            continue
        if name in normalized or "," in value:
            raise WebhookVerificationError("Repeated webhook signing header")
        normalized[name] = value
    return normalized


def verify_webhook_request(
    raw_body: bytes,
    headers: Mapping[str, str],
    secret_base64: str | SecretStr,
    *,
    require_v1: bool = False,
    tolerance_seconds: float = 300,
    clock: Callable[[], float] = time.time,
) -> VerifiedWebhook:
    """Authenticate an inbound webhook over its original request bytes.

    Header names are case-insensitive. A v1 signature or timestamp header
    requires all three v1 headers and successful v1 verification. Use
    ``require_v1=True`` for platform callbacks and branches that require v1.
    The clock returns Unix seconds. Verification does no I/O.

    Raises WebhookVerificationError on missing, invalid, or stale signatures.
    """
    signing_headers = _signing_headers(headers)
    if not require_v1 and _SIGNATURE_HEADER not in signing_headers and _TIMESTAMP_HEADER not in signing_headers:
        if not verify_webhook_signature(raw_body, signing_headers.get(_LEGACY_HEADER), secret_base64):
            raise WebhookVerificationError("Invalid or missing legacy webhook signature")
        return VerifiedWebhook("legacy")

    signature = signing_headers.get(_SIGNATURE_HEADER)
    timestamp = signing_headers.get(_TIMESTAMP_HEADER)
    event_id = signing_headers.get(_EVENT_ID_HEADER)
    if not signature or not timestamp or not event_id:
        raise WebhookVerificationError("Missing v1 webhook signing header")
    if not (
        _V1_SIGNATURE.fullmatch(signature)
        and _UNIX_SECONDS.fullmatch(timestamp)
        and _EVENT_ID.fullmatch(event_id)
    ):
        raise WebhookVerificationError("Malformed v1 webhook signing header")

    if not math.isfinite(tolerance_seconds) or tolerance_seconds < 0:
        raise ValueError("Webhook timestamp tolerance must be finite and nonnegative")
    now = clock()
    if not math.isfinite(now):
        raise ValueError("Webhook clock must return finite Unix seconds")
    if abs(now - int(timestamp)) > tolerance_seconds:
        raise WebhookVerificationError("Webhook timestamp is outside the allowed tolerance")

    key = _decode_signing_secret(secret_base64)
    if key is None:
        raise WebhookVerificationError("Invalid webhook signing secret")
    signed = hmac.new(key, f"{timestamp}.{event_id}.".encode("ascii"), "sha256")
    signed.update(raw_body)
    if not hmac.compare_digest(signed.hexdigest(), signature[3:]):
        raise WebhookVerificationError("Invalid v1 webhook signature")
    return VerifiedWebhook("v1", event_id)


class WebhookDelivery(BaseModel):
    id: int
    eventType: str
    status: str
    attemptCount: int
    payloadSha256: str
    lastError: str | None = None
    parentDeliveryId: int | None = None
    createdAt: datetime
    completedAt: datetime | None = None


class WebhookDeliveryPage(BaseModel):
    content: list[WebhookDelivery]
    number: int
    size: int
    totalElements: int
    totalPages: int


class WebhookSigningSecretStatus(BaseModel):
    configured: bool
    createdAt: datetime | None = None
    rotatedAt: datetime | None = None


class WebhookSigningSecret(BaseModel):
    model_config = ConfigDict(hide_input_in_errors=True)

    secret: SecretStr
    algorithm: str
    signatureHeader: str
    createdAt: datetime
    rotatedAt: datetime | None = None


class WebhookInterface:
    def __init__(self, client: KRAeTIMSClient):
        self._client = client

    def test(self) -> WebhookDelivery:
        """Send a signed webhook.test to the authenticated branch's configured URL."""
        return WebhookDelivery.model_validate(self._client._request("POST", f"{_WEBHOOKS_PATH}/test"))

    def deliveries(self, *, page: int = 0, size: int = 25) -> WebhookDeliveryPage:
        """Read a zero-indexed page of delivery history for the authenticated branch."""
        query = urlencode({"page": page, "size": size})
        data = self._client._request("GET", f"{_WEBHOOKS_PATH}/deliveries?{query}")
        return WebhookDeliveryPage.model_validate(data)

    def retry(self, delivery_id: int) -> WebhookDelivery:
        """Ask TaxID to retry one failed delivery."""
        data = self._client._request("POST", f"{_WEBHOOKS_PATH}/deliveries/{delivery_id}/retry")
        return WebhookDelivery.model_validate(data)

    def signing_secret_status(self) -> WebhookSigningSecretStatus:
        """Read signing configuration using a non-delegated branch credential."""
        data = self._client._request("GET", f"{_WEBHOOKS_PATH}/signing-secret")
        return WebhookSigningSecretStatus.model_validate(data)

    def issue_signing_secret(self) -> WebhookSigningSecret:
        """Issue the branch secret once. Rotating an existing secret requires branch admin."""
        data = self._client._request("POST", f"{_WEBHOOKS_PATH}/signing-secret")
        return WebhookSigningSecret.model_validate(data)


class AsyncWebhookInterface:
    def __init__(self, client: AsyncKRAeTIMSClient):
        self._client = client

    async def test(self) -> WebhookDelivery:
        """Send a signed webhook.test to the authenticated branch's configured URL."""
        data = await self._client._request("POST", f"{_WEBHOOKS_PATH}/test")
        return WebhookDelivery.model_validate(data)

    async def deliveries(self, *, page: int = 0, size: int = 25) -> WebhookDeliveryPage:
        """Read a zero-indexed page of delivery history for the authenticated branch."""
        query = urlencode({"page": page, "size": size})
        data = await self._client._request("GET", f"{_WEBHOOKS_PATH}/deliveries?{query}")
        return WebhookDeliveryPage.model_validate(data)

    async def retry(self, delivery_id: int) -> WebhookDelivery:
        """Ask TaxID to retry one failed delivery."""
        data = await self._client._request("POST", f"{_WEBHOOKS_PATH}/deliveries/{delivery_id}/retry")
        return WebhookDelivery.model_validate(data)

    async def signing_secret_status(self) -> WebhookSigningSecretStatus:
        """Read signing configuration using a non-delegated branch credential."""
        data = await self._client._request("GET", f"{_WEBHOOKS_PATH}/signing-secret")
        return WebhookSigningSecretStatus.model_validate(data)

    async def issue_signing_secret(self) -> WebhookSigningSecret:
        """Issue the branch secret once. Rotating an existing secret requires branch admin."""
        data = await self._client._request("POST", f"{_WEBHOOKS_PATH}/signing-secret")
        return WebhookSigningSecret.model_validate(data)
