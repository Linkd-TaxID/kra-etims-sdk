<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 429: honour `retryAfter`. Not retried automatically.
 */
class RateLimitException extends TaxIDException
{
}
