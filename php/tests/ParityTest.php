<?php

declare(strict_types=1);

use TaxID\Etims\Client;
use TaxID\Etims\Exception\TaxIDException;
use TaxID\Etims\Invoice;
use TaxID\Etims\Payload;
use TaxID\Etims\Tax;
use TaxID\Etims\Tests\Assert;
use TaxID\Etims\Tests\FakeTransport;

require_once __DIR__ . '/FakeTransport.php';

/*
 * Byte-for-byte parity with the Python SDK, through the fixture it generates
 * (js/tests/fixtures/generate_parity.py) and the TypeScript SDK also checks.
 * TaxID hashes request bytes under an Idempotency-Key, so equal bytes let a
 * sale started in one language be retried from another.
 */
$parity = json_decode((string) file_get_contents(__DIR__ . '/../../js/tests/fixtures/parity.json'), true, 512, JSON_THROW_ON_ERROR);

$capture = static function (callable $call): string {
    $transport = new FakeTransport(static fn () => FakeTransport::json(200, ['ok' => true]));
    try {
        $call(new Client(['apiKey' => 'synthetic-test-key', 'transport' => $transport]));
    } catch (TaxIDException) {
        // Only the request bytes matter here; the stub reply is not a fiscal result.
    }
    return (string) $transport->calls[0]['body'];
};

$tests = [];
foreach ($parity['items'] as $case) {
    [$name, $code, $price, $band, $options] = $case['args'];
    $tests["calculateItem {$code}"] = function () use ($name, $code, $price, $band, $options, $case): void {
        $item = Tax::calculateItem($name, $code, $price, $band, $options ?: []);
        // The generator sets itemClsCd after calculation; arithmetic is what is compared.
        $item['itemClsCd'] = $case['expected']['itemClsCd'];
        Assert::same($case['expected'], $item);
    };
}
foreach ($parity['invoices'] as $case) {
    $tests["sale body {$case['invoice']['invcNo']}"] = function () use ($case): void {
        Assert::same($case['body'], Payload::encode(Payload::sale($case['invoice'])));
    };
    $tests["totals {$case['invoice']['invcNo']}"] = function () use ($case): void {
        $totals = Tax::invoiceTotals($case['invoice']['itemList']);
        foreach ($totals as $field => $value) {
            Assert::same($case['invoice'][$field], $value, $field);
        }
    };
}
$tests['sale request body is the fixture body'] = function () use ($parity, $capture): void {
    $case = $parity['invoices'][0];
    $sent = $capture(fn (Client $c) => $c->submitSale($case['invoice'], 'INV-0001'));
    Assert::same($case['body'], $sent);
};
$tests['credit note body'] = function () use ($parity, $capture): void {
    $case = $parity['creditNote'][0];
    $sent = $capture(fn (Client $c) => $c->issueCreditNote(41, $case['input']));
    Assert::same($case['body'], $sent);
};
$tests['item registration body'] = function () use ($parity, $capture): void {
    $case = $parity['registration'][0];
    $sent = $capture(fn (Client $c) => $c->registerItem($case['input']));
    Assert::same($case['body'], $sent);
};
$tests['mixed-band invoice without classification is refused'] = function (): void {
    $items = [Tax::calculateItem('A', 'A1', '100', 'A'), Tax::calculateItem('B', 'B1', '100', 'B')];
    $invoice = Invoice::build('A000123456B', '00', 'INV-9', '20261207145500', $items);
    Assert::throws(InvalidArgumentException::class, fn () => Payload::sale($invoice), '/mixed-band \(A, B\).*itemClsCd/');
};
$tests['invoice total must match lines'] = function () use ($parity): void {
    $invoice = $parity['invoices'][0]['invoice'];
    $invoice['totAmt'] = '5800.01';
    Assert::throws(InvalidArgumentException::class, fn () => Payload::sale($invoice), '/must match sum of items/');
};
$tests['JSON keeps slashes, Unicode and line separators raw, as Python does'] = function (): void {
    Assert::same("{\"a\":\"x/y\",\"b\":\"Ksh ₹ é\",\"c\":\"\u{2028}\",\"d\":\"<&>\"}", Payload::encode(['a' => 'x/y', 'b' => 'Ksh ₹ é', 'c' => "\u{2028}", 'd' => '<&>']));
};
return $tests;
