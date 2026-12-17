<?php

declare(strict_types=1);

use TaxID\Etims\Exception\AuthenticationException;
use TaxID\Etims\Exception\WebhookVerificationException;
use TaxID\Etims\Tests\Assert;
use TaxID\Etims\Webhooks;

/* TaxID's published vectors (taxID src/test/resources/webhook-signatures.json), synthetic keys. */
$vectors = json_decode((string) file_get_contents(__DIR__ . '/../../js/tests/fixtures/webhook-signatures.json'), true, 512, JSON_THROW_ON_ERROR);
$body = static fn (array $v): string => base64_decode($v['bodyBase64'], true);
$at = static fn (array $v): int => (int) $v['headers']['X-TaxID-Timestamp'];
$legacyOnly = static fn (array $v): array => ['X-TIaaS-Signature' => $v['headers']['X-TIaaS-Signature']];
$reject = static function (callable $fn, string $pattern): void {
    $e = Assert::throws(WebhookVerificationException::class, $fn, $pattern);
    Assert::true($e instanceof AuthenticationException);
};

$tests = [];
foreach ($vectors as $i => $v) {
    $tests["vector {$i} verifies as v1 with its event id"] = function () use ($v, $body, $at): void {
        $result = Webhooks::verify($body($v), $v['headers'], $v['secretBase64'], ['now' => $at($v), 'requireV1' => true]);
        Assert::same(['signatureVersion' => 'v1', 'eventId' => $v['headers']['X-TaxID-Event-Id']], $result);
    };
    $tests["vector {$i} legacy signature verifies alone"] = function () use ($v, $body, $legacyOnly): void {
        Assert::same(true, Webhooks::verifySignature($body($v), $v['headers']['X-TIaaS-Signature'], $v['secretBase64']));
        Assert::same(['signatureVersion' => 'legacy', 'eventId' => null], Webhooks::verify($body($v), $legacyOnly($v), $v['secretBase64']));
    };
}
$v = $vectors[0];
$tests['lower-case and list-valued headers are accepted'] = function () use ($v, $body, $at): void {
    $lower = array_change_key_case($v['headers'], CASE_LOWER);
    Assert::same('v1', Webhooks::verify($body($v), $lower, $v['secretBase64'], ['now' => $at($v)])['signatureVersion']);
    $lists = array_map(fn ($x) => [$x], $v['headers']);
    Assert::same('v1', Webhooks::verify($body($v), $lists, $v['secretBase64'], ['now' => $at($v)])['signatureVersion']);
};
$tests['a changed byte fails both signatures'] = function () use ($v, $body, $at, $legacyOnly, $reject): void {
    $tampered = $body($v);
    $tampered[strlen($tampered) - 2] = chr(ord($tampered[strlen($tampered) - 2]) ^ 1);
    $reject(fn () => Webhooks::verify($tampered, $v['headers'], $v['secretBase64'], ['now' => $at($v)]), '/Invalid v1/');
    $reject(fn () => Webhooks::verify($tampered, $legacyOnly($v), $v['secretBase64']), '/legacy/');
};
$tests['stale and future timestamps fail; the boundary passes'] = function () use ($v, $body, $at, $reject): void {
    $t = $at($v);
    $reject(fn () => Webhooks::verify($body($v), $v['headers'], $v['secretBase64'], ['now' => $t + 301]), '/tolerance/');
    $reject(fn () => Webhooks::verify($body($v), $v['headers'], $v['secretBase64'], ['now' => $t - 301]), '/tolerance/');
    Assert::same($v['headers']['X-TaxID-Event-Id'], Webhooks::verify($body($v), $v['headers'], $v['secretBase64'], ['now' => $t + 300])['eventId']);
};
$tests['an invalid v1 fails even when the legacy signature matches'] = function () use ($v, $body, $at, $reject): void {
    $headers = ['X-TaxID-Signature' => 'v1=' . str_repeat('0', 64)] + $v['headers'];
    $reject(fn () => Webhooks::verify($body($v), $headers, $v['secretBase64'], ['now' => $at($v)]), '/Invalid v1/');
};
$tests['incomplete or malformed v1 headers fail'] = function () use ($v, $body, $at, $reject): void {
    $noEvent = $v['headers'];
    unset($noEvent['X-TaxID-Event-Id']);
    $reject(fn () => Webhooks::verify($body($v), $noEvent, $v['secretBase64'], ['now' => $at($v)]), '/Missing v1/');
    $reject(fn () => Webhooks::verify($body($v), ['X-TaxID-Timestamp' => '01796600000'] + $v['headers'], $v['secretBase64'], ['now' => $at($v)]), '/Malformed/');
    $reject(fn () => Webhooks::verify($body($v), ['X-TaxID-Event-Id' => strtoupper($v['headers']['X-TaxID-Event-Id'])] + $v['headers'], $v['secretBase64'], ['now' => $at($v)]), '/Malformed/');
};
$tests['requireV1 refuses a legacy-only delivery'] = function () use ($v, $body, $legacyOnly, $reject): void {
    $reject(fn () => Webhooks::verify($body($v), $legacyOnly($v), $v['secretBase64'], ['requireV1' => true]), '/Missing v1/');
};
$tests['repeated signing headers are refused'] = function () use ($v, $body, $reject): void {
    $reject(fn () => Webhooks::verify($body($v), ['x-tiaas-signature' => [$v['headers']['X-TIaaS-Signature'], 'sha256=00']], $v['secretBase64']), '/Repeated/');
    $reject(fn () => Webhooks::verify($body($v), ['X-TIaaS-Signature' => 'a', 'x-tiaas-signature' => 'b'], $v['secretBase64']), '/Repeated/');
    $reject(fn () => Webhooks::verify($body($v), ['X-TIaaS-Signature' => 'sha256=aa, sha256=bb'], $v['secretBase64']), '/Repeated/');
};
$tests['a secret that is not 32 bytes of Base64 fails closed'] = function () use ($v, $body, $at, $reject): void {
    $reject(fn () => Webhooks::verify($body($v), $v['headers'], 'not-base64!', ['now' => $at($v)]), '/secret/');
    $reject(fn () => Webhooks::verify($body($v), $v['headers'], base64_encode(str_repeat("\0", 16)), ['now' => $at($v)]), '/secret/');
    Assert::same(false, Webhooks::verifySignature($body($v), $v['headers']['X-TIaaS-Signature'], base64_encode(str_repeat("\0", 16))));
};
$tests['a negative tolerance is a programmer error'] = function () use ($v, $body, $at): void {
    Assert::throws(InvalidArgumentException::class, fn () => Webhooks::verify($body($v), $v['headers'], $v['secretBase64'], ['now' => $at($v), 'toleranceSeconds' => -1]));
};
return $tests;
