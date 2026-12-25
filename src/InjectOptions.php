<?php

declare(strict_types=1);

namespace Dopbase;

final class InjectOptions
{
    /**
     * @param bool $override replace variables that are already set
     * @param list<string>|null $only only these keys
     * @param list<string> $exclude never these keys
     * @param string|null $prefix only keys that start with this
     * @param list<string> $allow code-loading names (`LD_PRELOAD`, `PHPRC`, ...) to inject anyway
     * @param bool $keepToken leave `DOPBASE_TOKEN` in the environment after loading
     * @param bool $sync write later changes into the environment too
     * @param bool $putenv also call `putenv()`. Turn it off on threaded servers, where the process
     *                     environment is shared between requests
     */
    public function __construct(
        public readonly bool $override = false,
        public readonly ?array $only = null,
        public readonly array $exclude = [],
        public readonly ?string $prefix = null,
        public readonly array $allow = [],
        public readonly bool $keepToken = false,
        public readonly bool $sync = false,
        public readonly bool $putenv = true,
    ) {}
}
