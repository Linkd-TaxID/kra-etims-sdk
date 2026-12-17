<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 422 from a stock route whose body is the operation result with status REJECTED.
 * Not ambiguous; correct the operation and submit a new one.
 */
class StockRejectedException extends TaxIDException
{
    /** @var array<string, mixed>|null */
    public ?array $result = null;
}
