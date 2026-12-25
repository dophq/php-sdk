<?php

declare(strict_types=1);

namespace Dopbase\Tests\Internal;

use Dopbase\Errors\DopbaseConfigError;
use Dopbase\Internal\Duration;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DurationTest extends TestCase
{
    #[DataProvider('durations')]
    public function testReadsMillisecondsIntervalsAndUnitStringsAsSeconds(mixed $value, float $seconds): void
    {
        self::assertSame($seconds, Duration::seconds($value, 'ttl'));
    }

    /** @return iterable<array{mixed, float}> */
    public static function durations(): iterable
    {
        yield [1500, 1.5];
        yield [0, 0.0];
        yield ['500ms', 0.5];
        yield ['30s', 30.0];
        yield ['1.5m', 90.0];
        yield [' 1h ', 3600.0];
        yield ['7d', 604800.0];
        yield [new \DateInterval('P1DT1S'), 86401.0];
    }

    #[DataProvider('mistakes')]
    public function testRefusesAnythingElseNamingTheOption(mixed $value): void
    {
        $error = self::thrown(DopbaseConfigError::class, static fn() => Duration::seconds($value, 'ttl'));
        self::assertStringStartsWith('ttl must be', $error->getMessage());
    }

    /** @return iterable<array{mixed}> */
    public static function mistakes(): iterable
    {
        yield [-1];
        yield [\INF];
        yield [\NAN];
        yield ['60'];
        yield ['5 minutes'];
        yield ["5m\n1"];
        yield [''];
    }
}
