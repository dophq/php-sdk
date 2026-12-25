<?php

declare(strict_types=1);

namespace Dopbase\Stores;

/**
 * Keeps the encrypted copy of the last good secrets. Values arrive already
 * encrypted, so a store never sees plaintext. Throw when something goes
 * wrong; the SDK logs it and carries on.
 */
interface CacheStore
{
    /** @param string $key lowercase hex */
    public function get(string $key): ?string;

    /** @param string $value raw bytes */
    public function set(string $key, string $value): void;
}
