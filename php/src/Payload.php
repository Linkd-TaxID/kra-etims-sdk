<?php

declare(strict_types=1);

namespace TaxID\Etims;

use InvalidArgumentException;
use JsonException;

/**
 * Wire payloads for TaxID's flat /v2 contract.
 *
 * Key order and value formatting match the Python SDK (to_middleware_sale_payload)
 * and the TypeScript SDK exactly. TaxID hashes the request body bytes under an
 * Idempotency-Key, so a sale first sent by one SDK can be replayed by another
 * without IDEMPOTENCY_KEY_REUSED.
 */
final class Payload
{
    /**
     * @param array<string, string|null> $item
     * @return array<string, string|null>
     */
    public static function saleLine(array $item): array
    {
        $line = [
            'sku' => $item['itemCd'],
            'itemNm' => $item['itemNm'],
            'itemClsCd' => ($item['itemClsCd'] ?? null) ?: null,
            'taxTyCd' => $item['taxTyCd'],
            'qty' => $item['qty'],
            'unitPrice' => $item['uprc'],
        ];
        if (($item['pkgUnitCd'] ?? '') !== '') {
            $line['pkgUnitCd'] = $item['pkgUnitCd'];
        }
        if (($item['qtyUnitCd'] ?? '') !== '') {
            $line['qtyUnitCd'] = $item['qtyUnitCd'];
        }
        if (!Decimal::of((string) $item['dcAmt'])->isZero()) {
            $line['discount'] = $item['dcAmt'];
        } elseif (!Decimal::of((string) $item['dcRt'])->isZero()) {
            $line['discountRate'] = $item['dcRt'];
        }
        return $line;
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array<string, mixed>
     */
    public static function sale(array $invoice): array
    {
        Invoice::validate($invoice);
        $dt = (string) $invoice['confirmDt'];
        $items = $invoice['itemList'];
        $bands = array_values(array_unique(array_map(static fn (array $i): string => (string) $i['taxTyCd'], $items)));
        $names = array_map(static fn (array $i): string => (string) $i['itemNm'], array_slice($items, 0, 3));
        // Python str[:200] slices code points.
        $description = mb_substr(implode(', ', $names), 0, 200, 'UTF-8');

        $payload = [
            'supplierPin' => $invoice['tin'],
            'clientReference' => $invoice['invcNo'],
            'amount' => $invoice['totAmt'],
            'invoiceDate' => substr($dt, 0, 4) . '-' . substr($dt, 4, 2) . '-' . substr($dt, 6, 2),
            'itemDescription' => $description !== '' ? $description : 'General supply',
            'taxAmount' => $invoice['totTaxAmt'],
            'pmtTyCd' => $invoice['pmtTyCd'] ?? '01',
        ];

        $discounted = false;
        $itemised = false;
        foreach ($items as $item) {
            $discounted = $discounted || !Decimal::of((string) $item['dcRt'])->isZero() || !Decimal::of((string) $item['dcAmt'])->isZero();
            $itemised = $itemised || (($item['itemClsCd'] ?? '') !== '' && $item['itemClsCd'] !== null);
        }
        if (count($bands) > 1 || $discounted || $itemised) {
            $missing = [];
            foreach ($items as $item) {
                if (($item['itemClsCd'] ?? '') === '' || $item['itemClsCd'] === null) {
                    $missing[] = $item['itemCd'];
                }
            }
            if ($missing !== []) {
                $sorted = $bands;
                sort($sorted);
                $reason = count($bands) > 1 ? 'mixed-band (' . implode(', ', $sorted) . ')' : 'discounted or classified';
                throw new InvalidArgumentException(
                    "SaleInvoice '{$invoice['invcNo']}' is {$reason} but line(s) " . implode(', ', $missing)
                    . ' have no itemClsCd. A commodity classification code is required on every line of an itemised invoice.'
                );
            }
            $payload['items'] = array_map([self::class, 'saleLine'], $items);
        } else {
            $band = $bands[0] ?? 'B';
            $payload['taxBand'] = $band;
            // Flat path: the server books VAT on the receipt total, not summed lines.
            $rate = Tax::rate($band);
            $payload['taxAmount'] = Decimal::of((string) $invoice['totAmt'])->times($rate)
                ->div(Decimal::of('1')->plus($rate))->toFixed(2);
        }

        if (($invoice['custPin'] ?? '') !== '') {
            $payload['buyerPin'] = $invoice['custPin'];
            $payload['buyerName'] = $invoice['custNm'] ?? 'N/A';
        }
        return $payload;
    }

    /**
     * Exact request bytes: compact JSON, UTF-8, nothing escaped that Python's
     * json.dumps(separators=(",", ":"), ensure_ascii=False) leaves alone.
     */
    public static function encode(mixed $payload): string
    {
        try {
            return json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS
                | JSON_PRESERVE_ZERO_FRACTION
            );
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Payload cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }
}
