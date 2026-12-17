<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 404. `taxidNotFound` is true only when TaxID's own error body says NOT_FOUND.
 */
class NotFoundException extends TaxIDException
{
    public bool $taxidNotFound = false;
}
