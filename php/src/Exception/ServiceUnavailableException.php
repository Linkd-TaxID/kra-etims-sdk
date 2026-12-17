<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * Service unavailable on a read, or a request that provably never left the client.
 */
class ServiceUnavailableException extends TaxIDException
{
}
