<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

use Throwable;

/**
 * The outcome of a mutation is unknown: timeout after sending, 500/502/504, 503 on a
 * mutation, or an unusable 2xx body. Inspect the original (findSale() /
 * getSaleStatus()) before any replay, and never resend under a new key.
 */
class AmbiguousStateException extends TaxIDException
{
    public const DEFAULT_MESSAGE = 'Outcome unknown; inspect the original operation with the same idempotency key before any replay.';

    public function __construct(string $message = self::DEFAULT_MESSAGE, array $options = [], ?Throwable $previous = null)
    {
        parent::__construct($message, ['ambiguous' => true] + $options, $previous);
        $this->ambiguous = true;
    }
}
