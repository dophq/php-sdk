<?php

declare(strict_types=1);

namespace Dopbase\Errors;

/**
 * Base class for every error the SDK throws. Messages never contain secret
 * values or the token.
 */
class DopbaseError extends \RuntimeException
{
    /**
     * @param string $errorCode stable: the server's error code, or one of the SDK's own. Not
     *                          `getCode()`, which PHP keeps for integers
     * @param int|null $status set only when the error came from a response
     * @param string|null $requestId the server's id for the request; quote it when reporting a problem
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly ?int $status = null,
        public readonly ?string $requestId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** Worth retrying, and worth falling back to the stored copy for. */
    public function isAvailabilityError(): bool
    {
        return false;
    }

    /** The token must stop pulling secrets. */
    public function isAccessError(): bool
    {
        return false;
    }
}
