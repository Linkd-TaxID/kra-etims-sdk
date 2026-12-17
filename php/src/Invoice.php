<?php

declare(strict_types=1);

namespace TaxID\Etims;

use InvalidArgumentException;

/**
 * Invoice and line validation (the Python SDK's ItemDetail and SaleInvoice
 * validators).
 *
 * A sale invoice is an associative array: tin, bhfId, invcNo (sent as
 * clientReference), confirmDt (yyyyMMddHHmmss), pmtTyCd (optional, "01" cash),
 * custPin and custNm (optional, B2B), totItemCnt, totTaxblAmt, totTaxAmt,
 * totAmt and itemList.
 */
final class Invoice
{
    public const KRA_PIN_PATTERN = '/^[A-Z]\d{9}[A-Z]$/';
    /** Caller correlation key rules enforced by TaxID (sale and credit note). */
    public const CLIENT_REFERENCE_PATTERN = '/^[A-Za-z0-9._:\/-]{1,100}$/';

    /**
     * Assemble an invoice from lines, computing the totals.
     *
     * @param list<array<string, string|null>> $items
     * @param array{custPin?: string, custNm?: string, pmtTyCd?: string} $extra
     * @return array<string, mixed>
     */
    public static function build(string $tin, string $bhfId, string $invcNo, string $confirmDt, array $items, array $extra = []): array
    {
        $invoice = ['tin' => $tin, 'bhfId' => $bhfId, 'invcNo' => $invcNo, 'confirmDt' => $confirmDt]
            + $extra
            + Tax::invoiceTotals($items)
            + ['itemList' => $items];
        self::validate($invoice);
        return $invoice;
    }

    /** @param array<string, string|null> $item */
    public static function validateItem(array $item): void
    {
        if (!in_array($item['taxTyCd'] ?? null, Tax::TAX_BANDS, true)) {
            self::fail("Unknown tax band '" . ($item['taxTyCd'] ?? '') . "'");
        }
        $gross = Decimal::of(Decimal::of((string) $item['qty'], 'qty')->times((string) $item['uprc'])->toFixed(2));
        $dcRt = Decimal::of((string) $item['dcRt'], 'dcRt');
        $dcAmt = Decimal::of((string) $item['dcAmt'], 'dcAmt');
        if ($dcRt->isNegative() || $dcAmt->isNegative()) {
            self::fail('dcRt and dcAmt must not be negative.');
        }
        if ($dcRt->compare('100') > 0) {
            self::fail("dcRt ({$item['dcRt']}) must not exceed 100.");
        }
        foreach (['dcRt' => $dcRt, 'dcAmt' => $dcAmt] as $name => $value) {
            if (!$value->truncate(2)->equals($value)) {
                self::fail("{$name} ({$value}) must have at most 2 decimal places.");
            }
        }
        if (!$dcAmt->isZero() && !$dcRt->isZero()) {
            $fromRate = $gross->times($dcRt)->div('100')->toFixed(2);
            if (!$dcAmt->equals($fromRate)) {
                self::fail("dcAmt ({$item['dcAmt']}) must equal qty * uprc * dcRt / 100 = {$fromRate}; set only one of them.");
            }
        }
        $discount = self::lineDiscount($item);
        if ($discount->compare($gross) > 0) {
            self::fail("Discount {$discount->toFixed(2)} exceeds the line amount qty * uprc = {$gross->toFixed(2)}.");
        }
        $expected = $gross->minus($discount);
        if (!Decimal::of((string) $item['totAmt'], 'totAmt')->equals($expected)) {
            self::fail("Math Error: totAmt ({$item['totAmt']}) must be exactly {$expected->toFixed(2)}.");
        }
        $split = Decimal::of((string) $item['taxblAmt'], 'taxblAmt')->plus((string) $item['taxAmt'])->toFixed(2);
        if ($split !== Decimal::of((string) $item['totAmt'])->toFixed(2)) {
            self::fail("Math Error: taxblAmt ({$item['taxblAmt']}) + taxAmt ({$item['taxAmt']}) must be exactly totAmt ({$item['totAmt']})");
        }
    }

    /** @param array<string, string|null> $item */
    public static function lineDiscount(array $item): Decimal
    {
        $dcAmt = Decimal::of((string) $item['dcAmt']);
        if (!$dcAmt->isZero()) {
            return $dcAmt;
        }
        $gross = Decimal::of(Decimal::of((string) $item['qty'])->times((string) $item['uprc'])->toFixed(2));
        return Decimal::of($gross->times((string) $item['dcRt'])->div('100')->toFixed(2));
    }

    /** @param array<string, mixed> $invoice */
    public static function validate(array $invoice): void
    {
        foreach (['tin', 'bhfId', 'invcNo', 'confirmDt', 'totAmt', 'itemList'] as $field) {
            if (!array_key_exists($field, $invoice)) {
                self::fail("Invoice field '{$field}' is required");
            }
        }
        if (isset($invoice['custPin']) && preg_match(self::KRA_PIN_PATTERN, (string) $invoice['custPin']) !== 1) {
            self::fail("custPin '{$invoice['custPin']}' is not a valid KRA PIN (expected A000000000B).");
        }
        if (preg_match('/^\d{14}$/', (string) $invoice['confirmDt']) !== 1) {
            self::fail("confirmDt '{$invoice['confirmDt']}' must be yyyyMMddHHmmss");
        }
        if (!is_array($invoice['itemList']) || $invoice['itemList'] === []) {
            self::fail('itemList must contain at least one line');
        }
        $sum = Decimal::of('0');
        foreach ($invoice['itemList'] as $item) {
            self::validateItem($item);
            $sum = $sum->plus((string) $item['totAmt']);
        }
        if (Decimal::of((string) $invoice['totAmt'])->toFixed(2) !== $sum->toFixed(2)) {
            self::fail("Math Error: Invoice totAmt ({$invoice['totAmt']}) must match sum of items ({$sum})");
        }
    }

    private static function fail(string $message): never
    {
        throw new InvalidArgumentException($message);
    }
}
