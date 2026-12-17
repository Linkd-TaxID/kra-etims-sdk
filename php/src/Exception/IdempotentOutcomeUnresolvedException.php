<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

use Throwable;

/**
 * 409 IDEMPOTENT_RESULT_LOOKUP_REQUIRED / IDEMPOTENT_IDENTITY_UNAVAILABLE /
 * IDEMPOTENCY_SCOPE_UNBOUND, or 425 in flight. Ambiguous and a conflict.
 */
class IdempotentOutcomeUnresolvedException extends ConflictException
{
    public function __construct(string $message, array $options = [], ?Throwable $previous = null)
    {
        parent::__construct($message, $options, $previous);
        $this->ambiguous = true;
    }
}
