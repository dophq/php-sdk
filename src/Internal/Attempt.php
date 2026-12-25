<?php

declare(strict_types=1);

namespace Dopbase\Internal;

/**
 * The last check any process made, kept next to the stored copy.
 *
 * Under PHP-FPM each request starts with empty memory. Without this, every
 * request during an outage would wait out the timeout and retries again, and
 * all of them would ask at once each time `ttl` runs out.
 *
 * @internal
 */
final class Attempt
{
    /** The check is still running, or it succeeded and the stored copy is newer than this. */
    public const ASKING = 'asking';
    /** The server couldn't be reached, or its values didn't pass the schema. */
    public const FAILED = 'failed';
    /** The server refused, so no process may serve the copy without asking for itself. */
    public const REFUSED = 'refused';

    /**
     * @param float $at Unix seconds
     * @param self::ASKING|self::FAILED|self::REFUSED $outcome
     */
    public function __construct(
        public readonly float $at,
        public readonly string $outcome,
    ) {}
}
