<?php

declare(strict_types=1);

namespace Dopbase\Internal;

/**
 * The values in use.
 *
 * @internal
 */
final class Held
{
    /**
     * @param 'live'|'store' $source
     * @param array<string, string> $raw the server's values over the defaults
     * @param mixed $values $raw, or the schema's output
     */
    public function __construct(
        #[\SensitiveParameter]
        public readonly StoredState $stored,
        public readonly string $source,
        #[\SensitiveParameter]
        public readonly array $raw,
        #[\SensitiveParameter]
        public readonly mixed $values,
    ) {}
}
