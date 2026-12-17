<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

use RuntimeException;
use Throwable;

/**
 * Base of every TaxID SDK error, ported from the Python and TypeScript SDKs.
 *
 * Python uses multiple inheritance; PHP classes have one parent, so the
 * cross-cutting facts are flags on every error. Branch on them, not only on
 * the class:
 *
 *   $ambiguous   the original mutation may have been applied: look it up with
 *                the same idempotency key, never resend under a new one
 *   $retryable   safe to retry with the same key and byte-identical body
 *                (after $retryAfter when present)
 *
 * The TaxID machine code is $errorCode (PHP reserves getCode() for an int).
 */
class TaxIDException extends RuntimeException
{
    public ?string $errorCode;
    /** KRA resultCd for application errors inside a 200 body, or the control-unit code. */
    public ?string $resultCd;
    public bool $ambiguous;
    public bool $retryable;
    public ?string $idempotencyKey;
    /** Parsed error body, when there was one. */
    public mixed $body;
    public ?int $httpStatus = null;
    public ?string $requestId = null;
    public ?string $environment = null;
    public ?string $retryAfter = null;
    /** A failed mutation that must be reconciled against the original before any replay. */
    public bool $requiresReconciliation = false;
    /** Control-unit error code from a VSCU problem-details body (`vscu_code`). */
    public ?string $vscuCode = null;

    /**
     * @param array{code?: ?string, resultCd?: ?string, ambiguous?: bool, retryable?: bool, idempotencyKey?: ?string, body?: mixed} $options
     */
    public function __construct(string $message, array $options = [], ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->errorCode = $options['code'] ?? null;
        $this->resultCd = $options['resultCd'] ?? null;
        $this->ambiguous = $options['ambiguous'] ?? false;
        $this->retryable = $options['retryable'] ?? false;
        $this->idempotencyKey = $options['idempotencyKey'] ?? null;
        $this->body = $options['body'] ?? null;
    }
}
