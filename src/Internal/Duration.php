<?php

declare(strict_types=1);

namespace Dopbase\Internal;

use Dopbase\Errors\DopbaseConfigError;

/** @internal */
final class Duration
{
    private const UNITS = ['ms' => 0.001, 's' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];

    /** @return float seconds. A bare number is milliseconds, as in the Node SDK. */
    public static function seconds(int|float|string|\DateInterval $value, string $option): float
    {
        if ($value instanceof \DateInterval) {
            $start = new \DateTimeImmutable('@0');
            $seconds = (float) $start->add($value)->format('U.u');
        } elseif (\is_string($value)) {
            $matched = preg_match('/\A(\d+(?:\.\d+)?)(ms|s|m|h|d)\z/', trim($value), $match) === 1;
            $seconds = $matched ? (float) $match[1] * self::UNITS[$match[2]] : -1;
        } else {
            $seconds = is_finite($value) ? $value / 1000 : -1;
        }
        if ($seconds < 0) {
            throw new DopbaseConfigError(
                "{$option} must be a number of milliseconds or a duration like '30s', '5m' or '1h'.",
            );
        }

        return (float) $seconds;
    }
}
