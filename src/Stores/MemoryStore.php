<?php

declare(strict_types=1);

namespace Dopbase\Stores;

/** Keeps entries in this process only. Useful in tests, or to share a copy between instances. */
final class MemoryStore implements CacheStore
{
    /** @var array<string, string> */
    private array $entries = [];

    public function get(string $key): ?string
    {
        return $this->entries[$key] ?? null;
    }

    public function set(string $key, string $value): void
    {
        $this->entries[$key] = $value;
    }
}
