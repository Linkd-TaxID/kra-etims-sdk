<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 409 on a credit-note route, with the existing credit note when TaxID names it.
 */
class CreditNoteConflictException extends ConflictException
{
    public ?int $existingCreditNoteId = null;
    public ?string $existingCuInvoiceNo = null;
}
