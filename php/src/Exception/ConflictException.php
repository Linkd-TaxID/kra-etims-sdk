<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 409 or 422 conflict (IDEMPOTENCY_KEY_REUSED, FISCAL_IDENTITY_CONFLICT, ...).
 */
class ConflictException extends TaxIDException
{
}
