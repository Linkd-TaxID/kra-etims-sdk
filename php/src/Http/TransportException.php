<?php

declare(strict_types=1);

namespace TaxID\Etims\Http;

use RuntimeException;
use Throwable;

final class TransportException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $requestNotSent = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
