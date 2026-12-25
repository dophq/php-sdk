<?php

declare(strict_types=1);

namespace Dopbase\Tests\Http;

use Dopbase\Errors\DopbaseValidationError;
use Dopbase\Http\RuntimeSnapshot;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RuntimeSnapshotTest extends TestCase
{
    private const FIELDS = '"projectId":"p","project":"shop","environment":"dev","environmentId":"e","revision":"r"';

    private static function parse(string $json): RuntimeSnapshot
    {
        return RuntimeSnapshot::parse(json_decode($json, false, 512, \JSON_THROW_ON_ERROR), 'req-1');
    }

    /** @param list<array{string, string}> $pairs */
    private static function entries(array $pairs): string
    {
        $entries = array_map(static fn(array $pair) => ['key' => $pair[0], 'value' => $pair[1]], $pairs);

        return '{' . self::FIELDS . ',"entries":' . json_encode($entries) . '}';
    }

    #[DataProvider('invalid')]
    public function testRefusesWhatDopbaseRunRefuses(string $json, string $message): void
    {
        $error = self::thrown(DopbaseValidationError::class, static fn() => self::parse($json));
        self::assertSame("The runtime response was invalid: {$message}", $error->getMessage());
        self::assertSame(['RESPONSE_INVALID', 'req-1'], [$error->errorCode, $error->requestId]);
    }

    /** @return iterable<array{string, string}> */
    public static function invalid(): iterable
    {
        yield ['null', 'data is missing.'];
        yield ['[]', 'data is missing.'];
        yield ['{"projectId":""}', 'projectId is empty.'];
        yield ['{"projectId":"p","project":7}', 'project is empty.'];
        yield ['{' . self::FIELDS . '}', 'entries is not a list.'];
        yield ['{' . self::FIELDS . ',"entries":{}}', 'entries is not a list.'];
        yield ['{' . self::FIELDS . ',"entries":["x"]}', 'an entry is malformed.'];
        yield ['{' . self::FIELDS . ',"entries":[{"key":"A","value":null}]}', 'an entry is malformed.'];
        yield ['{' . self::FIELDS . ',"entries":[{"key":"A","value":1}]}', 'an entry is malformed.'];
        yield [self::entries([['', 'v']]), 'an entry has an empty key.'];
        yield [self::entries([['A=B', 'v']]), 'key "A=B" contains \'=\' or NUL.'];
        yield [self::entries([['A', "v\0"]]), 'the value of A contains NUL.'];
        yield [self::entries([['1', 'v'], ['1', 'v']]), 'key 1 appears twice.'];
        yield [self::entries(array_map(static fn(int $i) => ["K{$i}", ''], range(0, 1000))), 'more than 1000 entries.'];
    }

    public function testAcceptsExactlyTheEntryLimit(): void
    {
        $pairs = array_map(static fn(int $i) => ["K{$i}", ''], range(1, 1000));
        self::assertCount(1000, self::parse(self::entries($pairs))->values());
    }

    public function testNamesTheKeyButNeverTheValue(): void
    {
        $error = self::thrown(
            DopbaseValidationError::class,
            static fn() => self::parse(self::entries([['A', "hunter2\0"]])),
        );
        self::assertSame('A', $error->issues[0]->key);
        self::assertStringNotContainsString('hunter2', $error->getMessage() . print_r($error->issues, true));
    }
}
