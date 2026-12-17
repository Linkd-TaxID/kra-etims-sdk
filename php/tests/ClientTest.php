<?php

declare(strict_types=1);

use TaxID\Etims\Client;
use TaxID\Etims\Exception\AmbiguousStateException;
use TaxID\Etims\Exception\AuthenticationException;
use TaxID\Etims\Exception\ConflictException;
use TaxID\Etims\Exception\CreditNoteExceedsOriginalException;
use TaxID\Etims\Exception\CreditNoteOutcomeUnresolvedException;
use TaxID\Etims\Exception\IdempotentOutcomeUnresolvedException;
use TaxID\Etims\Exception\KRADuplicateInvoiceException;
use TaxID\Etims\Exception\NotFoundException;
use TaxID\Etims\Exception\RateLimitException;
use TaxID\Etims\Exception\SalesNotAcceptedException;
use TaxID\Etims\Exception\ServiceUnavailableException;
use TaxID\Etims\Exception\TaxIDException;
use TaxID\Etims\Exception\WorkerDeferredException;
use TaxID\Etims\Exception\ZReportAlreadyIssuedException;
use TaxID\Etims\Http\TransportException;
use TaxID\Etims\Invoice;
use TaxID\Etims\Tax;
use TaxID\Etims\Tests\Assert;
use TaxID\Etims\Tests\FakeTransport;

require_once __DIR__ . '/FakeTransport.php';

/*
 * Response bodies follow the TaxID backend's records and handlers
 * (Linkd-TaxID/taxID 39e7abd), as in js/tests/backend-contract.test.ts.
 */
$client = static function (callable $handler, ?FakeTransport &$transport = null): Client {
    $transport = new FakeTransport($handler);
    return new Client(['apiKey' => 'synthetic-test-key', 'baseUrl' => 'https://sandbox.example.test/', 'transport' => $transport]);
};
$items = [Tax::calculateItem('Consulting', 'SRV-001', '5800', 'B')];
$invoice = Invoice::build('A000123456B', '00', 'INV-0001', '20261207145500', $items);
$signed = [
    'purchaseId' => 10432, 'clientReference' => 'INV-0001', 'requestId' => 'req-1', 'status' => 'SIGNED', 'type' => 'SALE',
    'supplier' => 'Registered taxpayer A000123456B (self)', 'cuInvoiceNumber' => 'KRACU0100000001/1 NS',
    'sdcId' => 'KRACU0100000001', 'receiptSignature' => 'V249J39CFJ48HE2W',
    'kraQrPayload' => '07122026#145500#KRACU0100000001#1#internal#V249J39CFJ48HE2W', 'vscuTimestamp' => '20261207145501',
];
$saleError = static function (int $status, array $body, array $headers = []) use ($client, $invoice): TaxIDException {
    $c = $client(fn () => FakeTransport::json($status, $body, $headers));
    try {
        $c->submitSale($invoice, 'INV-0001');
    } catch (TaxIDException $e) {
        return $e;
    }
    throw new RuntimeException('expected an exception');
};

return [
    'signed sale: request shape and result' => function () use ($client, $invoice, $signed): void {
        $c = $client(fn () => FakeTransport::json(200, $signed, ['X-Request-Id' => 'req-1', 'X-TaxID-Environment' => 'SANDBOX']), $t);
        $result = $c->submitSale($invoice, 'INV-0001');
        Assert::same('SIGNED', $result['status']);
        $call = $t->calls[0];
        Assert::same('POST', $call['method']);
        Assert::same('https://sandbox.example.test/v2/etims/sale', $call['url']);
        Assert::same('Bearer synthetic-test-key', $call['headers']['Authorization']);
        Assert::same('INV-0001', $call['headers']['Idempotency-Key']);
        Assert::same('application/json', $call['headers']['Content-Type']);
        Assert::true(str_starts_with($call['headers']['User-Agent'], 'taxid-etims-php/'));
        Assert::same(['httpStatus' => 200, 'requestId' => 'req-1', 'environment' => 'SANDBOX', 'retryAfter' => null], $c->lastResponseMetadata());
    },
    'pending sale is returned, not raised' => function () use ($client, $invoice, $signed): void {
        $pending = ['status' => 'PENDING_SYNC', 'cuInvoiceNumber' => null, 'sdcId' => null, 'receiptSignature' => null, 'kraQrPayload' => null, 'vscuTimestamp' => null] + $signed;
        Assert::same('PENDING_SYNC', $client(fn () => FakeTransport::json(202, $pending))->submitSale($invoice, 'INV-0001')['status']);
    },
    'SIGNED without receipt evidence is ambiguous, never success' => function () use ($saleError, $signed): void {
        $e = $saleError(200, ['receiptSignature' => null] + $signed);
        Assert::true($e instanceof AmbiguousStateException && $e->ambiguous);
    },
    '503 SALES_NOT_ACCEPTED is definitive, not ambiguous' => function () use ($saleError): void {
        $e = $saleError(503, ['status' => 'ERROR', 'code' => 'SALES_NOT_ACCEPTED', 'message' => 'This process does not accept sales; nothing was stored or sent. Use the TaxID API origin.']);
        Assert::true($e instanceof SalesNotAcceptedException && $e instanceof ServiceUnavailableException);
        Assert::same(false, $e->ambiguous);
        Assert::same(false, $e->requiresReconciliation);
        Assert::true(str_contains($e->getMessage(), 'baseUrl'));
    },
    '503 on a sale with unknown cause is ambiguous and carries vscu_code' => function () use ($saleError): void {
        $e = $saleError(503, ['title' => 'VSCU Temporarily Unavailable', 'status' => 503, 'detail' => 'busy', 'vscu_code' => '96', 'transient' => true]);
        Assert::true($e instanceof AmbiguousStateException);
        Assert::same('96', $e->vscuCode);
        Assert::same(true, $e->requiresReconciliation);
    },
    '503 on a read is plain unavailability' => function () use ($client): void {
        $e = Assert::throws(ServiceUnavailableException::class, fn () => $client(fn () => FakeTransport::json(503, ['message' => 'down']))->deviceStatus());
        Assert::same(false, $e->ambiguous);
    },
    '422 control-unit rejection is definitive' => function () use ($saleError): void {
        $e = $saleError(422, ['title' => 'VSCU Terminal Rejection', 'status' => 422, 'detail' => 'Invalid item code', 'vscu_code' => '13', 'transient' => false]);
        Assert::same(TaxIDException::class, get_class($e));
        Assert::same('13', $e->vscuCode);
        Assert::same('13', $e->resultCd);
        Assert::same(false, $e->ambiguous);
    },
    '422 IDEMPOTENCY_KEY_REUSED is a conflict' => function () use ($saleError): void {
        $e = $saleError(422, ['status' => 'ERROR', 'code' => 'IDEMPOTENCY_KEY_REUSED', 'message' => 'reused']);
        Assert::true($e instanceof ConflictException);
        Assert::same('IDEMPOTENCY_KEY_REUSED', $e->errorCode);
    },
    '409 and 425 unresolved claims are ambiguous; credit notes get their own class' => function () use ($client, $saleError): void {
        Assert::true($saleError(409, ['status' => 'ERROR', 'code' => 'IDEMPOTENT_RESULT_LOOKUP_REQUIRED', 'message' => 'x']) instanceof IdempotentOutcomeUnresolvedException);
        foreach ([409, 425] as $status) {
            $c = $client(fn () => FakeTransport::json($status, ['status' => 'ERROR', 'code' => 'IDEMPOTENT_RESULT_LOOKUP_REQUIRED', 'message' => 'x']));
            $e = Assert::throws(CreditNoteOutcomeUnresolvedException::class, fn () => $c->issueCreditNote(10432, ['idempotencyKey' => 'cn-1']));
            Assert::same(true, $e->ambiguous);
        }
    },
    '422 credit note over the original carries remaining amounts' => function () use ($client): void {
        $c = $client(fn () => FakeTransport::json(422, ['status' => 'ERROR', 'code' => 'CREDIT_NOTE_EXCEEDS_ORIGINAL', 'message' => 'too much', 'alreadyReversed' => 100.5, 'remaining' => '50.00']));
        $e = Assert::throws(CreditNoteExceedsOriginalException::class, fn () => $c->issueCreditNote(1, ['clientReference' => 'CN-1']));
        Assert::same('50.00', $e->remaining);
        Assert::same('100.5', $e->alreadyReversed);
    },
    '409 on daily-z becomes ZReportAlreadyIssued with the date' => function () use ($client): void {
        $c = $client(fn () => FakeTransport::json(409, ['status' => 'ERROR', 'code' => 'Z_REPORT_ALREADY_ISSUED', 'error' => 'Z_REPORT_ALREADY_ISSUED', 'message' => 'issued']));
        $e = Assert::throws(ZReportAlreadyIssuedException::class, fn () => $c->getZReport('2026-12-07'));
        Assert::same('2026-12-07', $e->reportDate);
        Assert::same(409, $e->httpStatus);
    },
    '401, 403 deferred, 404 and 429 map to their classes' => function () use ($client, $saleError): void {
        Assert::true($saleError(401, ['status' => 'ERROR', 'code' => 'UNAUTHORIZED', 'message' => 'bad key']) instanceof AuthenticationException);
        $deferred = $saleError(403, ['status' => 'ERROR', 'code' => 'WORKER_DEFERRED', 'message' => 'later']);
        Assert::true($deferred instanceof WorkerDeferredException && $deferred->retryable);
        $nf = Assert::throws(NotFoundException::class, fn () => $client(fn () => FakeTransport::json(404, ['status' => 'ERROR', 'code' => 'NOT_FOUND', 'message' => 'no sale']))->getSaleStatus(9));
        Assert::same(true, $nf->taxidNotFound);
        $rl = $saleError(429, ['status' => 'ERROR', 'code' => 'RATE_LIMITED', 'message' => 'slow down'], ['Retry-After' => '7']);
        Assert::true($rl instanceof RateLimitException);
        Assert::same('7', $rl->retryAfter);
    },
    '500 on a sale is ambiguous; on a read it is unavailability' => function () use ($client, $saleError): void {
        Assert::true($saleError(500, ['status' => 'ERROR', 'code' => 'INTERNAL_ERROR', 'message' => 'x']) instanceof AmbiguousStateException);
        Assert::throws(ServiceUnavailableException::class, fn () => $client(fn () => FakeTransport::json(500, []))->taxBands());
    },
    'KRA resultCd inside a 200 maps to the KRA class' => function () use ($client): void {
        $c = $client(fn () => FakeTransport::json(200, ['resultCd' => '12', 'resultMsg' => 'duplicate']));
        $e = Assert::throws(KRADuplicateInvoiceException::class, fn () => $c->deviceStatus());
        Assert::same('12', $e->resultCd);
    },
    'transport failures: not sent is retryable, unknown is ambiguous on a sale' => function () use ($client, $invoice): void {
        $notSent = $client(fn () => throw new TransportException('curl error 7: refused', true));
        $e = Assert::throws(ServiceUnavailableException::class, fn () => $notSent->submitSale($invoice, 'INV-0001'));
        Assert::same(true, $e->retryable);
        Assert::same(false, $e->ambiguous);
        $lost = $client(fn () => throw new TransportException('curl error 28: timeout', false));
        $e = Assert::throws(AmbiguousStateException::class, fn () => $lost->submitSale($invoice, 'INV-0001'));
        Assert::same('INV-0001', $e->idempotencyKey);
        Assert::same(true, $e->requiresReconciliation);
    },
    'unreadable 200 on a sale is ambiguous' => function () use ($saleError): void {
        $e = $saleError(200, ['x' => 1]);
        Assert::true($e instanceof AmbiguousStateException);
    },
    'inputs TaxID would reject are refused before sending' => function () use ($client, $invoice): void {
        $c = $client(fn () => FakeTransport::json(200, []), $t);
        Assert::throws(InvalidArgumentException::class, fn () => $c->submitSale($invoice, str_repeat('x', 201)), '/1-200/');
        Assert::throws(InvalidArgumentException::class, fn () => $c->submitSale($invoice, "INV\n1"), '/control/');
        Assert::throws(InvalidArgumentException::class, fn () => $c->submitSale(['invcNo' => 'INV 0001'] + $invoice, 'k'), '/clientReference/');
        Assert::throws(InvalidArgumentException::class, fn () => $c->issueCreditNote(1, []), '/clientReference or idempotencyKey/');
        Assert::throws(InvalidArgumentException::class, fn () => $c->issueCreditNote(1, ['clientReference' => 'CN-1', 'reasonCode' => '13']), '/reasonCode/');
        Assert::throws(InvalidArgumentException::class, fn () => $c->lookupCustomer('12345'), '/KRA PIN/');
        Assert::throws(InvalidArgumentException::class, fn () => $c->findSale(['clientReference' => 'a', 'requestId' => 'b']), '/exactly one/');
        Assert::throws(InvalidArgumentException::class, fn () => $c->getXReport('07/12/2026'), '/YYYY-MM-DD/');
        Assert::same(0, count($t->calls));
    },
    'routes, queries and keyless calls' => function () use ($client, $signed): void {
        $c = $client(fn (array $r) => FakeTransport::json(200, match (true) {
            str_contains($r['url'], 'tax-bands') => [['code' => 'A', 'name' => 'Exempt']],
            str_contains($r['url'], 'sales/search') => $signed,
            default => ['content' => []],
        }), $t);
        Assert::same([['code' => 'A', 'name' => 'Exempt']], $c->taxBands());
        $c->listItems(1, 50);
        $c->deactivateItem('FLOUR 2KG');
        $c->searchCommodityCodes('maize', null, 10);
        $c->findSale(['clientReference' => 'INV-0001']);
        $c->getXReport();
        $c->webhookDeliveries();
        $c->issueWebhookSigningSecret();
        $urls = array_map(fn ($call) => $call['method'] . ' ' . substr($call['url'], strlen('https://sandbox.example.test')), $t->calls);
        Assert::same([
            'GET /v2/etims/reference/tax-bands',
            'GET /v2/etims/items?page=1&size=50',
            'DELETE /v2/etims/items/FLOUR%202KG',
            'GET /v2/etims/reference/commodity-codes?size=10&q=maize',
            'GET /v2/etims/sales/search?clientReference=INV-0001',
            'GET /v2/reports/daily-x',
            'GET /v2/etims/webhooks/deliveries?page=0&size=25',
            'POST /v2/etims/webhooks/signing-secret',
        ], $urls);
        foreach ($t->calls as $call) {
            Assert::true(!isset($call['headers']['Idempotency-Key']), 'no Idempotency-Key on ' . $call['url']);
        }
    },
    'the API key never appears in var_dump' => function () use ($client): void {
        ob_start();
        var_dump($client(fn () => FakeTransport::json(200, [])));
        Assert::true(!str_contains((string) ob_get_clean(), 'synthetic-test-key'));
    },
    'a missing API key fails fast' => function (): void {
        putenv('TAXID_API_KEY');
        Assert::throws(AuthenticationException::class, fn () => new Client(['transport' => new FakeTransport(fn () => FakeTransport::json(200, []))]));
    },
];
