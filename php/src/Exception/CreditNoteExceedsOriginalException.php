<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 422 CREDIT_NOTE_EXCEEDS_ORIGINAL / CREDIT_NOTE_QUANTITY_EXCEEDS_ORIGINAL.
 */
class CreditNoteExceedsOriginalException extends TaxIDException
{
    public ?string $remaining = null;
    public ?string $alreadyReversed = null;
    public ?int $originalItemSeq = null;
    public ?string $remainingQuantity = null;
}
