# Changelog

All notable changes to kra-etims-sdk are documented here.

## [Unreleased]

### Added
- `openapi/taxid-v2.yaml`: OpenAPI 3.1 description of the integrator-facing `/v2`
  routes, checked by hand against the TaxID backend source: sales, credit notes
  (201 on success), items (list, register, deactivate, bulk import), customers,
  KRA reference data, device, stock (201 synced, 202 unproven, 422 rejected with the
  result), webhooks, request diagnostics, reports (date optional) and platform sessions.
  Not yet generated from the server's own export; compare with `/v3/api-docs` before
  publishing as authoritative.
- `js/`: TypeScript client (`taxid-etims` on npm, 0.1.0-alpha.1). Tax arithmetic and
  idempotent request bodies are checked byte for byte against this Python SDK via
  `js/tests/fixtures/parity.json`; every request is validated against the OpenAPI file.
  Includes webhook verification (`taxid-etims/webhooks`), tested against TaxID's
  published signature vectors.
- `php/`: PHP client (`linkd-taxid/taxid-etims`, 0.1.0-alpha.0) for PHP 8.1+, with no
  dependencies and exact decimal arithmetic without bcmath. Sale, credit note and item bodies
  are checked byte for byte against the Python parity fixture, and webhook verification
  against TaxID's signature vectors.
- `woocommerce/`: TaxID eTIMS for WooCommerce (0.1.0), a WordPress plugin built on the PHP
  client. It fiscalises paid orders in the background, stores each request before sending so
  retries never create a second receipt, turns refunds into credit notes, collects an
  optional buyer KRA PIN at checkout, and updates orders from verified webhooks.

### Fixed
- A 503 `SALES_NOT_ACCEPTED` response (the request reached a worker process, not the
  TaxID API) now raises `TIaaSUnavailableError` instead of `TIaaSAmbiguousStateError`.
  TaxID stored and sent nothing, so there is no outcome to reconcile; point `base_url`
  at the API origin.

## [0.9.0] - 2026-12-13

### Changed
- Platform branch clients refresh capabilities before expiry, share the manager's HTTP
  connection pool, and observe local revocation. Session errors expose SDK exceptions
  and `Retry-After` metadata.
- Delegated sales require an explicit `idempotency_key`. Preserve the same key for
  the original sale and its recovery lookups.

### Added
- Verify timestamped v1 signatures on inbound platform and branch webhooks
  with `verify_webhook_request`. The verifier checks the original bytes and
  timestamp, supports requiring v1, and exposes the authenticated event ID
  for sync and async deduplication lookups.
- Verify legacy TaxID webhook signatures and manage branch test deliveries,
  delivery history, failed-delivery retry and one-time signing secrets from
  sync and async clients.
- Typed withholding results for policy approval, refund review and remittance
  batches. The existing dictionary methods remain available.

### Deprecated
- `get_sale_status` and `get_sale_status_typed` use the `purchase_id` keyword
  in sync and async clients. The old `invc_no` keyword warns and keeps working.

### Development
- CI runs Ruff and mypy. The wheel smoke test surfaces dependency-install errors
  and limits how long pip can run.

## [0.8.3] - 2026-11-25

### Fixed
- The supplier gateway no longer resends an ambiguous mutation. An OSCU 503 under an
  idempotency key was retried up to three times although the original may have been
  applied; every `TIaaSAmbiguousStateError` now surfaces after one request.
- `etims queue flush` settles an accepted sale on a 404 only when the body is TaxID's
  own error (`status` `ERROR`, `code` `NOT_FOUND`). A 404 from a hosting edge or proxy,
  or with any other body, leaves the sale accepted and polling continues.

## [0.8.2] - 2026-11-25

**Release order:** the TaxID backend change (taxID#53) was deployed before this
release. This release reads the backend's worker codes (`WORKER_DEFERRED`,
`WORKER_STOPPING`) and 409 `code` fields that #53 adds or completes.

### Breaking changes
- httpx 0.25–0.27 are no longer supported: the minimum is now `httpx>=0.28`, so
  pip/uv refuse to install 0.8.2 alongside an older httpx. **Migration:** upgrade
  httpx to 0.28 or later together with the SDK. The SDK's request bytes already
  match httpx 0.28's JSON format (see the idempotency upgrade note under Fixed).
- A 503 is `KRAConnectivityTimeoutError` only when the body's code is
  `KRA_CONNECTIVITY_TIMEOUT` (the 24-hour offline ceiling). `WORKER_STOPPING` now
  raises `WorkerStoppingError` (retryable), an unrecognised 503 on a GET raises
  `TIaaSUnavailableError`, and on a mutation `MutationServiceUnavailableError`.
  0.8.1 raised `KRAConnectivityTimeoutError` for every 503 without `oscu_code`.
  **Migration:** if you used `except KRAConnectivityTimeoutError` to catch every
  503, also catch `TIaaSUnavailableError` (it covers `WorkerStoppingError` and
  `MutationServiceUnavailableError`). Put a handler for `TIaaSAmbiguousStateError`
  before it: an unrecognised 503 on a mutation may follow a commit, so inspect the
  original with the same idempotency key (`find_sale(operation_key=...)`) instead
  of resending. `WorkerStoppingError`/`WorkerDeferredError` (`retryable = True`)
  are safe to retry with the same key and body after `retry_after_seconds`.

### Fixed
- CLI `etims queue flush` classifies each result by the sale body: only `SIGNED`
  with CU invoice number, SDC id and signature is `success`; `PENDING_SYNC` is
  `accepted`; `NOT_SENT`/`FAILED` are `failed`; `OUTCOME_UNKNOWN`,
  `RECONCILIATION_REQUIRED` and unknown statuses are `outcome_unknown`.
- Later `etims queue flush` runs poll `get_sale_status` for `accepted` rows and
  never resubmit them; each settles to `success`, `failed` or `outcome_unknown`,
  or stays `accepted` while still `PENDING_SYNC`. Queue files from older SDKs keep
  working (a nullable `purchase_id` column is added on open). `etims queue status`
  shows the accepted count.
- HTTP 409 `IDEMPOTENT_RESULT_LOOKUP_REQUIRED`, `IDEMPOTENT_IDENTITY_UNAVAILABLE`
  and `IDEMPOTENCY_SCOPE_UNBOUND` (and 425 in-flight) raise
  `IdempotentOutcomeUnresolvedError`, a `TIaaSAmbiguousStateError` that is also a
  `KRAConflictError`, carrying the original idempotency key and code. On
  `issue_credit_note` they raise `CreditNoteOutcomeUnresolvedError`, which is both
  an `IdempotentOutcomeUnresolvedError` and a `CreditNoteConflictError`, so
  existing credit-note 409 handlers still match.
- `etims queue flush` keeps a row `pending` when the request was refused before
  processing (`WORKER_STOPPING`, `WORKER_DEFERRED`, HTTP 429, connection
  failure), so the next flush retries it; it was marked `failed` and never
  retried. Rejected rows stay `failed`.
- A 503 with `oscu_code` on a mutation raises `MutationOSCUUnavailableError`, an
  `OSCUUnavailableError` that is also a `TIaaSAmbiguousStateError`, with the
  idempotency key. **Migration:** as for `MutationServiceUnavailableError`, put an
  ambiguous-state handler before one that retries.
- `etims queue flush` marks an accepted row `outcome_unknown` when the status lookup
  returns 404; it was polled forever.
- A 422 `CREDIT_NOTE_QUANTITY_EXCEEDS_ORIGINAL` raises
  `CreditNoteQuantityExceedsOriginalError` (a `CreditNoteExceedsOriginalError` with
  `original_item_seq` and `remaining_quantity`); it raised a plain `KRAeTIMSError`.
- The supplier gateway retries HTTP 429 (nothing was processed), waiting at least
  the server's `Retry-After` (capped at 30 s) between attempts.
- The supplier gateway no longer resends a mutation after a server-side 503;
  `flush_offline_queue` marks HTTP 429 rows `retryable`.
- `etims pin validate` (TaxID path) shows the customer-lookup `status` and
  `taxpayerStatus` instead of an "Active" flag that route never returns.
- Request bodies are serialized by the SDK (compact separators, UTF-8, no NaN,
  insertion order) and sent as `application/json`, so the bytes TaxID hashes for
  idempotency no longer depend on the installed httpx version (0.27 vs 0.28).
  **Upgrade note:** this matches httpx 0.28's format. Under httpx 0.25–0.27 the
  previous SDK sent spaced, ASCII-escaped JSON, so retrying a key first sent from
  such an install returns 422 `IDEMPOTENCY_KEY_REUSED`. Settle in-flight
  (ambiguous) operations with `find_sale` before upgrading; never resubmit them
  under a new key.
- `GavaConnectClient` / `AsyncGavaConnectClient` serialize POST bodies the same
  way, instead of leaving it to httpx.
- `find_sale`, `get_sale_original`, `issue_credit_note` and the stock adjustment /
  stock master calls validate their results and carry `response_metadata`. Invalid
  mutation bodies raise `TIaaSAmbiguousStateError`, never a raw pydantic error.
  Return types are unchanged.
- A 503 is `KRAConnectivityTimeoutError` only for code `KRA_CONNECTIVITY_TIMEOUT`;
  other 503s without `oscu_code` raise `TIaaSUnavailableError` with the server code.
- An unrecognised 503 on a mutating request raises
  `MutationServiceUnavailableError`, both a `TIaaSUnavailableError` and a
  `TIaaSAmbiguousStateError`, with `retryable = False` and the original
  idempotency key: the original may have been applied. Reads still raise a plain
  `TIaaSUnavailableError`. If you catch `TIaaSUnavailableError` and retry, catch
  `TIaaSAmbiguousStateError` (or `MutationServiceUnavailableError`) first and
  inspect the original instead.
- `ZReportAlreadyIssuedError` is raised when the 409 code is in `code` or only in
  the legacy `error` field (which current backends send).
- `ZReportAlreadyIssuedError` is now also a `KRAConflictError` (with `code`
  `Z_REPORT_ALREADY_ISSUED`, `report_date` and the 409's `http_status` and
  `response_metadata`), so generic 409 handlers match it.
- Sync `lookup_pin` uses `/v2/etims/customers/lookup`, like the async client.

### Added
- `WorkerDeferredError` (403 `WORKER_DEFERRED`) and `WorkerStoppingError`
  (503 `WORKER_STOPPING`), both `FiscalWorkerUnavailableError` with
  `retryable = True`.
- `RateLimitError` for HTTP 429. Every `KRAeTIMSError` gains `retry_after_seconds`
  (the `Retry-After` header parsed as seconds or an HTTP-date; TaxID sends it on
  429, `WORKER_DEFERRED` and `WORKER_STOPPING`) and `code`, the server's error
  code on every HTTP error.
- `CreditNoteResult` and `SaleOriginalResult` models; `UnsupportedOperationError`;
  `CreditNoteOutcomeUnresolvedError`; `MutationServiceUnavailableError`.

### Deprecated
- `update_stock()` targets the legacy `/v2/etims/stock` route, which TaxID
  refuses (HTTP 501). It now warns and raises `UnsupportedOperationError` without
  sending a request; use `submit_stock_adjustment(..., idempotency_key=...)`.
- `check_compliance()` targets a route TaxID does not serve. It now warns and
  raises `UnsupportedOperationError` without sending a request; use
  `device_health()` or `lookup_customer()`.

### Documentation
- The README stock example, `examples/petrol_station_day.py` and
  `examples/javahouse_day.py` pass the `idempotency_key` that
  `submit_stock_adjustment` requires; as written they raised `ValueError`. A test
  runs the README snippet against a mock, and another checks every stock call in
  `examples/` and the docs passes a key.
- Polling `get_sale_status` with backoff is the supported way to follow a sale.
  Webhooks are optional, deployment-dependent, at-least-once and signed with a
  per-branch secret. The recovery example uses `find_sale()`.

## [0.8.1] - 2026-10-22

### Tests
- Cover sync/async platform session expiry, response validation, cache isolation,
  exchange denial/recovery and failed capability revocation retry.

### Documentation
- Document the supported session managers' TTL, refresh margin and server-owned
  revocation. No SDK runtime API or behavior changes.

## [0.8.0] - 2026-10-21

### Added
- Sync/async `submit_sale_typed` and `get_sale_status_typed` methods, response
  metadata, configurable HTTP timeouts and caller-owned transport injection.
  See [validated fiscal outcomes](docs/fiscal-outcomes.md).

### Changed
- Dictionary-returning sale and status methods now reject malformed fiscal
  responses, missing wire identity/state and incomplete `SIGNED` receipt evidence.
  Invalid successful sale responses raise `TIaaSAmbiguousStateError`; malformed
  status responses raise `KRAeTIMSError`. Response metadata is retained and
  mutations are not automatically replayed.

### Fixed
- CLI invoice output reads `/v2` receipt fields and only claims signing for
  `SIGNED` outcomes.

## [0.7.0] - 2026-10-16

### Added
- Sync and async API-key authentication without dummy OAuth credentials; explicit
  API keys and base URLs override environment defaults.
- Branch-key onboarding, VSCU/OSCU control-unit registration and recovery.
- Authorised invoicing, platform sessions, withholding accounting and assisted
  remittance operations, with matching sync and async clients.
- Retail, stock recovery and itemised correction workflows and examples.
- `KRAConflictError` for HTTP 409, with the server's error code in `.code`.

### Changed
- Default API URL is now `https://api.taxid.co.ke` (was `https://taxid-production.up.railway.app`).
  `TAXID_API_URL` and `base_url=` still override it.
- `CreditNoteExceedsOriginalError.remaining` and `.already_reversed` are `Decimal` (were the
  raw JSON numbers).

### Fixed
- Preserve source invoice numbers as `clientReference` for workspace lookup.
- Require explicit receipt evidence before queued signing results count as signed;
  ambiguous queue entries retain their mutation identity for reconciliation.
- A 409 on a sale (`FISCAL_DAY_CLOSED`, `ETIMS_NOT_INITIALIZED`) raised `CreditNoteConflictError`.
  It now raises `KRAConflictError`; `CreditNoteConflictError` is a subclass raised only for
  credit-note requests. Code that caught `CreditNoteConflictError` for sale conflicts must catch
  `KRAConflictError`.
- HTTP 425 (`IDEMPOTENT_REQUEST_IN_FLIGHT`) raised a generic `KRAeTIMSError`. It now raises
  `TIaaSAmbiguousStateError` with the idempotency key, so existing same-key retry handling applies.

## [0.6.1] - 2026-09-24

### Fixed
- `render_kra_qr_string()` raised `ValueError` on every real TaxID receipt. The
  middleware returns the signed QR payload as `kraQrPayload`; the helper only looked
  for `qrCode`, which only the test fixtures used. It now reads `kraQrPayload` first
  and still accepts `qrCode`.
- GavaConnect: KRA answers wrong consumer credentials with HTTP 400 and an empty body,
  not 401, so bad credentials surfaced as a raw `httpx.HTTPStatusError` instead of
  `GavaConnectAuthError`. Any 400/401/403 from the token endpoint now raises
  `GavaConnectAuthError`; other non-2xx responses and connection failures raise
  `GavaConnectError` instead of leaking `httpx` exceptions (sync and async).

## [0.6.0] - 2026-09-23

### Changed
- **Wire headers:** the API key is sent as `Authorization: Bearer <api_key>` and the
  idempotency key as `Idempotency-Key` (were `X-API-Key` / `X-TIaaS-Idempotency-Key`).
  **Deploy a middleware that accepts both before upgrading**; a server that reads only the
  legacy names returns 401 on every call.
- Error parsing reads both TaxID flat errors (`status`, `code`, `message`) and RFC 9457
  Problem Details (`type`, `title`, `status`, `detail`), and surfaces the machine `code` in
  401/403/404 and generic error messages.
- `calculate_item` derives VAT from the line total (`taxblAmt = totAmt / (1 + rate)`) instead of
  unit VAT × qty, and the single-band sale payload sends `taxAmount` computed on the receipt
  total. Amounts for `qty > 1` can change by cents; `qty = 1` is unchanged.
- `ItemDetail` rejects native `float` quantities and amounts (`Decimal`, `str` and `int` are
  accepted) and defaults `pkgUnitCd` to `"NT"`.

### Added
- Line discounts: `calculate_item(..., discount=)` / `discount_rate=`, and `dcAmt` / `dcRt` on
  `ItemDetail`, are sent as `items[].discount` / `items[].discountRate`. A discounted invoice
  uses the itemised path, so every line needs `itemClsCd`. `ItemDetail` validates
  `totAmt = qty × uprc − discount` and, when both are set, `dcAmt = round(qty × uprc × dcRt / 100, 2)`.
  Requires a TaxID middleware with line-discount support; an older server ignores the field
  and rejects the sale unless the discount is below its rounding tolerance.
- `flush_offline_queue` rows add `idempotency_key` plus, on success, `signed` and `sale_status`,
  and on error `error_type`, `ambiguous`, `retryable` and `exception`. Existing `status` values
  are unchanged. Async flush takes `concurrency=` (default 4, was a fixed 50).
- Gateway: bounded full-jitter retries for failures with no server-side effect, a generated
  idempotency key on `onboard_supplier()`, and float amounts rounded to cents with a
  `DeprecationWarning`.
- OpenTelemetry: the active trace context is injected into every request (W3C `traceparent` by
  default). Spans no longer carry `invoice.tin`; the idempotency key is exported only as
  `idempotency_key.sha256`.

### Fixed
- `client.reports`, `client.gateway` and OAuth token refresh raised `AttributeError` after the
  auth/init lock split.
- The middleware's 0.02 VAT tolerance rejected SDK-built sales from `qty = 6` upward (about 67% of
  sales with `qty <= 50`) because of per-unit VAT rounding.
- The sync and async clients classified the same transport failure differently. Now only
  connect/pool failures are "not sent"; a dropped mutation after send (including "server
  disconnected") and HTTP 502/504 on mutations raise `TIaaSAmbiguousStateError`.
- `flush_offline_queue` reported ambiguous outcomes as a plain `error` string, and
  `PENDING_SYNC`/`OUTCOME_UNKNOWN` as `success`.
- The gateway retry policy was inverted: connection-refused was never retried, while the
  24-hour VSCU ceiling was retried four times within seconds. `0.1 + 0.2` was sent as
  `"0.30000000000000004"`.
- Non-zero `dcRt`/`dcAmt` on an `ItemDetail` were silently dropped, signing the pre-discount
  total and overstating VAT. They are now transmitted (see Added, README "Discounts" and #31).

## [0.5.3] - 2026-07-17

### Changed
- **README hero rewritten** to lead with the provable positioning — sign a KRA
  eTIMS receipt in one call (no OAuth, no eTIMS internals, no tax math), and the
  neutral-infrastructure stance (we power your product, we never sell to your
  customers). Docs-only; no API or behaviour changes.

## [0.5.2] - 2026-07-16

### Fixed
- **`calculate_item()` default `pkg_unit_cd` was `"UNT"`, which the KRA VSCU
  rejects with error 913 ("Code value error [pkgUnitCd]")** — every itemised
  sale built with the default packaging-unit code failed to sign. The valid KRA
  packaging-unit code is `"NT"` (also the middleware's own default), now the
  SDK default. Callers who explicitly passed `pkg_unit_cd="NT"` are unaffected.

### Added
- **`examples/pos_basket_demo.py`** — end-to-end itemised POS demo: builds a
  mixed-band basket (Band A + Band B) with `calculate_item`, signs it live via
  `submit_sale`, and renders a fiscal receipt (per-band VAT breakdown, SCU
  signature block, QR) from the real signed response.

### Added
- **`bulk_import_items(csv_path)`** (sync + async) — multipart upload to the middleware's
  `POST /v2/etims/items/bulk-import` (Track C5). Per-row failures don't abort the upload;
  check `failed`/`results` on the returned dict rather than the HTTP status alone.
- **`get_sale_status(invc_no)`** (sync + async) — polls `GET /v2/etims/sales/{invcNo}/status`
  (Track C4), the fallback for a `submit_sale()` that returned 202 PENDING_SYNC when no
  webhook is configured or a delivery was missed. Raises `KRAeTIMSError` on 404 (no sale
  with that `purchaseId` for the authenticated tenant).
- **`OSCUUnavailableError`** — the middleware's `PurchaseService` can now sign through
  either VSCU or OSCU depending on a branch's `TenantDevice.controlUnitType` (TaxID
  V18 migration). OSCU is KRA-hosted and always-online-only — it has no 24-hour offline
  ceiling at all, unlike VSCU. A 503 from a transient OSCU failure is therefore not the
  same condition as `KRAConnectivityTimeoutError` and needed its own exception. Carries
  `oscu_code` (the raw KRA OSCU Spec v2.0 §4.18 result code, e.g. `"894"`) when the
  middleware's response body includes it.

### Fixed
- **Every 503 from TIaaS was raised as `KRAConnectivityTimeoutError`, unconditionally,
  without reading the response body** — correct for VSCU's 24-hour offline ceiling, wrong
  the moment a transient OSCU failure also returns 503. `_raise_for_503()` now checks the
  response body for an `oscu_code` property (set by the middleware's
  `GlobalExceptionHandler.handleOscuSigning`) and raises `OSCUUnavailableError` instead
  when present. Falls back to the historical behavior for any 503 without that marker —
  a bare 503 with no body, or a `vscu_code` body, is unaffected.
- **`examples/basic_invoice.py` demonstrated a dead auth path and non-existent response
  fields** — the constructor showed OAuth2 `client_id`/`client_secret` with no `api_key`,
  and `response['invoiceSignature']` / `response.get('rcptNo')` / `response.get('qrCode')`
  — none of which the middleware's sale response contains. Switched to the working
  `api_key` mode (matching `examples/javahouse_day.py`/`petrol_station_day.py`) and the
  real field names (`receiptSignature`, `cuInvoiceNumber`, `kraQrPayload`), confirmed
  against `PurchaseService.buildResponse` in the middleware.
- **README Track 3 / Async Client quickstarts showed the same dead OAuth2 path** — the
  middleware has no `/oauth/token` route at all (`_authenticate()`'s POST to
  `{base_url}/oauth/token` 401s/404s against the real server today). Quickstarts now use
  `api_key`; the Authentication section's Mode 2 example is annotated with this caveat.
- **`__version__` fallback string was `0.4.0`** — stale by one release; `pyproject.toml`
  is `0.5.0` (matches the latest PyPI release). Only affects the `importlib.metadata`
  lookup-failure fallback (e.g. running from source without installed package metadata).

## [0.5.1] - 2026-07-15

### Changed
- Published package metadata: added `[project.urls]` (Homepage, Documentation,
  Repository, Changelog) so the PyPI project page links to the docs and source
  instead of showing bare/`None` fields.

### Security / hygiene
- Removed a hardcoded real KRA taxpayer PIN from the example day-scripts, test
  fixtures, and the concurrent-stress harness; the stress script now reads the
  PIN from `SANDBOX_TIN`. Campaign/day transcripts (which embed real KRA receipt
  signatures) are no longer tracked and are git-ignored going forward.

## [0.5.0] — 2026-07-08

### Fixed
- **`save_item()` sent the wrong wire schema to the wrong path — HTTP 404/400 on every
  call** — the client POSTed the KRA-native `ItemSave` dump to `/v2/etims/item`
  (singular); the middleware's item registry lives at `POST /v2/etims/items` and expects
  `sku`/`itemNm`/`itemClsCd`/`taxTyCd`/`qty`/`unitPrice`. `save_item` now transmits
  `models.to_middleware_item_payload(...)` — the same wire-contract repair `submit_sale`
  received in 0.4.0. No call-site changes required.

### Added
- **`ItemSave.pkgUnitCd` / `qtyUnitCd` / `bcd`** — optional KRA unit codes (spec §4.5/§4.6)
  and barcode, passed through to the middleware registry (e.g. `qtyUnitCd="LTR"` for fuel
  sold by the litre). Middleware defaults both unit codes to `"U"` when omitted.
- **`pmtTyCd` transmitted on sales** — `SaleInvoice.pmtTyCd` (KRA spec §4.7: `01` cash,
  `05` card, `06` mobile money, …) now reaches the middleware and the signed VSCU
  receipt. Previously the middleware hardcoded `01` (cash) on every receipt.

### Changed
- **Mixed-band invoices are now supported (previously rejected client-side)** — the
  middleware books per-line tax bands as of V14, so `to_middleware_sale_payload` no longer
  raises `ValueError` on a mixed ticket. For a mixed invoice it emits the `items` array
  (each line under its own band) and omits the receipt-level `taxBand`; single-band
  invoices keep the flat payload unchanged. `ItemDetail` gains an optional `itemClsCd`
  (UN/CEFACT commodity code) that is **required on every line of a mixed-band invoice**.
  Verified live against the KRA sandbox (exempt bread + standard soda on one receipt).
- **Credit notes: over-reversal is now `422 CREDIT_NOTE_EXCEEDS_ORIGINAL`, not `409`** —
  the middleware permits multiple credit notes per receipt (V15) up to the reversible
  balance. New `CreditNoteExceedsOriginalError` (HTTP 422; carries `remaining` /
  `already_reversed`) is raised on over-reversal and is exported from the package root.
  `CreditNoteConflictError` is retained as the generic 409 carrier (still used by the
  Z-report path). Verified live against the KRA sandbox.

## [0.4.0] — 2026-07-07

### Fixed
- **`submit_sale()` sent the wrong wire schema — HTTP 400 on every call** — both sync and
  async clients were POSTing the raw KRA-native `SaleInvoice` dump to `/v2/etims/sale`,
  which the TIaaS middleware rejects (it expects its flat schema: `supplierPin`, `amount`,
  `invoiceDate`, …). Verified live 2026-07-04 against the deployed middleware. `submit_sale`
  now transmits `models.to_middleware_sale_payload(...)`. No call-site changes required —
  the `SaleInvoice` you construct is unchanged; only the bytes on the wire differ. This is
  the fix that produced the first real KRA-signed receipts through the SDK
  (`KRACU0300003881` NS, KRA sandbox).
- **`StockAdjustmentLine.pkgUnitCd` / `qtyUnitCd`** — now default to `NT` / `U`
  (KRA spec §4.5/§4.6 standard codes). `None` was rejected by middleware validation,
  making stock adjustments impossible without explicitly setting both on every line.
- **`ZReportAlreadyIssuedError` importable from package root** — the README-documented
  `from kra_etims import ZReportAlreadyIssuedError` previously raised `ImportError`;
  it is now exported from `kra_etims.__init__`.

### Changed
- **`CreditNoteConflictError` carries the conflicting receipt** — on a middleware 409 the
  exception now exposes `existing_credit_note_id` and `existing_cu_invoice_no` parsed from
  the response body, so callers can reference the already-issued credit note instead of
  re-parsing the error message.

### Documentation
- **Error reference corrected against live VSDC 2.0.6 sandbox evidence** (now at
  https://docs.taxid.co.ke/): duplicate-invoice replay on the VSCU path returns **899**,
  not 994 (994 idempotent-success semantics are OSCU-scoped); the 902 "device installed"
  response body is `data: null` — it does **not** return the existing `cmcKey`; the `"00"`
  success variant is marked unconfirmed (live VSDC 2.0.6 emits `"000"`); new FAQs cover
  real ONLINE-mode signing latency (~2s — use a ≥15s timeout), HTTP-200 error envelopes,
  and the `vsdcRcptPbctDate` field-name mismatch.

## [0.3.0] — 2026-04-29

Consolidates changes shipped across 0.2.0 (2026-04-04) and 0.3.0 (2026-04-29);
these releases were published without cutting changelog sections at the time.

### Added
- **GavaConnect direct transport** and the **`etims` CLI**
  (`pip install "taxid-etims[cli]"`, entry point `etims`) — the 0.3.0 headline features.

### Fixed
- **`examples/basic_invoice.py` tax band inversion** — all three example items had wrong
  bands and completely inverted comments. MacBook Pro was Band A (0% Exempt) with a comment
  claiming "16% VAT"; Diesel was Band B (16%) with a comment claiming "0% Zero-Rated"; Maize
  Flour was Band D (Non-VAT) with a comment claiming "0% Exempt". Corrected to Band B (laptop),
  Band A (maize flour), Band E (diesel). An ERP integrator copy-pasting this example would have
  submitted invoices with incorrect VAT band classifications to KRA.
- **`_KRA_SUCCESS_CODES` incomplete** — live KRA GavaConnect responses emit `resultCd="0"` and
  `"0000"` which were absent from the frozenset. Legitimate signed receipts were raising
  `KRAeTIMSError` on production traffic. Also added `"001"` (empty-list — no records match
  query) which is not an error but was previously raised as one, breaking day-one `syncData()`
  calls for newly onboarded devices.
- **`init_device.py` auth bypass removed** — a `DUMMY_INIT_TOKEN` injected directly into
  `client._access_token` was left in the initialization helper script from before API key auth
  was wired into the middleware. Replaced with a hard failure if neither `TAXID_API_KEY` nor
  OAuth2 credentials are set.

### Changed
- **`submit_sale()` idempotency key auto-generation** — if `idempotency_key` is omitted,
  both the sync and async clients now auto-generate `"{tin}:{invcNo}"` and emit a `UserWarning`
  at the call site (`stacklevel=2`). This ensures middleware deduplication is always active and
  prompts integrators to supply explicit keys. Callers passing an explicit key are unaffected.
- **Tax Band E advisory** — Band E documentation updated to flag that the Finance Act 2023
  (Kenya) may have changed the 8% petroleum rate. Use `ETIMS_TAX_RATE_E` env var to override;
  confirm the current rate with KRA at timsupport@kra.go.ke before using Band E on new items.

### Added
- **New result codes in `KRA_ERROR_MAP`:**
  - `"994"` → `KRADuplicateInvoiceError` (`is_idempotent_success=True`) — invoice already
    processed on a prior retry; receipt exists on KRA; do not resubmit with a new number.
  - `"901"` → `KRAeTIMSError` — device serial not approved; contact timsupport@kra.go.ke.
  - `"902"` → `KRADuplicateInvoiceError` — device already initialized; existing cmcKey valid;
    do not re-initialize.
  - `"921"` → `KRAeTIMSError` — VSCU sequence error; saveSales must precede saveInvoice.

### Fixed (Test Infrastructure)
- **`sys.modules.clear()` bomb removed from `test_phase2.py`** — `TestRenderKraQrString.test_generate_qr_bytes_raises_import_error_without_qrcode` previously called `sys.modules.clear()` in its `finally` block, destroying the entire module registry for the process. This caused `ModuleNotFoundError` in any test running in parallel (pytest-xdist, concurrent fixtures). Replaced with `monkeypatch.setitem(sys.modules, "qrcode", None)` — pytest restores the original value on test teardown with zero process-wide impact.
- **Float literals in financial test data replaced with `Decimal`** — `test_vscu_resilience.py`, `test_async.py`, and `test_schema.py` were constructing `SaleInvoice` objects with `totTaxblAmt=0.0`, `totTaxAmt=0.0`, `totAmt=0.0`. Float literals in financial fields silently validated the float ingestion path instead of the `Decimal("0.00")` path required by the SDK's own contract. All instances replaced with `Decimal("0.00")`.

### Added (Test Infrastructure)
- **`tests/conftest.py`** — shared pytest fixtures providing realistic KRA response envelopes. Replaces the `json={}` and `json={"status":"success"}` stubs that left response parsing untested. Includes `kra_success_response()`, `kra_empty_response()`, `kra_error_response()`, `kra_vscu_signing_response()` (with §6.23.8 QR format: `ddMMyyyy#HHmmss#cuNumber#cuReceiptNumber#internalData#signature`), and named fixtures for common scenarios.
- **`tests/test_schrodinger.py`** — Schrödinger's Invoice test suite covering the split-brain scenario where the VSCU JAR signs a receipt but the middleware DB commit fails: `ReadTimeout` on POST → `TIaaSAmbiguousStateError`; HTTP 500 on POST → `TIaaSAmbiguousStateError`; `ChunkedEncodingError` → `TIaaSAmbiguousStateError`; GET 500 → `TIaaSUnavailableError` (read-only, no signing side-effect); retry with same idempotency key sends `X-TIaaS-Idempotency-Key` for server-side deduplication.

### CI/CD (contributor-facing)
- **Python 3.13 added to test matrix** — `ci.yml` and `publish.yml` now test against
  3.10, 3.11, 3.12, and 3.13. The `pyproject.toml` classifier already claimed 3.13
  support; it is now verified by CI before every push and release.
- **Version consistency gate in publish workflow** — creating a GitHub release with a
  tag that does not exactly match the `version` field in `pyproject.toml` now fails the
  pipeline immediately, before any build or PyPI upload step. Bump `version` in
  `pyproject.toml` and retag the release if this check fails.
- **GitHub Actions pinned to commit SHA** — all workflow actions (`actions/checkout`,
  `actions/setup-python`, `actions/upload-artifact`, `actions/download-artifact`,
  `pypa/gh-action-pypi-publish`) are now pinned to their verified commit SHA rather than
  a mutable version tag. This closes the supply chain attack surface demonstrated by the
  March 2025 tj-actions incident.
- **Security scanning added to CI and publish gates** — `pip-audit` (dependency CVE
  check) and `bandit -r src/ -ll` (SAST, medium/high severity) now run on every push to
  `main` and as a required gate before the PyPI publish build step.

### Added
- **`ZReportAlreadyIssuedError`** — HTTP 409 on `get_daily_z()` now raises
  `ZReportAlreadyIssuedError` (subclass of `KRAeTIMSError`) instead of the generic
  `CreditNoteConflictError`. The VSCU day-reset command is irreversible (KRA TIS v2.0
  §21.6.1); callers can now distinguish a Z-report 409 (safe — already done, do not
  retry) from a credit note 409 (already reversed) without parsing the error message.
  `ZReportAlreadyIssuedError` carries a `report_date` attribute.

### Fixed
- **Band label inversion in `XReport` and `ZReport`** — `band_a` through `band_e`
  field comments were inverted vs KRA TIS v2.0 §4.1. `band_a` was labeled "16%
  Standard VAT"; the correct label is "Exempt (0%)". `band_b` is Standard VAT (16%).
  Confirmed from the official KRA TIS for OSCU/VSCU v2.0 (April 2023), p.8 receipt
  sample and p.10 credit note ("TOTAL B-16.00%"). **Field names are unchanged** —
  only comments corrected. Callers reading `band_b` for standard VAT were already
  correct; callers reading `band_a` expecting 16% figures were receiving exempt (0%)
  amounts.

### Removed
- **`sanitize_kra_url` decorator removed from `middleware.py`** — this decorator stripped
  whitespace from all string arguments to any decorated function, including business data
  fields (`buyer_name`, `item_description`). It was solving the wrong tier's problem: the
  KRA GavaConnect trailing-space URL bug is handled server-side by the TIaaS middleware's
  `TrailingSpaceInterceptor`. The decorator was never applied in `gateway.py` (dead code).
  If your code imports `sanitize_kra_url` from `kra_etims.middleware`, remove that import —
  no replacement is needed.

### Added
- **`ItemDetail.splyAmt`, `dcRt`, `dcAmt`** — supply amount, discount rate, and discount
  amount fields now present on `ItemDetail` with defaults of `Decimal("0.00")`. These
  mirror `ResolvedItemDto` in the TIaaS middleware and are required by the VSCU JAR's
  `salesList` contract for discounted line items. Non-discounted item construction is
  unchanged — all three fields default to zero.
- **`DataSyncRequest.lastReqDt` format validation** — Pydantic `@field_validator` now
  enforces the `YYYYMMDDHHmmss` (14-digit) format at the SDK boundary. The VSCU JAR
  returns error E31 on malformed `lastReqDt`; this catches it before the network call.

### Changed
- **`InvoiceBase.custNm` default** — changed from required (no default) to `"N/A"`.
  B2C (retail) invoices have no identifiable customer; previously callers got a Pydantic
  validation error instead of a usable default. Supply the actual name for B2B sales.
  Community implementations and the KRA eTIMS Lite UI use `"N/A"` as the de-facto
  standard for anonymous retail customers.
- **PyPI package renamed from `kra-etims-sdk` to `taxid-etims`** — the name
  `kra-etims-sdk` was registered by a third party before this project published.
  Install command is now `pip install taxid-etims`. The Python import is
  unchanged: `from kra_etims import ...` still works exactly as before.

### Added
- **Optional OpenTelemetry instrumentation** (`pip install "kra-etims-sdk[otel]"`) — adds
  `opentelemetry-api` as an optional dep. When installed, `submit_sale`,
  `issue_credit_note`, `flush_offline_queue`, and the core `_request` dispatcher emit
  named spans (`kra_etims.*`) compatible with any OTLP-capable backend (Jaeger, Tempo,
  Honeycomb, etc.). Without the extra the SDK is unchanged — every span call is a no-op
  context manager. Follows the [OTel library instrumentation spec](https://opentelemetry.io/docs/specs/otel/library-guidelines/):
  libraries depend only on the API, never the SDK.
- CI workflow (`.github/workflows/ci.yml`) — runs `pytest` across Python 3.10, 3.11, and
  3.12 on every push and PR to `main`
- PR template (`.github/pull_request_template.md`)
- `issue_credit_note()` — Category 7 credit note submission with `CreditNoteConflictError`
  raised on HTTP 409 (KRA prohibits duplicate credit notes per original invoice)
- `submit_stock_adjustment()` — Category 8 stock adjustment with typed
  `StockAdjustmentItem` payload
- `submit_reverse_invoice()` deprecated in favour of `issue_credit_note()`
- Error code reference site: https://linkd-taxid.github.io/kra-etims-sdk/
  Covers all 30 resultCd values including production codes absent from the official
  KRA OSCU Specification v2.0, with per-error HTML pages, JSON endpoint, FAQ, and
  sitemap for AI crawler indexing

### Fixed
- **Tax band inversion** — all Javadoc, type hints, and README examples had A=16%,
  B=0% which is backwards. Correct mapping:
  A=0% Exempt, B=16% Standard VAT, C=0% Zero-Rated, D=0% Non-VAT, E=8% Special Rate
- `_is_kra_success()` — replaced `lstrip("0")` trick with explicit frozenset
  `{"00", "000"}`. The old approach silently accepted any all-zero string. VSCU
  emits `"00"` not `"000"`; GavaConnect emits `"0000"`. Both were misclassified as
  failures by any check that only tested `== "000"`
- `resultCd 001` handling — was raising `KRAeTIMSError` on empty result sets from
  `selectTrnsPurchaseSummary` and stock queries. 001 is not an error; treat as `[]`
- `resultCd 994` on retry — offline queue flush was re-raising instead of treating
  as idempotent success; fixed in `flush_offline_queue`

### Changed
- `exceptions.py` module docstring expanded with critical integration facts and
  link to full result code reference
- `KRAeTIMSError` base class docstring includes reference URL for discoverability
  in IDE hover and generated SDK documentation

## [0.1.0] — 2026-03-01

### Added
- Initial release
- Sync client (`KRAeTIMSClient`) and async client (`AsyncKRAeTIMSClient`)
- Durable offline queue with PostgreSQL-backed `flush_offline_queue`
- `_KRA_SUCCESS_CODES` frozenset and `_is_kra_success()` helper
- Full exception taxonomy mapping KRA result codes to typed Python exceptions
- Category support: sales (OSCU + VSCU paths), purchases, stock, item registry,
  customer registry, branch management, notices
