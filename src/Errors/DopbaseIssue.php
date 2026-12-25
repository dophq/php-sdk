<?php

declare(strict_types=1);

namespace Dopbase\Errors;

final class DopbaseIssue
{
    /** @param string|null $key the secret's key, when the issue is about one key */
    public function __construct(
        public readonly string $message,
        public readonly ?string $key = null,
    ) {}
}
