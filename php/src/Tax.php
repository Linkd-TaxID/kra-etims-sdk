<?php

declare(strict_types=1);

namespace TaxID\Etims;

use InvalidArgumentException;

/**
 * Tax arithmetic, ported from the Python SDK and checked byte for byte against
 * it through the shared parity fixture.
 *
 * An item line is an associative array with the keys of ItemDetail:
 * itemCd, itemNm, itemClsCd, pkgUnitCd, pkg, qtyUnitCd, qty, uprc, splyAmt,
 * dcRt, dcAmt, totAmt, taxTyCd, taxblAmt, taxAmt. Amounts are decimal strings,
 * VAT-inclusive.
 */
final class Tax
{
    public const TAX_BANDS = ['A', 'B', 'C', 'D', 'E'];

    /** Default band rates (historical KRA v2.0 code table). Override per call or with ETIMS_TAX_RATE_A..E. */
    public const DEFAULT_RATES = [
        'A' => '0.00',
        'B' => '0.16',
        'C' => '0.00',
        'D' => '0.00',
        'E' => '0.08',
    ];

    /**
     * @param array<string, string|int> $rates per-band overrides
     */
    public static function rate(string $band, array $rates = []): Decimal
    {
        if (!in_array($band, self::TAX_BANDS, true)) {
            throw new InvalidArgumentException("Unknown tax_band '{$band}'. Must be one of: A, B, C, D, E.");
        }
        $env = getenv("ETIMS_TAX_RATE_{$band}");
        $env = is_string($env) && trim($env) !== '' ? trim($env) : null;
        return Decimal::of($rates[$band] ?? $env ?? self::DEFAULT_RATES[$band], "rate {$band}");
    }

    /**
     * Build a validated line from a unit price and band. VAT is split from the line
     * total (never unit VAT × qty), exactly as the TaxID server checks it.
     *
     *   Tax::calculateItem('Laptop', 'SKU1', '5800', 'B') → taxblAmt 5000.00, taxAmt 800.00
     *
     * @param array{qty?: string|int, priceIsInclusive?: bool, pkgUnitCd?: string, qtyUnitCd?: string,
     *              discount?: string|int, discountRate?: string|int, itemClsCd?: string,
     *              rates?: array<string, string|int>} $options
     * @return array<string, string|null>
     */
    public static function calculateItem(string $name, string $itemCode, string|int $unitPrice, string $taxBand, array $options = []): array
    {
        $band = strtoupper(trim($taxBand));
        $rate = self::rate($band, $options['rates'] ?? []);
        if (array_key_exists('discount', $options) && array_key_exists('discountRate', $options)) {
            throw new InvalidArgumentException('Pass discount or discountRate, not both.');
        }
        $one = Decimal::of('1');
        $price = Decimal::of(Decimal::of($unitPrice, 'unitPrice')->toFixed(2));
        $quantity = Decimal::of($options['qty'] ?? '1', 'qty')->toFixed(4);
        $grossUnit = ($options['priceIsInclusive'] ?? true) === false
            ? $price->times($one->plus($rate))->toFixed(2)
            : $price->toFixed(2);
        $grossAmt = Decimal::of($grossUnit)->times($quantity)->toFixed(2);
        $dcRt = array_key_exists('discountRate', $options) ? Decimal::normalize($options['discountRate'], 'discountRate') : '0';
        $dcAmt = array_key_exists('discount', $options)
            ? Decimal::of($options['discount'], 'discount')->toFixed(2)
            : Decimal::of($grossAmt)->times($dcRt)->div('100')->toFixed(2);
        $totAmt = Decimal::of($grossAmt)->minus($dcAmt)->toFixed(2);
        $taxblAmt = Decimal::of($totAmt)->div($one->plus($rate))->toFixed(2);
        $taxAmt = Decimal::of($totAmt)->minus($taxblAmt)->toFixed(2);

        $item = [
            'itemCd' => $itemCode,
            'itemNm' => $name,
            'itemClsCd' => $options['itemClsCd'] ?? null,
            'pkgUnitCd' => $options['pkgUnitCd'] ?? 'NT',
            'pkg' => $quantity,
            'qtyUnitCd' => $options['qtyUnitCd'] ?? 'U',
            'qty' => $quantity,
            'uprc' => $grossUnit,
            'splyAmt' => $grossAmt,
            'dcRt' => $dcRt,
            'dcAmt' => $dcAmt,
            'totAmt' => $totAmt,
            'taxTyCd' => $band,
            'taxblAmt' => $taxblAmt,
            'taxAmt' => $taxAmt,
        ];
        Invoice::validateItem($item);
        return $item;
    }

    /**
     * Invoice totals. Any cent of per-line rounding residue goes to the tax total,
     * so totTaxblAmt + totTaxAmt === totAmt always holds.
     *
     * @param list<array<string, string|null>> $items
     * @return array{totItemCnt: int, totTaxblAmt: string, totTaxAmt: string, totAmt: string}
     */
    public static function invoiceTotals(array $items): array
    {
        $sum = static function (string $field) use ($items): Decimal {
            $total = Decimal::of('0');
            foreach ($items as $item) {
                $total = $total->plus((string) $item[$field]);
            }
            return $total;
        };
        $totTaxbl = $sum('taxblAmt')->toFixed(2);
        $totTax = $sum('taxAmt')->toFixed(2);
        $totAmt = $sum('totAmt')->toFixed(2);
        $residual = Decimal::of($totAmt)->minus($totTaxbl)->minus($totTax);
        if (!$residual->isZero()) {
            $totTax = Decimal::of($totTax)->plus($residual)->toFixed(2);
        }
        return ['totItemCnt' => count($items), 'totTaxblAmt' => $totTaxbl, 'totTaxAmt' => $totTax, 'totAmt' => $totAmt];
    }
}
