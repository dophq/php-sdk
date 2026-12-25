<?php

declare(strict_types=1);

namespace Dopbase\Tests;

use Dopbase\ChangeSet;
use Dopbase\Errors\DopbaseAuthError;
use Dopbase\Errors\DopbaseConfigError;
use Dopbase\Errors\DopbaseError;
use Dopbase\Errors\DopbaseIssue;
use Dopbase\Errors\DopbaseNetworkError;
use Dopbase\Errors\DopbaseUnsupportedServerError;
use Dopbase\Errors\DopbaseValidationError;
use Dopbase\Http\HttpResponse;
use Dopbase\InjectOptions;
use Dopbase\Stores\CacheStore;
use Dopbase\Stores\MemoryStore;
use Dopbase\Tests\Support\ClockSDK;
use Dopbase\Tests\Support\ScriptedServer;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;

final class DopbaseSDKTest extends TestCase
{
    private ScriptedServer $server;
    private MemoryStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new ScriptedServer(['A' => '1', 'B' => '2']);
        $this->store = new MemoryStore();
    }

    /**
     * A new process with the same store: what each PHP-FPM request gets.
     *
     * @return ClockSDK<mixed>
     */
    private function sdk(mixed ...$options): ClockSDK
    {
        return new ClockSDK(...$options + [
            'host' => 'acme.dopbase.dev',
            'token' => self::TOKEN,
            'retries' => 0,
            'fallback' => $this->store,
            'transport' => $this->server,
        ]);
    }

    // Reading values

    public function testLoadsOnceAndReadsFromMemory(): void
    {
        $env = $this->sdk()->load();
        self::assertSame('1', $env->get('A'));
        self::assertSame(['A' => '1', 'B' => '2'], $env->load()->getAll());
        self::assertSame(1, $this->server->count());
    }

    public function testThrowsBeforeLoad(): void
    {
        $error = self::thrown(DopbaseError::class, fn() => $this->sdk()->get('A'));
        self::assertSame('NOT_LOADED', $error->errorCode);
        self::assertNull($this->sdk()->snapshot());
    }

    public function testTellsAMissingKeyFromAnEmptyValue(): void
    {
        $this->server->values = ['EMPTY' => ''];
        $env = $this->sdk()->load();
        self::assertSame(['', true], [$env->get('EMPTY'), $env->has('EMPTY')]);
        self::assertSame([null, false], [$env->get('NOPE'), $env->has('NOPE')]);
    }

    public function testRequireNamesTheMissingKeyAndEnvironment(): void
    {
        $env = $this->sdk()->load();
        self::assertSame('1', $env->require('A'));
        $error = self::thrown(DopbaseError::class, static fn() => $env->require('NOPE'));
        self::assertSame(['KEY_MISSING', 'NOPE isn\'t set in "dev".'], [$error->errorCode, $error->getMessage()]);
    }

    public function testUsesDefaultsOnlyForKeysTheServerLacks(): void
    {
        $env = $this->sdk(defaults: ['A' => 'default', 'C' => 'default'])->load();
        self::assertSame(['1', 'default'], [$env->get('A'), $env->get('C')]);
    }

    public function testRefusesDefaultsThatArentStrings(): void
    {
        self::thrown(DopbaseConfigError::class, fn() => $this->sdk(defaults: ['PORT' => 3000]));
        self::thrown(DopbaseConfigError::class, fn() => $this->sdk(defaults: ['A=B' => 'x']));
    }

    public function testKeepsNamesThatLookLikeNumbers(): void
    {
        $this->server->values = ['123' => 'x'];
        $env = $this->sdk()->load(inject: true);
        self::assertSame(['x', 'x'], [$env->get('123'), getenv('123')]);

        $keys = null;
        $env->onChange(static function (mixed $values, ChangeSet $changes) use (&$keys): void {
            $keys = $changes->keys();
        }, ['123']);
        $this->server->publish(['456' => 'y'], 'r2');
        $env->refresh();
        self::assertSame(['456', '123'], $keys);
    }

    public function testSnapshotSaysWhereTheValuesCameFrom(): void
    {
        $info = $this->sdk()->load()->snapshot();
        self::assertSame(
            ['shop', 'prj_1', 'dev', 'env_1', 'r1', ClockSDK::$now, 'live', false],
            [$info?->project, $info?->projectId, $info?->environment, $info?->environmentId, $info?->revision,
                (float) $info?->fetchedAt->format('U.u'), $info?->source, $info?->stale],
        );
    }

    // Schema

    public function testReadsTheSchemasOutputFromArraysAndObjects(): void
    {
        $array = $this->sdk(schema: static fn(array $values) => ['A' => (int) $values['A']])->load();
        self::assertSame([1, null, ['A' => 1]], [$array->get('A'), $array->get('B'), $array->getAll()]);

        $object = $this->sdk(schema: static fn(array $values) => new class ((int) $values['A']) {
            private string $B = 'private';

            public function __construct(public readonly int $A) {}

            public function b(): string
            {
                return $this->B;
            }
        })->load();
        self::assertSame([1, null], [$object->get('A'), $object->get('B')]);
    }

    public function testKeepsTheValuesWhenTheSchemaReturnsNothing(): void
    {
        $env = $this->sdk(schema: static function (array $values): void {})->load();
        self::assertSame(['A' => '1', 'B' => '2'], $env->getAll());
    }

    public function testNamesTheKeysASchemaRefused(): void
    {
        $schema = static fn() => throw new DopbaseValidationError('bad', [
            new DopbaseIssue('must be a URL', 'A'),
            new DopbaseIssue('must be a number', 'B'),
        ]);
        $error = self::thrown(DopbaseValidationError::class, fn() => $this->sdk(schema: $schema)->load());
        self::assertSame('SCHEMA_INVALID', $error->errorCode);
        self::assertSame(
            "2 secrets in \"dev\" don't match your schema:\n  - A: must be a URL\n  - B: must be a number\n"
            . 'Fix them in Dopbase, or change the schema.',
            $error->getMessage(),
        );
    }

    public function testNamesOnlyTheTypeOfAnyOtherException(): void
    {
        $this->server->values = ['A' => 'hunter2'];
        $schema = static fn(array $values) => throw new \DomainException("bad value {$values['A']}");
        $error = self::thrown(DopbaseValidationError::class, fn() => $this->sdk(schema: $schema)->load());
        self::assertStringContainsString("1 secret in \"dev\" doesn't match your schema:\n  - the schema threw DomainException\n", $error->getMessage());
        self::assertStringNotContainsString('hunter2', $error->getMessage());
        self::assertNull($error->getPrevious());
    }

    /** Whoops, Sentry and Symfony's error page print the arguments of every frame. */
    public function testTheArgumentsInAnErrorsTraceDontShowValues(): void
    {
        ini_set('zend.exception_ignore_args', '0');
        $this->server->values = ['A' => 'hunter2'];
        $schema = static fn() => throw new \DomainException();
        $error = self::thrown(DopbaseValidationError::class, fn() => $this->sdk(schema: $schema)->load());
        $frames = array_filter(
            $error->getTrace(),
            static fn(array $frame) => preg_match('/^Dopbase\\\\(?!Tests)/', $frame['class'] ?? '') === 1,
        );
        self::assertContains('apply', array_column($frames, 'function'));
        self::assertStringNotContainsString('hunter2', print_r(array_column($frames, 'args'), true));
    }

    public function testNamesTheFieldsOfALaravelValidationException(): void
    {
        $schema = static fn() => throw new class ('hunter2') extends \Exception {
            /** @return array<string, list<string>> */
            public function errors(): array
            {
                return ['PORT' => ['The PORT field is required when MODE is hunter2.']];
            }
        };
        $error = self::thrown(DopbaseValidationError::class, fn() => $this->sdk(schema: $schema)->load());
        self::assertEquals([new DopbaseIssue("didn't pass validation", 'PORT')], $error->issues);
        self::assertStringNotContainsString('hunter2', (string) $error);
    }

    // A new process each time, as under PHP-FPM

    public function testANewProcessSkipsTheServerInsideTtl(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 59;
        $env = $this->sdk()->load();
        self::assertSame(['1', 'store', false], [$env->get('A'), $env->snapshot()?->source, $env->snapshot()->stale]);
        self::assertSame(1, $this->server->count());
    }

    public function testANewProcessPastTtlSendsTheEtagAndA304RenewsTheCopy(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 60;
        self::assertSame('live', $this->sdk()->load()->snapshot()?->source);
        self::assertSame([2, '"r1"'], [$this->server->count(), $this->server->lastEtag()]);

        ClockSDK::$now += 59;
        $this->sdk()->load();
        self::assertSame(2, $this->server->count());
    }

    public function testACopyDatedInTheFutureIsCheckedOnceItIsATtlAway(): void
    {
        $this->sdk()->load();
        ClockSDK::$now -= 3600;
        $this->sdk()->load();
        self::assertSame(2, $this->server->count());
    }

    public function testAsksTheServerWhenTheCopyInsideTtlFailsTheSchema(): void
    {
        $this->sdk()->load();
        $this->server->publish(['A' => '1', 'NEW' => 'x'], 'r2');
        $schema = static fn(array $values) => $values['NEW'] ?? throw new \DomainException();
        self::assertSame('x', $this->sdk(schema: $schema)->load()->getAll());
        self::assertNull($this->server->lastEtag());
    }

    public function testUsesACopyOnlyForTheEnvironmentEnvNames(): void
    {
        $this->sdk()->load();
        $this->sdk(env: 'shop/dev')->load();
        $this->sdk(env: 'env_1')->load();
        self::assertSame(1, $this->server->count());

        $this->sdk(env: 'shop/prod')->load();
        self::assertSame([2, null], [$this->server->count(), $this->server->lastEtag()]);
    }

    public function testOnceAsksInEveryProcess(): void
    {
        $this->sdk(refresh: 'once')->load();
        $env = $this->sdk(refresh: 'once')->load();
        self::assertSame(2, $this->server->count());
        ClockSDK::$now += 3600;
        $env->load();
        self::assertSame(2, $this->server->count());
    }

    public function testFallsBackToTheCopyWhenTheServerIsDown(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 3600;
        $this->server->down();
        $env = $this->sdk()->load();
        self::assertSame(['1', 'store', true], [$env->get('A'), $env->snapshot()?->source, $env->snapshot()->stale]);
        self::assertStringContainsString('Nothing is answering at https://acme.dopbase.dev', $this->logged());
    }

    public function testOnlyOneProcessPerTtlWaitsOutAnOutage(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 3600;
        $this->server->down();
        $this->sdk()->load();
        ClockSDK::$now += 59;
        $env = $this->sdk()->load();
        self::assertSame(2, $this->server->count());
        self::assertTrue($env->snapshot()?->stale);

        ClockSDK::$now += 1;
        $this->server->up();
        self::assertFalse($this->sdk()->load()->snapshot()?->stale);
        self::assertSame(3, $this->server->count());
    }

    public function testProcessesThatStartDuringACheckUseTheCopyInsteadOfAskingToo(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 61;
        $sources = [];
        $this->server->answer = function () use (&$sources) {
            $this->server->up();
            $other = $this->sdk()->load();
            $sources[] = [$other->snapshot()?->source, $other->snapshot()?->stale];

            return ScriptedServer::error(503, 'UNAVAILABLE');
        };
        $this->sdk()->load();
        self::assertSame([['store', false]], $sources);
        self::assertSame(2, $this->server->count());
    }

    public function testProcessesWaitForTheCheckOnceTheCopyIsPastMaxStale(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 601;
        $this->server->answer = function () {
            $this->server->up();
            $this->server->publish(['A' => 'new'], 'r2');
            self::assertSame('new', $this->sdk()->load()->get('A'));

            return ScriptedServer::error(503, 'UNAVAILABLE');
        };
        $this->sdk()->load();
        self::assertSame(3, $this->server->count());
    }

    public function testNeverFallsBackOnARefusedTokenInAnyProcess(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 61;
        $this->server->refuse(401, 'AUTHENTICATION_INVALID');
        self::thrown(DopbaseAuthError::class, fn() => $this->sdk()->load());
        self::thrown(DopbaseAuthError::class, fn() => $this->sdk()->load());
        // One that starts while another is asking must not get the copy either.
        $this->server->answer = function () {
            $this->server->refuse(401, 'AUTHENTICATION_INVALID');
            self::thrown(DopbaseAuthError::class, fn() => $this->sdk()->load());

            return ScriptedServer::error(401, 'AUTHENTICATION_INVALID');
        };
        self::thrown(DopbaseAuthError::class, fn() => $this->sdk()->load());
    }

    public function testIgnoresACopyOlderThanFallbackMaxAge(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 7 * 86400 + 1;
        $this->server->down();
        self::thrown(DopbaseNetworkError::class, fn() => $this->sdk()->load());
    }

    public function testThrowsWithNoServerAndNoCopy(): void
    {
        $this->server->down();
        $error = self::thrown(DopbaseNetworkError::class, fn() => $this->sdk()->load());
        self::assertSame('CONNECTION_REFUSED', $error->errorCode);
    }

    public function testKeepsTheOldCopyWhenNewValuesFailTheSchema(): void
    {
        $schema = static fn(array $values) => is_numeric($values['A']) ? $values : throw new \DomainException();
        $this->sdk(schema: $schema)->load();
        ClockSDK::$now += 61;
        $this->server->publish(['A' => 'oops'], 'r2');
        $env = $this->sdk(schema: $schema)->load();
        self::assertSame(['1', true], [$env->get('A'), $env->snapshot()?->stale]);
        self::assertStringContainsString("doesn't match your schema", $this->logged());

        $this->sdk(schema: $schema)->load();
        self::assertSame(2, $this->server->count());
    }

    public function testOnceThrowsWhenNewValuesFailTheSchemaEvenWithACopy(): void
    {
        $schema = static fn(array $values) => is_numeric($values['A']) ? $values : throw new \DomainException();
        $this->sdk(refresh: 'once', schema: $schema)->load();
        $this->server->publish(['A' => 'oops'], 'r2');
        self::thrown(DopbaseValidationError::class, fn() => $this->sdk(refresh: 'once', schema: $schema)->load());
    }

    public function testReportsTheOutageNotTheSchemaWhenTheCopyFailsIt(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 61;
        $this->server->down();
        $schema = static fn() => throw new \DomainException();
        self::thrown(DopbaseNetworkError::class, fn() => $this->sdk(schema: $schema)->load());
    }

    public function testWaitUntilServesTheCopyAndChecksAfterwards(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 61;
        $this->server->publish(['A' => 'new'], 'r2');
        $later = [];
        $env = $this->sdk()->load(waitUntil: static function (\Closure $task) use (&$later): void {
            $later[] = $task;
        });
        self::assertSame(['1', 1], [$env->get('A'), $this->server->count()]);

        self::assertCount(1, $later);
        $later[0]();
        self::assertSame('new', $env->get('A'));
        self::assertSame('new', $this->sdk()->load()->get('A'));
        self::assertSame(2, $this->server->count());
    }

    public function testWaitUntilStillWaitsPastMaxStale(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 600;
        $this->server->publish(['A' => 'new'], 'r2');
        self::assertSame('new', $this->sdk()->load(waitUntil: static fn() => null)->get('A'));
    }

    /** @param class-string<DopbaseError> $expected */
    #[DataProvider('refusals')]
    public function testWaitUntilServesNoCopyOnceACheckWasRefused(int $status, string $expected): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 61;
        $this->server->refuse($status, 'REFUSED');
        $this->sdk()->load(waitUntil: static fn(\Closure $check) => $check());
        self::thrown($expected, fn() => $this->sdk()->load(waitUntil: static fn() => null));
        ClockSDK::$now += 61;
        self::thrown($expected, fn() => $this->sdk()->load(waitUntil: static fn() => null));
    }

    /** @return array<string, array{int, class-string<DopbaseError>}> */
    public static function refusals(): array
    {
        return [
            'a revoked token' => [401, DopbaseAuthError::class],
            'a server without the route' => [404, DopbaseUnsupportedServerError::class],
        ];
    }

    public function testWaitUntilSaysTheCopyIsStaleAfterAFailedCheck(): void
    {
        $this->sdk()->load();
        ClockSDK::$now += 61;
        $this->server->down();
        $this->sdk()->load(waitUntil: static fn(\Closure $check) => $check());
        ClockSDK::$now += 61;
        self::assertTrue($this->sdk()->load(waitUntil: static fn() => null)->snapshot()?->stale);
    }

    public function testRefreshInANewProcessAsksTheServerAndUpdatesTheCopy(): void
    {
        $this->sdk()->load();
        $this->server->publish(['A' => 'new'], 'r2');
        self::assertSame('live', $this->sdk()->refresh()->source);
        self::assertSame('new', $this->sdk()->load()->get('A'));
        self::assertSame(2, $this->server->count());

        $this->server->down();
        self::thrown(DopbaseNetworkError::class, fn() => $this->sdk()->refresh());
    }

    public function testKeepsWorkingButWarnsWhenTheCopyCantBeSaved(): void
    {
        $broken = new class implements CacheStore {
            public function get(string $key): ?string
            {
                throw new \RuntimeException('disk gone');
            }

            public function set(string $key, string $value): void
            {
                throw new \RuntimeException('disk full');
            }
        };
        self::assertSame('1', $this->sdk(fallback: $broken)->load()->get('A'));
        self::assertStringContainsString("Couldn't save the encrypted copy, so every new process has to ask the server: disk full", $this->logged());
    }

    public function testWritesNoCopyWithFallbackOff(): void
    {
        $folder = $this->folder();
        self::setEnv('DOPBASE_CACHE_DIR', $folder);
        $this->sdk(fallback: false)->load();
        self::assertSame(['.', '..'], array_values(array_diff((array) scandir($folder), ['error.log'])));
        $this->sdk(fallback: true)->load();
        self::assertCount(1, (array) glob("{$folder}/*.bin"));
    }

    // One process that keeps running, as in a queue worker or Octane

    public function testAWorkerChecksOnceTtlHasPassedAndReportsChanges(): void
    {
        $env = $this->sdk()->load();
        $all = $onlyB = [];
        $env->onChange(static function (array $values, ChangeSet $changes) use (&$all): void {
            $all[] = [$values, $changes->added, $changes->changed, $changes->removed];
        });
        $env->onChange(static function () use (&$onlyB): void {
            $onlyB[] = true;
        }, ['B']);
        $this->server->publish(['A' => 'new', 'B' => '2', 'C' => '3'], 'r2');
        ClockSDK::$now += 59;
        $env->load();
        self::assertSame([], $all);

        ClockSDK::$now += 1;
        $env->load();
        self::assertSame([[['A' => 'new', 'B' => '2', 'C' => '3'], ['C'], ['A'], []]], $all);
        self::assertSame([], $onlyB);
    }

    public function testUnsubscribingStopsAListener(): void
    {
        $env = $this->sdk()->load();
        $calls = 0;
        $stop = $env->onChange(static function () use (&$calls): void {
            ++$calls;
        });
        $stop();
        $this->server->publish(['A' => 'new'], 'r2');
        $env->refresh();
        self::assertSame(0, $calls);
    }

    public function testAWorkerKeepsServingDuringAnOutageAndWaitsATtlToRetry(): void
    {
        $env = $this->sdk()->load();
        $errors = [];
        $env->onError(static function (DopbaseError $error) use (&$errors): void {
            $errors[] = $error->errorCode;
        });
        $this->server->down();
        ClockSDK::$now += 60;
        $env->load();
        $env->load();
        self::assertSame(['1', true, ['CONNECTION_REFUSED'], 2], [$env->get('A'), $env->snapshot()?->stale, $errors, $this->server->count()]);
        self::assertSame('', $this->logged());

        $this->server->up();
        ClockSDK::$now += 60;
        self::assertFalse($env->load()->snapshot()?->stale);
    }

    public function testAWorkerKeepsItsValuesAndStopsAskingOnceTheTokenIsRefused(): void
    {
        $env = $this->sdk()->load();
        $this->server->refuse(401, 'AUTHENTICATION_INVALID');
        ClockSDK::$now += 60;
        $env->load();
        ClockSDK::$now += 3600;
        $env->load();
        self::assertSame(['1', true, 2], [$env->get('A'), $env->snapshot()?->stale, $this->server->count()]);
        self::thrown(DopbaseAuthError::class, static fn() => $env->refresh());
        self::assertSame(2, $this->server->count());
    }

    public function testAWorkerKeepsOldValuesWhileTheServerFailsTheSchema(): void
    {
        $schema = static fn(array $values) => is_numeric($values['A']) ? $values : throw new \DomainException();
        $env = $this->sdk(schema: $schema)->load();
        $this->server->publish(['A' => 'oops'], 'r2');
        self::thrown(DopbaseValidationError::class, static fn() => $env->refresh());
        // The refused revision's ETag is sent, so it isn't downloaded again.
        self::thrown(DopbaseValidationError::class, static fn() => $env->refresh());
        self::assertSame('"r2"', $this->server->lastEtag());
        self::assertSame(['1', true], [$env->get('A'), $env->snapshot()?->stale]);

        $this->server->publish(['A' => '3'], 'r3');
        self::assertFalse($env->refresh()->stale);
        self::assertSame('3', $env->get('A'));
    }

    public function testAWorkersWaitUntilRunsTheCheckLater(): void
    {
        $env = $this->sdk()->load();
        ClockSDK::$now += 60;
        $this->server->publish(['A' => 'new'], 'r2');
        $task = null;
        $env->load(waitUntil: static function (\Closure $work) use (&$task): void {
            $task = $work;
        });
        self::assertSame('1', $env->get('A'));
        self::assertInstanceOf(\Closure::class, $task);
        $task();
        self::assertSame('new', $env->get('A'));
    }

    public function testAThrowingListenerIsLoggedWithoutItsMessageAndTheRestStillRun(): void
    {
        $env = $this->sdk()->load();
        $env->onChange(static fn(array $values) => throw new \DomainException($values['A']));
        $ran = false;
        $env->onChange(static function () use (&$ran): void {
            $ran = true;
        });
        $this->server->publish(['A' => 'hunter2'], 'r2');
        $env->refresh();
        self::assertTrue($ran);
        self::assertStringContainsString('An onChange listener threw DomainException at ', $this->logged());
        self::assertStringNotContainsString('hunter2', $this->logged());
    }

    // Injection

    public function testInjectFillsTheEnvironmentAndHidesTheTokenFromEverythingButTheSdk(): void
    {
        self::setEnv('DOPBASE_TOKEN', self::TOKEN);
        $this->sdk(token: null)->load(inject: true);
        self::assertSame(['1', false], [getenv('A'), getenv('DOPBASE_TOKEN')]);
        self::assertSame('1', $this->sdk(token: null)->load()->get('A'));
    }

    public function testInjectKeepsTheTokenWhenAsked(): void
    {
        self::setEnv('DOPBASE_TOKEN', self::TOKEN);
        $this->sdk()->load(inject: new InjectOptions(keepToken: true));
        self::assertSame(self::TOKEN, getenv('DOPBASE_TOKEN'));
    }

    public function testInjectLeavesTheTokenInTheProcessEnvironmentWithoutPutenv(): void
    {
        self::setEnv('DOPBASE_TOKEN', self::TOKEN);
        $_ENV['DOPBASE_TOKEN'] = $_SERVER['DOPBASE_TOKEN'] = self::TOKEN;
        $this->sdk()->load(inject: new InjectOptions(putenv: false));
        self::assertSame(self::TOKEN, getenv('DOPBASE_TOKEN'));
        self::assertArrayNotHasKey('DOPBASE_TOKEN', $_ENV);
        self::assertArrayNotHasKey('DOPBASE_TOKEN', $_SERVER);
    }

    #[DataProvider('syncModes')]
    public function testWritesLaterChangesOnlyWithSync(bool $sync, string $expected): void
    {
        $env = $this->sdk()->load(inject: new InjectOptions(sync: $sync));
        $this->server->publish(['A' => 'new'], 'r2');
        $env->refresh();
        self::assertSame($expected, getenv('A'));
    }

    /** @return iterable<array{bool, string}> */
    public static function syncModes(): iterable
    {
        yield [true, 'new'];
        yield [false, '1'];
    }

    public function testInjectWarnsAboutBlockedNames(): void
    {
        $this->server->values = ['LD_PRELOAD' => '/x.so', 'PHPRC' => '/x'];
        $this->sdk()->load(inject: true);
        self::assertStringContainsString('Not injecting LD_PRELOAD, PHPRC: these names load extra code.', $this->logged());
    }

    // Keeping secrets out of sight

    #[DataProvider('dumps')]
    public function testNeverPrintsTheTokenOrValues(\Closure $dump): void
    {
        // The scripted server would show its own values in the dump.
        $body = new \SensitiveParameterValue(ScriptedServer::body(['A' => 'hunter2']));
        $transport = static fn() => new HttpResponse(200, [], (string) $body->getValue());
        $env = $this->sdk(transport: $transport)->load();
        self::assertSame('hunter2', $env->get('A'));
        $output = $dump($env);
        self::assertStringNotContainsString(self::TOKEN, $output);
        self::assertStringNotContainsString('hunter2', $output);
    }

    /** @return iterable<string, array{\Closure(ClockSDK<mixed>): string}> */
    public static function dumps(): iterable
    {
        yield 'print_r' => [static fn(ClockSDK $env) => print_r($env, true)];
        yield 'json_encode' => [static fn(ClockSDK $env) => (string) json_encode($env)];
        // What Symfony's VarDumper reads, so what dd() shows.
        yield 'array cast' => [static fn(ClockSDK $env) => print_r((array) $env, true)];
        yield 'var_dump' => [static function (ClockSDK $env): string {
            ob_start();
            var_dump((array) $env);

            return (string) ob_get_clean();
        }];
    }

    public function testStackTracesDontShowTheTokenOrValues(): void
    {
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '1000');
        $this->server->values = ['A' => 'hunter2'];
        $trace = '';
        $schema = static function () use (&$trace): void {
            $trace = (new \Exception())->getTraceAsString();
        };
        $this->sdk(schema: $schema)->load();
        self::assertStringContainsString('SchemaRunner::run(', $trace);
        self::assertStringNotContainsString('hunter2', $trace);

        $error = self::thrown(DopbaseConfigError::class, fn() => $this->sdk(host: 'ftp://x'));
        self::assertStringNotContainsString(self::TOKEN, print_r($error->getTrace(), true) . $error->getTraceAsString());
    }

    public function testCantBeSerialized(): void
    {
        $error = self::thrown(\LogicException::class, fn() => serialize($this->sdk()));
        self::assertStringContainsString("can't be serialized", $error->getMessage());
    }

    public function testKeepsTheCopyEncrypted(): void
    {
        $this->server->values = ['A' => 'hunter2'];
        $this->sdk()->load();
        self::assertStringNotContainsString('hunter2', print_r($this->store, true));
    }

    // Logging

    public function testLogsDebugMessagesOnlyWithDebugDopbase(): void
    {
        $this->sdk()->load();
        $this->sdk()->load();
        self::assertSame('', $this->logged());
        self::setEnv('DEBUG', 'app, dopbase');
        $this->sdk()->load();
        self::assertStringContainsString('[dopbase] using the stored copy', $this->logged());
    }

    public function testSendsMessagesToAPsrLogger(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $env = $this->sdk(logger: $logger)->load();
        $this->server->down();
        ClockSDK::$now += 60;
        $env->load();
        self::assertContains('warning', $logger->levels);
        self::assertSame('', $this->logged());
    }
}
