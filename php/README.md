# taxid-etims (PHP)

PHP client for [TaxID](https://taxid.co.ke), the KRA eTIMS integration API. It splits VAT
exactly as KRA and the TaxID server do, sends sales and credit notes safely, and verifies
TaxID webhooks.

- PHP 8.1 or later with `mbstring`; `curl` for the default transport.
- No dependencies and no `bcmath`: money is exact decimal arithmetic in pure PHP.
- Sale bodies are byte-identical to the Python and TypeScript SDKs, checked against the
  fixture the Python SDK generates (`../js/tests/fixtures/parity.json`).

```sh
composer require linkd-taxid/taxid-etims
```

Without Composer (for example inside a WordPress plugin), `require 'php/autoload.php';`.

## Quickstart

```php
use TaxID\Etims\Client;
use TaxID\Etims\Invoice;
use TaxID\Etims\Tax;

$client = new Client(['apiKey' => getenv('TAXID_API_KEY')]);

$items = [Tax::calculateItem('Consulting', 'SRV-001', '5800', 'B')]; // VAT-inclusive
$now = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('YmdHis');
$invoice = Invoice::build('P051234567A', '00', 'INV-0001', $now, $items);

$receipt = $client->submitSale($invoice, 'INV-0001');
if ($receipt['status'] === 'SIGNED') {
    echo $receipt['cuInvoiceNumber'];
}
```

Pass amounts as strings (`'5800.00'`) or integers. Floats are refused: a binary float cannot
hold an exact shilling amount.

## Outcomes and retries

A `202 PENDING_SYNC` is accepted, not signed: poll `getSaleStatus($receipt['purchaseId'])`
or receive a webhook. Every error is a `TaxID\Etims\Exception\TaxIDException` with two flags
to branch on:

| Flag | Meaning | Do |
|---|---|---|
| `$e->ambiguous` | The sale may have been applied (timeout, 5xx, unreadable reply). | Keep the idempotency key. Look it up with `findSale(['clientReference' => ...])` or retry the same bytes with the same key. Never resend under a new key. |
| `$e->retryable` | Refused before dispatch; nothing was applied. | Retry the same bytes with the same key, after `$e->retryAfter` when set. |

Anything else is definitive: fix the cause, then submit as a new sale. A 503
`SALES_NOT_ACCEPTED` (`SalesNotAcceptedException`) means the request reached a worker
process instead of the API; nothing was stored, and `baseUrl` needs correcting.

To replay a sale byte for byte later, store `Payload::encode(Payload::sale($invoice))` and
send it again with `submitSalePayload(json_decode($stored, true), $key)`.

## API

| Method | Route |
|---|---|
| `submitSale($invoice, $key)`, `submitSalePayload($payload, $key)` | `POST /v2/etims/sale` |
| `getSaleStatus($purchaseId)`, `findSale([...])`, `getSaleOriginal($purchaseId)` | `/v2/etims/sales/*` |
| `issueCreditNote($purchaseId, [...])` | `POST /v2/etims/sale/{id}/credit-note` |
| `registerItem([...])`, `listItems()`, `deactivateItem($sku)` | `/v2/etims/items` |
| `lookupCustomer($pin)`, `registerCustomer($pin, $name)` | `/v2/etims/customers` |
| `taxBands()`, `paymentTypes()`, `searchCommodityCodes($q)` | `/v2/etims/reference/*` |
| `deviceStatus()`, `deviceHealth()` | `/v2/etims/device*` |
| `getXReport($date)`, `getZReport($date)` | `/v2/reports/daily-x`, `/daily-z` |
| `sendTestWebhook()`, `webhookDeliveries()`, `retryWebhookDelivery($id)`, `webhookSigningSecretStatus()`, `issueWebhookSigningSecret()` | `/v2/etims/webhooks/*` |
| `requestDiagnostics($requestId)` | `/v2/etims/diagnostics/requests/{id}` |
| `request($method, $path, $options)` | any other route, same error mapping |

`lastResponseMetadata()` returns the HTTP status, `X-Request-Id`, environment and
`Retry-After` of the latest response. Pass `'transport' => new YourTransport()` to use another
HTTP stack (the WooCommerce plugin routes through `wp_remote_request`).

## Webhooks

```php
use TaxID\Etims\Webhooks;
use TaxID\Etims\Exception\WebhookVerificationException;

$raw = file_get_contents('php://input'); // exact bytes, before json_decode
try {
    $verified = Webhooks::verify($raw, getallheaders(), $secretBase64, ['requireV1' => true]);
} catch (WebhookVerificationException $e) {
    http_response_code(401);
    exit;
}
// Deduplicate on $verified['eventId'], then handle json_decode($raw, true).
```

## Not in this package yet

Stock movements, platform branch sessions, bulk item import, withholding and the offline
queue. Use the Python SDK, or `request()`.

## Development

```sh
php tests/run.php          # dependency-free runner; Composer is not needed
php tests/run.php Parity   # only tests whose name matches
```
