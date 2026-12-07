"""Legacy webhook signature verification and branch delivery operations."""
from __future__ import annotations

import base64
import hmac
import re
from datetime import datetime
from typing import TYPE_CHECKING
from urllib.parse import urlencode

from pydantic import BaseModel, ConfigDict, SecretStr

if TYPE_CHECKING:
    from .async_client import AsyncKRAeTIMSClient
    from .client import KRAeTIMSClient

_WEBHOOKS_PATH = "/v2/etims/webhooks"
_LEGACY_SIGNATURE = re.compile(r"sha256=[0-9a-f]{64}")


def verify_webhook_signature(
    raw_body: bytes, signature: str | None, secret_base64: str | SecretStr,
) -> bool:
    """Verify the legacy X-TIaaS-Signature header over the exact request bytes."""
    if signature is None or _LEGACY_SIGNATURE.fullmatch(signature) is None:
        return False
    if isinstance(secret_base64, SecretStr):
        secret_base64 = secret_base64.get_secret_value()
    try:
        key = base64.b64decode(secret_base64, validate=True)
    except ValueError:
        return False
    if len(key) != 32:
        return False
    expected = hmac.digest(key, raw_body, "sha256").hex()
    return hmac.compare_digest(expected, signature[7:])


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
