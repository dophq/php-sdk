<?php

declare(strict_types=1);

namespace Dopbase\Http;

/** @internal */
final class FetchResult
{
    /** @param RuntimeSnapshot|null $snapshot null when the server answered 304 */
    public function __construct(
        public readonly ?string $etag,
        #[\SensitiveParameter]
        public readonly ?RuntimeSnapshot $snapshot,
    ) {}
}
