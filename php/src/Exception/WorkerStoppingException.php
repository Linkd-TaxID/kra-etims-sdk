<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 503 WORKER_STOPPING: refused before dispatch; retryable.
 */
class WorkerStoppingException extends ServiceUnavailableException
{
}
