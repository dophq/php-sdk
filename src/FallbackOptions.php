<?php

declare(strict_types=1);

namespace Dopbase;

use Dopbase\Stores\CacheStore;

final class FallbackOptions
{
    /**
     * @param CacheStore|null $store where to keep the encrypted copy; a `FileStore` when null
     * @param int|float|string|\DateInterval $maxAge how old a stored copy may be and still be used
     *                                               when the server is down
     */
    public function __construct(
        public readonly ?CacheStore $store = null,
        public readonly int|float|string|\DateInterval $maxAge = '7d',
    ) {}
}
