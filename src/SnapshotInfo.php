<?php

declare(strict_types=1);

namespace Dopbase;

/** Where the values came from and how fresh they are. */
final class SnapshotInfo
{
    /**
     * @param \DateTimeImmutable $fetchedAt when the server last confirmed these values
     * @param 'live'|'store' $source 'store' when the values came from the encrypted copy and this
     *                               process hasn't confirmed them with the server
     * @param bool $stale the last check failed, or checking stopped after the token was refused
     */
    public function __construct(
        public readonly string $project,
        public readonly string $projectId,
        public readonly string $environment,
        public readonly string $environmentId,
        public readonly string $revision,
        public readonly \DateTimeImmutable $fetchedAt,
        public readonly string $source,
        public readonly bool $stale,
    ) {}
}
