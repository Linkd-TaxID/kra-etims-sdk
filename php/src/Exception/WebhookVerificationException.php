<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/** An inbound webhook's signature is missing, malformed, stale or wrong. Answer 401. */
class WebhookVerificationException extends AuthenticationException
{
}
