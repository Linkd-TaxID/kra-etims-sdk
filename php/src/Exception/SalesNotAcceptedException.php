<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 503 SALES_NOT_ACCEPTED: this process takes no sales; nothing was stored or sent.
 * Not ambiguous. Retrying the same URL will not help: point baseUrl at the TaxID API origin.
 */
class SalesNotAcceptedException extends ServiceUnavailableException
{
}
