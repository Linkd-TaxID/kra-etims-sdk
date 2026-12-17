<?php

declare(strict_types=1);

namespace TaxID\Etims;

/**
 * Structural checks on fiscal outcome bodies, mirroring the Python SDK's strict
 * result models. A failure on a mutation is ambiguous, never success.
 */
final class ResultValidator
{
    public const FISCAL_STATUSES = [
        'SIGNED', 'PENDING_SYNC', 'OUTCOME_UNKNOWN', 'RECONCILIATION_REQUIRED', 'NOT_SENT', 'FAILED', 'SYNCED',
    ];
    /** Fields that must be non-blank before a SIGNED result counts as signed. */
    public const SIGNED_EVIDENCE_FIELDS = ['cuInvoiceNumber', 'sdcId', 'receiptSignature'];

    private const STOCK_STATUSES = ['SYNCED', 'REJECTED', 'OUTCOME_UNKNOWN'];
    private const OPTIONAL_STRINGS = [
        'clientReference', 'requestId', 'cuInvoiceNumber', 'sdcId', 'receiptSignature', 'kraQrPayload', 'vscuTimestamp',
    ];

    /** @param array<string, mixed> $body */
    public static function hasSignedEvidence(array $body): bool
    {
        foreach (self::SIGNED_EVIDENCE_FIELDS as $field) {
            if (!is_string($body[$field] ?? null) || trim($body[$field]) === '') {
                return false;
            }
        }
        return true;
    }

    /** Null when valid, otherwise a short reason. */
    public static function problem(string $kind, mixed $value): ?string
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return 'not a JSON object';
        }
        $body = $value;
        switch ($kind) {
            case 'sale':
            case 'saleStatus':
            case 'creditNote':
                if ($kind === 'creditNote') {
                    if (!self::positiveInt($body['creditNoteId'] ?? null)) {
                        return 'creditNoteId missing or invalid';
                    }
                    if (!self::positiveInt($body['originalPurchaseId'] ?? null)) {
                        return 'originalPurchaseId missing or invalid';
                    }
                } elseif (!self::positiveInt($body['purchaseId'] ?? null)) {
                    return 'purchaseId missing or invalid';
                }
                if (!in_array($body['status'] ?? null, self::FISCAL_STATUSES, true)) {
                    return 'unknown status ' . json_encode($body['status'] ?? null);
                }
                foreach (self::OPTIONAL_STRINGS as $field) {
                    if (!self::optionalString($body[$field] ?? null)) {
                        return "{$field} must be a string or null";
                    }
                }
                if ($kind === 'saleStatus' && !self::optionalString($body['failureReason'] ?? null)) {
                    return 'failureReason must be a string or null';
                }
                if ($body['status'] === 'SIGNED' && !self::hasSignedEvidence($body)) {
                    return 'SIGNED without CU invoice number, device identity and receipt signature';
                }
                return null;
            case 'saleOriginal':
                return self::positiveInt($body['purchaseId'] ?? null) ? null : 'purchaseId missing or invalid';
        }
        return null;
    }

    private static function positiveInt(mixed $v): bool
    {
        return is_int($v) && $v > 0;
    }

    private static function optionalString(mixed $v): bool
    {
        return $v === null || is_string($v);
    }
}
