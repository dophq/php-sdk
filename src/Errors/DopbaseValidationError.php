<?php

declare(strict_types=1);

namespace Dopbase\Errors;

/**
 * The response, or the values checked against `schema`, didn't pass validation.
 *
 * Throw one from your own schema to name the keys that are wrong. Its issues
 * reach logs, so keep secret values out of them.
 */
class DopbaseValidationError extends DopbaseError
{
    /** @param list<DopbaseIssue> $issues */
    public function __construct(
        string $message,
        public readonly array $issues,
        string $errorCode = 'VALIDATION_FAILED',
        ?string $requestId = null,
    ) {
        parent::__construct($message, $errorCode, null, $requestId);
    }
}
