<?php

declare(strict_types=1);

namespace Dopbase\Errors;

/**
 * The token is missing, revoked, expired, or isn't a runner token. Never
 * falls back to a stored copy.
 */
class DopbaseAuthError extends DopbaseError
{
    public function isAccessError(): bool
    {
        return true;
    }
}
