<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 403 WORKER_DEFERRED: refused before dispatch; retry with the same key and body.
 */
class WorkerDeferredException extends AuthorizationException
{
}
