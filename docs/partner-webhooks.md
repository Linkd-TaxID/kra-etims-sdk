# Partner webhook onboarding

Ask the TaxID operator to confirm the webhook URL on the merchant's branch and
issue a grant for the correct environment. Use `webhooks:read` for delivery
history and `webhooks:write` for test and failed-delivery retry. See the
[platform sessions guide](authorised-operations.md) for scoped branch clients.

Use a non-delegated credential for the branch to call
`client.webhooks.signing_secret_status()` and, if no secret exists,
`client.webhooks.issue_signing_secret()`. Store the returned secret in your
secret store. It is returned only on issue or rotation. A branch admin can
rotate it, which immediately changes the signing key. Coordinate rotation
with the receiver. Delegated credentials cannot use the signing-secret routes.

Verify incoming requests before decoding the JSON or acting on the event.

```python
from kra_etims.webhooks import verify_webhook_signature

verified = verify_webhook_signature(
    raw_request_bytes,
    request_headers.get("X-TIaaS-Signature"),
    signing_secret,
)
```

Supply the exact bytes from the web framework. The helper decodes the Base64
key and compares the legacy HMAC in constant time. The legacy signature
covers the body. Process events idempotently using an identity from the
verified payload when available, and treat the event-ID header as unsigned.
The timestamped scheme and its event-ID deduplication hook will follow
middleware Phase 3 availability.

Call `client.webhooks.test()` to confirm your receiver verifies a
`webhook.test` delivery. Inspect `client.webhooks.deliveries(page=0, size=25)`
for history and use `client.webhooks.retry(delivery_id)` for a failed
delivery. These methods are also available on the async client with `await`.
Track the original sale with `find_sale(client_reference=...)` if a receipt
event is delayed. Delivery is optional and at least once.
