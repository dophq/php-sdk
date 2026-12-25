<?php

declare(strict_types=1);

namespace Dopbase\Errors;

/** The token belongs to a different environment than `env` names. */
class DopbaseScopeError extends DopbaseError
{
    public function isAccessError(): bool
    {
        return true;
    }
}
