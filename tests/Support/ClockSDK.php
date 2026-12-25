<?php

declare(strict_types=1);

namespace Dopbase\Tests\Support;

use Dopbase\DopbaseSDK;

/**
 * An SDK whose clock the test sets. The clock is static so that several
 * instances, standing in for several PHP-FPM requests, share it.
 *
 * @template T = array<string, string>
 *
 * @extends DopbaseSDK<T>
 */
final class ClockSDK extends DopbaseSDK
{
    public static float $now = 0;

    /** @var list<float> */
    public static array $pauses = [];

    protected function now(): float
    {
        return self::$now;
    }

    protected function pause(float $seconds): void
    {
        self::$pauses[] = $seconds;
        self::$now += $seconds;
    }
}
