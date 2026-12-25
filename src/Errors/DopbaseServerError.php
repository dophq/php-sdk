<?php

declare(strict_types=1);

namespace Dopbase\Errors;

/** The server answered with a 5xx, 408 or 429. */
class DopbaseServerError extends DopbaseError
{
    /** @param float|null $retryAfter seconds, from the Retry-After header */
    public function __construct(
        string $message,
        string $errorCode,
        ?int $status = null,
        ?string $requestId = null,
        public readonly ?float $retryAfter = null,
    ) {
        parent::__construct($message, $errorCode, $status, $requestId);
    }

    public function isAvailabilityError(): bool
    {
        return true;
    }
}
