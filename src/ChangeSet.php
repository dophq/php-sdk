<?php

declare(strict_types=1);

namespace Dopbase;

/** What changed between two sets of values. Key names only, never values. */
final class ChangeSet
{
    /**
     * @param list<string> $added
     * @param list<string> $changed
     * @param list<string> $removed
     */
    public function __construct(
        public readonly array $added = [],
        public readonly array $changed = [],
        public readonly array $removed = [],
    ) {}

    /**
     * @internal
     *
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    public static function between(
        #[\SensitiveParameter]
        array $before,
        #[\SensitiveParameter]
        array $after,
    ): self {
        $added = $changed = [];
        foreach ($after as $key => $value) {
            if (!\array_key_exists($key, $before)) {
                $added[] = (string) $key;
            } elseif ($before[$key] !== $value) {
                $changed[] = (string) $key;
            }
        }
        $removed = array_map(strval(...), array_keys(array_diff_key($before, $after)));

        return new self($added, $changed, $removed);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return [...$this->added, ...$this->changed, ...$this->removed];
    }

    public function isEmpty(): bool
    {
        return $this->keys() === [];
    }
}
