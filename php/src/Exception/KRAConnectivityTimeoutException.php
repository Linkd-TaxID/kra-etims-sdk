<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 503 KRA_CONNECTIVITY_TIMEOUT: the 24-hour VSCU offline ceiling was reached.
 */
class KRAConnectivityTimeoutException extends TaxIDException
{
}
