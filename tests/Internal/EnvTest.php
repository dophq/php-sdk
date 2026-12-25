<?php

declare(strict_types=1);

namespace Dopbase\Tests\Internal;

use Dopbase\Internal\Env;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class EnvTest extends TestCase
{
    #[DataProvider('places')]
    public function testReadsAVariableWhereverTheServerPutIt(\Closure $put): void
    {
        $put('DOPBASE_X', 'value');
        self::assertSame('value', Env::read('DOPBASE_X'));
    }

    /** @return iterable<string, array{\Closure(string, string): void}> */
    public static function places(): iterable
    {
        yield 'process' => [static function (string $name, string $value): void {
            putenv("{$name}={$value}");
        }];
        yield '$_ENV' => [static function (string $name, string $value): void {
            $_ENV[$name] = $value;
        }];
        yield '$_SERVER' => [static function (string $name, string $value): void {
            $_SERVER[$name] = $value;
        }];
    }

    public function testSkipsAnEmptyValueForTheNextPlace(): void
    {
        putenv('DOPBASE_X=');
        $_SERVER['DOPBASE_X'] = 'value';
        self::assertSame('value', Env::read('DOPBASE_X'));
    }

    public function testTakeHidesAVariableEverywhereButFromRead(): void
    {
        putenv('DOPBASE_X=value');
        $_ENV['DOPBASE_X'] = $_SERVER['DOPBASE_X'] = 'value';
        Env::take('DOPBASE_X', true);
        self::assertFalse(getenv('DOPBASE_X'));
        self::assertArrayNotHasKey('DOPBASE_X', $_ENV);
        self::assertArrayNotHasKey('DOPBASE_X', $_SERVER);
        self::assertSame('value', Env::read('DOPBASE_X'));
    }
}
