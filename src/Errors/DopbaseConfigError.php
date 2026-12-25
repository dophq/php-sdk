<?php

declare(strict_types=1);

namespace Dopbase\Errors;

/** Missing or invalid host, token or options. */
class DopbaseConfigError extends DopbaseError
{
    public function __construct(string $message, string $errorCode = 'CONFIG_INVALID')
    {
        parent::__construct($message, $errorCode);
    }
}
