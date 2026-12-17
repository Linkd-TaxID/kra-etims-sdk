# taxid-etims (TypeScript)

TypeScript client for [TaxID](https://taxid.co.ke), fiscal receipt infrastructure for
KRA eTIMS. For POS, ERP and accounting software written in Node, Deno, Bun or the browser.

Current invited access simulates receipt workflows; it issues no fiscal invoices and
makes no KRA submissions. `SIGNED` from the simulator is not KRA acceptance.

```bash
npm install taxid-etims
```

Node 18+ (uses the built-in `fetch`). ESM and CommonJS. One runtime dependency
(`big.js`) for exact decimal arithmetic.

This is a port of the Python SDK in this repository. Tax arithmetic and request bodies
are checked against it byte for byte (`tests/parity.test.ts`). TaxID hashes the request
body under an `Idempotency-Key`, so a sale first sent from Python can be retried from
TypeScript, and the reverse, without `IDEMPOTENCY_KEY_REUSED`.

## Quickstart

```ts
import { TaxIDClient, calculateItem, buildInvoiceTotals, AmbiguousStateError } from 'taxid-etims'

const client = new TaxIDClient({
  apiKey: process.env.TAXID_API_KEY,   // branch API key from your workspace
  baseUrl: process.env.TAXID_API_URL,  // your workspace's API origin
})

const items = [calculateItem('Consulting', 'SRV-001', '5800', 'B')] // 5800 incl. 16% VAT
const invoice = {
  tin: 'A000123456B', bhfId: '00', invcNo: 'INV-0001',
  confirmDt: '20261207145500',                 // yyyyMMddHHmmss
  itemList: items, ...buildInvoiceTotals(items),
}

try {
  const receipt = await client.submitSale(invoice, { idempotencyKey: 'INV-0001' })
  receipt.status            // 'SIGNED' | 'PENDING_SYNC' | ...
  receipt.cuInvoiceNumber, receipt.kraQrPayload
} catch (error) {
  if (error instanceof AmbiguousStateError) {
    // Outcome unknown. Look the original up; never resend under a new key.
    await client.findSale({ operationKey: 'INV-0001' })
  }
  throw error
}
```

`PENDING_SYNC` is accepted, not signed: poll `getSaleStatus(purchaseId)` with backoff
and jitter. `RECONCILIATION_REQUIRED` can still become `SIGNED` under the same
`purchaseId`; never resubmit it.

## Money

Amounts are decimal **strings** (`'5800.00'`). Fractional JS numbers are refused for
money and quantities because `0.1 + 0.2` has already lost precision. Integers are fine.

| Band | Rate | Meaning |
|---|---|---|
| A | 0% | Exempt |
| B | 16% | Standard VAT |
| C | 0% | Zero-rated |
| D | 0% | Non-VAT |
| E | 8% | Historical special-rate default; confirm against current KRA codes |

Override a rate per call (`calculateItem(..., { rates: { E: '0.16' } })`) or with
`ETIMS_TAX_RATE_A` … `ETIMS_TAX_RATE_E`. VAT is split from the line total, rounded
half-up to the cent, and `buildInvoiceTotals` puts any rounding residue on the tax
total so `totTaxblAmt + totTaxAmt === totAmt`.

A receipt with more than one band, a discount, or any commodity code is sent line by
line; every line then needs `itemClsCd`:

```ts
const flour = calculateItem('Maize flour 2kg', 'FLOUR-2KG', '200', 'A', { qty: 2, itemClsCd: '10101601' })
const soda = calculateItem('Soda 500ml', 'SODA-500', '70', 'B', { qty: 2, itemClsCd: '5059690800' })
const svc = calculateItem('Service', 'SVC-A', '650', 'B', { qty: 5, discount: '50', itemClsCd: '10101601' })
```

## Errors

Every error is a `TaxIDError` with two flags. Branch on them:

| Flag | Meaning | What to do |
|---|---|---|
| `ambiguous` | The mutation may have been applied | Keep the key; `findSale` / `getSaleStatus`; never resend under a new key |
| `retryable` | Refused before dispatch | Retry with the **same key and body**, after `retryAfter` if set |

| Class | When |
|---|---|
| `AmbiguousStateError` | Timeout or reset after sending, 500/502/504 or unknown 503 on a mutation, unusable 2xx body (including `SIGNED` without receipt evidence) |
| `IdempotentOutcomeUnresolvedError` | 409 `IDEMPOTENT_*` / 425 in flight (ambiguous and a conflict) |
| `ServiceUnavailableError` | Read failed, or the connection was refused (never sent: `retryable`) |
| `WorkerStoppingError`, `WorkerDeferredError` | 503 / 403 refused before dispatch (`retryable`) |
| `KRAConnectivityTimeoutError` | 503 `KRA_CONNECTIVITY_TIMEOUT`: the 24-hour VSCU offline ceiling |
| `OSCUUnavailableError` | 503 with `oscu_code` |
| `ConflictError`, `CreditNoteConflictError`, `ZReportAlreadyIssuedError` | 409 / 422 conflicts |
| `CreditNoteExceedsOriginalError` | 422 over-return, with `remaining` / `remainingQuantity` |
| `NotFoundError` | 404; `taxidNotFound` only when TaxID's own body says so |
| `RateLimitError` | 429 with `retryAfter`; not retried automatically |
| `AuthenticationError`, `AuthorizationError` | 401 / 403 |
| `KRAResultError` and subclasses | KRA `resultCd` in a 200 body; `requiresReconciliation` on mutations |

Errors carry `httpStatus`, `requestId`, `environment`, `retryAfter`, `code`,
`resultCd` and `idempotencyKey`. Successful results carry the same metadata under a
non-enumerable key that never reaches `JSON.stringify`:

```ts
import { getResponseMetadata } from 'taxid-etims'
getResponseMetadata(receipt)?.requestId
```

The client never retries on its own and never puts the API key in errors or JSON.

## API

| Method | Route |
|---|---|
| `submitSale(invoice, { idempotencyKey })` | `POST /v2/etims/sale` |
| `submitSalePayload(payload, { idempotencyKey })` | same, with a flat body you built |
| `getSaleStatus(purchaseId)` | `GET /v2/etims/sales/{id}/status` |
| `findSale({ clientReference \| operationKey \| requestId \| transactionId })` | `GET /v2/etims/sales/search` |
| `getSaleOriginal(purchaseId)` | `GET /v2/etims/sales/{id}/original` |
| `issueCreditNote(purchaseId, { clientReference \| idempotencyKey, reasonCode, returnLines })` | `POST /v2/etims/sale/{id}/credit-note` |
| `registerItem(item)`, `bulkImportItems(csv)` | `POST /v2/etims/items`, `/items/bulk-import` |
| `listItems({ page, size })`, `deactivateItem(sku)` | `GET /v2/etims/items`, `DELETE /items/{sku}` |
| `taxBands()`, `paymentTypes()`, `searchCommodityCodes({ q, page, size })` | `/v2/etims/reference/*` |
| `webhooks.test()`, `.deliveries()`, `.retry(id)`, `.signingSecretStatus()`, `.issueSigningSecret()` | `/v2/etims/webhooks/*` |
| `requestDiagnostics(requestId)` | `GET /v2/etims/diagnostics/requests/{id}` |
| `lookupCustomer(pin)`, `registerCustomer({ pin, name })` | `/v2/etims/customers` |
| `deviceStatus()`, `deviceHealth()`, `capabilities()`, `deviceMonitoring()`, `metadata(kind, since)` | `/v2/etims/device/*` |
| `initializeBranch()` | `POST /v2/etims/init` |
| `initializeDeviceHandshake()` | `GET /v2/etims/init-handshake` (operator keys only; not in the public contract) |
| `submitStockAdjustment(adj, { idempotencyKey })`, `inspectStockOperation(key)` | `/v2/etims/stock/adjustment`, `/stock/operations/{key}` |
| `submitStockMaster(req, { idempotencyKey })`, `inspectStockMaster(key)` | `/v2/etims/stock/master` |
| `getXReport(date?)`, `getZReport(date?)` | `/v2/reports/daily-x`, `/daily-z` (date defaults to today on the server) |
| `request(method, path, options)` | any other route, same error handling |

### Platforms with many merchants

```ts
import { PlatformSessions } from 'taxid-etims'

const sessions = new PlatformSessions(process.env.TAXID_PLATFORM_SECRET!, { baseUrl })
const branch = await sessions.branchClient({ grantId: 42, environment: 'SANDBOX', scopes: new Set(['sale:create']) })
await branch.submitSale(invoice, { idempotencyKey })
```

The platform secret only mints and revokes capabilities; fiscal calls use the
short-lived branch capability (cached while more than 30 s remain).

### Receiving webhooks

Verification lives in a separate entry point so browser bundles never load `node:crypto`.
Pass the raw request bytes, read before any JSON parsing:

```ts
import { verifyWebhookRequest, WebhookVerificationError } from 'taxid-etims/webhooks'

app.post('/taxid/webhooks', express.raw({ type: 'application/json' }), async (req, res) => {
  try {
    const { eventId } = verifyWebhookRequest(req.body, req.headers, process.env.TAXID_WEBHOOK_SECRET!, { requireV1: true })
    if (eventId && (await alreadyHandled(eventId))) return res.sendStatus(200)
    // handle JSON.parse(req.body) ...
    res.sendStatus(200)
  } catch (e) {
    if (e instanceof WebhookVerificationError) return res.sendStatus(401)
    throw e
  }
})
```

`v1` signatures cover `timestamp.eventId.body` and are rejected outside 300 s. Use
`requireV1: true` once v1 is enabled for the receiver; without it, a delivery with
only the legacy `X-TIaaS-Signature` header is accepted. The verifier is tested against
TaxID's own signature vectors.

## Not in this package yet

Withholding, other operator/admin routes, the supplier gateway (fiscal submission is
not available yet), the offline queue and CLI. Use the Python SDK for those.

## OpenAPI

The routes above are described in [`../openapi/taxid-v2.yaml`](../openapi/taxid-v2.yaml),
a draft checked by hand against the TaxID backend source. `tests/contract.test.ts` validates every request this
package sends against it, so the two cannot drift silently.

## Development

```bash
npm install
npm run typecheck && npm test && npm run build
npm run lint:spec
```

`tests/fixtures/parity.json` is generated by the Python SDK. After changing the Python
arithmetic or payloads, regenerate it from the repository root:

```bash
python js/tests/fixtures/generate_parity.py
```
