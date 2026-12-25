<?php

declare(strict_types=1);

namespace Dopbase\Tests\Testing;

use Dopbase\ChangeSet;
use Dopbase\Errors\DopbaseValidationError;
use Dopbase\Testing\TestDopbaseSDK;
use Dopbase\Tests\Support\TestCase;

final class TestDopbaseSDKTest extends TestCase
{
    public function testServesTheGivenValuesAndFiresChangeEventsOnSet(): void
    {
        $env = (new TestDopbaseSDK(['FLAG' => 'off'], defaults: ['PORT' => '80']))->load();
        self::assertSame(['FLAG' => 'off', 'PORT' => '80'], $env->getAll());

        $seen = [];
        $env->onChange(static function (array $values, ChangeSet $changes) use (&$seen): void {
            $seen[] = [$values['FLAG'], $changes->changed];
        });
        $env->set(['FLAG' => 'on']);
        self::assertSame([['on', ['FLAG']]], $seen);
    }

    public function testRunsTheSchemaLikeTheRealSdk(): void
    {
        $env = new TestDopbaseSDK([], static fn() => throw new \DomainException());
        self::thrown(DopbaseValidationError::class, static fn() => $env->load());
    }

    public function testReadsNothingFromTheEnvironment(): void
    {
        self::setEnv('DOPBASE_ENV', 'other/env');
        self::setEnv('DOPBASE_SERVER', 'http://not-allowed.dev');
        self::assertSame('test', (new TestDopbaseSDK())->load()->snapshot()?->environment);
    }
}
