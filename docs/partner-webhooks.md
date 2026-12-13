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

## Verifying a request

Use the exact request bytes before parsing JSON. Supply a header mapping and
the Base64 signing secret for the destination. Both synchronous and
asynchronous handlers call the same verifier.

```python
from kra_etims.webhooks import verify_webhook_request

verified = verify_webhook_request(raw_request_bytes, request_headers, signing_secret)
```

Pass `require_v1=True` for [platform callbacks](../README.md#verifying-receipt-callbacks)
and for branches that have finished migrating to v1. Use the platform's
own signing secret for the platform destination. Either `X-TaxID-Signature`
or `X-TaxID-Timestamp` triggers v1 verification. A missing, stale or
invalid v1 signature fails even if the legacy signature is valid. Reject
the request when the verifier raises `WebhookVerificationError`.

Set `tolerance_seconds` to change the default 300-second window in either
direction. Tests can inject a `clock` that returns Unix seconds. The
[middleware signing vectors](../tests/fixtures/webhook-signatures.json)
include the exact body encoded as Base64 and the headers. Use each
vector's timestamp as the reference clock.

## Handling retries

After verification, `verified.event_id` contains the UUID authenticated by
v1. For legacy callbacks it is `None`. Use an identity from the verified
body for legacy deduplication when available.

For v1, `verified.is_duplicate(already_processed)` or
`await verified.is_duplicate_async(already_processed)` calls your lookup
with the authenticated ID. Return 2xx if it has an already committed
processing result. Concurrent requests can both miss the lookup. Use a
unique key scoped to the subscription and record the event ID in the same
transaction as the processing result. Retain the record for as long as you
accept manual retries. TaxID keeps the same ID and signs each attempt with
a fresh timestamp.

## Testing and retrying deliveries

Call `client.webhooks.test()` to confirm your receiver verifies a
`webhook.test` delivery. Inspect `client.webhooks.deliveries(page=0, size=25)`
for history and use `client.webhooks.retry(delivery_id)` for a failed
delivery. These methods are also available on the async client with `await`.
Track the original sale with `find_sale(client_reference=...)` if a receipt
event is delayed. Delivery is optional and at least once.
