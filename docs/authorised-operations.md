# Authorised creator invoicing and operator evidence

Requires additive TaxID V41/remittance routes. Ordinary sales must have `invoice.tin`
equal to the taxpayer on the selected creator grant. Use a separate platform grant/client
for fee invoices, and separate stable source/idempotency keys. Keep gross creator supply,
fee, withholding and payout distinct. Retain mandate evidence before an operator issues
a grant; the SDK never supplies a taxpayer identity to session acquisition.

```python
from kra_etims.platform_sessions import PlatformSessions

with PlatformSessions(platform_secret, base_url=taxid_url) as sessions:
    with sessions.branch_client(creator_grant, environment="SANDBOX",
                                scopes={"sale:create"}) as creator:
        creator.submit_sale(creator_invoice, idempotency_key=creator_source_key)
    with sessions.branch_client(platform_grant, environment="SANDBOX",
                                scopes={"sale:create"}) as platform:
        platform.submit_sale(fee_invoice, idempotency_key=fee_source_key)
```

`AsyncPlatformSessions` has the same API with awaited methods. Use one manager per partner
credential and TaxID URL, and one event loop per async manager. Branch clients share the
manager's HTTP connection pool. Finish outstanding requests before closing the manager.
Closing a branch client leaves the shared pool open. Closing the manager closes the pool
and invalidates its clients locally. Remote capabilities expire or can be revoked by ID.

The manager caches the exact grant, environment and scopes. It requests a 900-second TTL
and checks the returned identity and timezone-aware expiry. Branch clients obtain a new
capability before sending a request when 30 seconds or less remain. Concurrent callers
for one grant share its lock. Other grants can mint independently. Session requests
raise the SDK's auth, authorization, rate-limit or availability errors, with
`retry_after_seconds` when TaxID supplies a delay. Each fiscal request is sent once.

`session()` returns a snapshot whose token is masked in its representation. Use
`branch_client()` for automatic refresh. The platform credential is scoped to the session
endpoints. Supply a stable, explicit `idempotency_key` for every delegated sale. For
pending work, track the original key with each invoice and submit or inspect it
individually. `flush_offline_queue()` derives its keys and is only for direct branch keys.

`revoke(capability_id)` invalidates clients for the known grant in that manager before
sending the request. If the request fails, repeat it with the same ID to confirm remote
revocation. A request already authorized may finish. An operator revokes an entire grant
server-side, affecting all processes. Call `invalidate_grant(grant_id)` on notified
managers to immediately drop cached capabilities and disable local access for the grant.

## Assisted remittance

Use `client.withholding.prepare_remittance(receipt_id, RemittanceExport(...))`,
`get_remittance(receipt_id)` and `remittance_action(receipt_id, RemittanceTransition(...))`.
Async parity is available. Models live in `kra_etims.remittance`. Money uses exact Decimal
or decimal strings, never float. Operation IDs are stable retry identities; reading and
retrying identical content returns the current case, while changed content returns 409.

The immutable JSON export is an **internal review record**, not an official iTax template.
Supply withholdee PIN, externally assessed amount, actual deduction evidence/date,
assessment-decision reference and an operator-reviewed due date/holiday evidence.
Production calculation/deduction remains unconfigured; this does not authorise the SDK
to make a legal determination. Production evidence mutations require a provisioned,
tenant-bound ROLE_ADMIN credential with active operator subject. Automatically minted
SDK capabilities do not satisfy this operator requirement. Sandbox delegation uses
withholding:read/write; approval uses the separate withholding:approve scope.

Order: export → REVIEW → APPROVE → RECORD_EVIDENCE → RECONCILE → RECORD_CERTIFICATE.
The approver differs from preparer/reviewer. Approval is routed to `/approval`, other
actions to `/actions`. Evidence and reconciliation amounts must match the approved export.
Payment/certificate references cannot be reused for another case in the same branch and
environment. Optional attachmentReference and attachmentSha256 must be supplied together.
TaxID stores only these references and supplied hashes; it does not upload, fetch or
independently verify attachments. Reviewed exports do not execute payments or filings.

Responses retain `automaticKraRemittance=False`, `evidenceVerification=SUPPLIED_UNVERIFIED`
and `CERTIFICATE_RECORDED_UNVERIFIED`. `reconciledSuppliedEvidence` means internal matching
of operator-supplied evidence, not verified KRA remittance. The separate withholding ledger
retains its original response contract and zero authoritative remitted amount.
Cancellation is terminal and only before payment evidence. Refunds block subsequent
progression until external adjustment handling; no tax release or netting is inferred.
One case per receipt; partial remittances and shared payment allocations are unsupported.

Reverse invoicing remains gated even when the feature flag is enabled: no verified
reverse contract or supplier secondary-device adapter exists. Official WHT filing,
payment and certificate contracts also remain unverified for this integration.
Assess the exact integration, legal, device and approval prerequisites before production use.
