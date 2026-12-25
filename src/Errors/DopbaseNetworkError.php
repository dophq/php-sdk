<?php

declare(strict_types=1);

namespace Dopbase\Errors;

/** The server couldn't be reached, or didn't answer in time. */
class DopbaseNetworkError extends DopbaseError
{
    public function isAvailabilityError(): bool
    {
        return true;
    }
}
