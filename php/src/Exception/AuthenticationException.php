<?php

declare(strict_types=1);

namespace TaxID\Etims\Exception;

/**
 * 401: missing or inactive credential, or an invalid webhook signature.
 */
class AuthenticationException extends TaxIDException
{
}
