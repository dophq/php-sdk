<?php

declare(strict_types=1);

namespace Dopbase\Tests\Internal;

use Dopbase\InjectOptions;
use Dopbase\Internal\Injector;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class InjectorTest extends TestCase
{
    /** @return array{mixed, mixed, mixed} */
    private static function everywhere(string $name): array
    {
        return [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
    }

    public function testFillsGetenvAndBothSuperglobals(): void
    {
        (new Injector())->inject(['T_A' => "line 1\nline=2"], new InjectOptions());
        self::assertSame(["line 1\nline=2", "line 1\nline=2", "line 1\nline=2"], self::everywhere('T_A'));
    }

    public function testLeavesTheProcessEnvironmentAloneWithoutPutenv(): void
    {
        (new Injector())->inject(['T_A' => '1'], new InjectOptions(putenv: false));
        self::assertSame([false, '1', '1'], self::everywhere('T_A'));
    }

    #[DataProvider('protectedNames')]
    public function testNeverSetsReservedNames(string $name): void
    {
        $before = self::everywhere($name);
        $options = new InjectOptions(override: true, allow: [$name]);
        (new Injector())->inject([$name => 'from-dopbase'], $options);
        self::assertSame($before, self::everywhere($name));
    }

    /** @return iterable<array{string}> */
    public static function protectedNames(): iterable
    {
        yield ['PATH'];
        yield ['HOME'];
        yield ['DOPBASE_SERVER'];
        yield ['XDG_CONFIG_HOME'];
        yield ['LC_ALL'];
    }

    public function testSkipsAndReportsCodeLoadingNamesUnlessAllowed(): void
    {
        // Composer sets GIT_CONFIG_COUNT for the scripts it runs, and existing variables are left alone.
        self::setEnv('GIT_CONFIG_COUNT', null);
        self::setEnv('PHP_INI_SCAN_DIR', null);
        $values = ['LD_PRELOAD' => 'x', 'PHP_INI_SCAN_DIR' => 'x', 'GIT_CONFIG_COUNT' => '1', 'T_A' => '1'];
        $result = (new Injector())->inject($values, new InjectOptions(allow: ['GIT_CONFIG_COUNT']));
        self::assertSame(['set' => 2, 'blocked' => ['LD_PRELOAD', 'PHP_INI_SCAN_DIR']], $result);
        self::assertSame([false, null, null], self::everywhere('PHP_INI_SCAN_DIR'));
        self::assertSame('1', getenv('GIT_CONFIG_COUNT'));
    }

    #[DataProvider('existing')]
    public function testLeavesExistingVariablesAloneUnlessOverrideIsOn(\Closure $put): void
    {
        $put();
        (new Injector())->inject(['T_A' => 'new'], new InjectOptions());
        self::assertNotContains('new', self::everywhere('T_A'));

        (new Injector())->inject(['T_A' => 'new'], new InjectOptions(override: true));
        self::assertSame(['new', 'new', 'new'], self::everywhere('T_A'));
    }

    /** @return iterable<string, array{\Closure(): void}> */
    public static function existing(): iterable
    {
        yield 'process' => [static function (): void {
            putenv('T_A=old');
        }];
        yield '$_ENV' => [static function (): void {
            $_ENV['T_A'] = 'old';
        }];
        yield '$_SERVER' => [static function (): void {
            $_SERVER['T_A'] = 'old';
        }];
    }

    public function testARequestHeaderCantBlockASecretOrBeReplacedByOne(): void
    {
        $_SERVER['HTTP_T_FLAG'] = 'sent by the client';
        (new Injector())->inject(['HTTP_T_FLAG' => 'secret'], new InjectOptions());
        self::assertSame(['secret', 'secret', 'sent by the client'], self::everywhere('HTTP_T_FLAG'));
    }

    public function testFiltersWithOnlyExcludeAndPrefix(): void
    {
        $values = ['T_A' => '1', 'T_B' => '2', 'T_C' => '3', 'OTHER_D' => '4'];
        $options = new InjectOptions(only: ['T_A', 'T_B', 'OTHER_D'], exclude: ['T_B'], prefix: 'T_');
        self::assertSame(1, (new Injector())->inject($values, $options)['set']);
        self::assertSame('1', getenv('T_A'));
    }

    public function testUpdatesAndRemovesOnlyTheNamesItSet(): void
    {
        putenv('T_MINE=app');
        $injector = new Injector();
        $injector->inject(['T_MINE' => 'x', 'T_A' => '1', 'T_B' => '1'], new InjectOptions());
        $injector->inject(['T_A' => '2'], new InjectOptions());
        self::assertSame(['2', '2', '2'], self::everywhere('T_A'));
        self::assertSame([false, null, null], self::everywhere('T_B'));
        self::assertSame('app', getenv('T_MINE'));
    }
}
