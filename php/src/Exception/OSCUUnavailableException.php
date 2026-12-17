<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 503 with `oscu_code`: transient OSCU failure. Ambiguous on a mutation.
 */
class OSCUUnavailableException extends TaxIDException
{
    public ?string $oscuCode = null;
}
