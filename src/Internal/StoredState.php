<?php

declare(strict_types=1);

namespace Dopbase\Internal;

use Dopbase\Http\RuntimeSnapshot;

/**
 * What the SDK holds, and what a store keeps (encrypted).
 *
 * @internal
 */
final class StoredState
{
    /** @param float $fetchedAt when the server last confirmed these values, in Unix seconds */
    public function __construct(
        #[\SensitiveParameter]
        public readonly RuntimeSnapshot $snapshot,
        public readonly ?string $etag,
        public readonly float $fetchedAt,
    ) {}
}
