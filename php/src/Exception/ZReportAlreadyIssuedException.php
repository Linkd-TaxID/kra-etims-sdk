<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 409 Z_REPORT_ALREADY_ISSUED.
 */
class ZReportAlreadyIssuedException extends ConflictException
{
    public ?string $reportDate = null;
}
