<?php

declare(strict_types=1);

namespace Dopbase\Tests\Internal;

use Dopbase\Http\RuntimeSnapshot;
use Dopbase\Internal\Attempt;
use Dopbase\Internal\Config;
use Dopbase\Internal\StoredState;
use Dopbase\Internal\Vault;
use Dopbase\Stores\MemoryStore;
use Dopbase\Tests\Support\ScriptedServer;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class VaultTest extends TestCase
{
    private const HOST = 'https://acme.dopbase.dev';

    /** @param array<string, string> $values */
    private static function state(array $values): StoredState
    {
        $data = json_decode(ScriptedServer::body($values))->data;

        return new StoredState(RuntimeSnapshot::parse($data), '"e1"', 1_800_000_000.123);
    }

    /** Written by the Node SDK 0.1.2: a mixed-case server with :443 and a base path, and a non-ASCII value. */
    public function testReadsACopyTheNodeSdkWrote(): void
    {
        /** @var array<string, string> $fixture */
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/node-stored-copy.json'), true);
        $store = new MemoryStore();
        $vault = new Vault($store, Config::normalizeHost($fixture['server']), $fixture['token']);
        self::assertSame($fixture['id'], $vault->id);

        $store->set($vault->id, (string) base64_decode($fixture['blob'], true));
        $state = $vault->read();
        self::assertSame(['DATABASE_URL' => 'postgres://fixture', 'GREETING' => 'héllo wörld'], $state?->snapshot->values());
        self::assertSame('"etag-fixture"', $state->etag);
    }

    public function testReadsBackWhatItWrote(): void
    {
        $vault = new Vault(new MemoryStore(), self::HOST, self::TOKEN);
        $state = self::state(['A' => 'é/"', '123' => 'numeric name', 'EMPTY' => '']);
        $vault->write($state);
        self::assertEquals($state, $vault->read());
    }

    public function testWritesTheRecordTheOtherSdksExpect(): void
    {
        $store = new MemoryStore();
        $vault = new Vault($store, self::HOST, self::TOKEN);
        $vault->write(self::state(['123' => 'x']));
        $blob = (string) $store->get($vault->id);
        $key = hash_hkdf('sha256', self::TOKEN, 32, self::HOST, 'dopbase-sdk-cache-v1');
        $plain = openssl_decrypt(
            substr($blob, 12, -16),
            'aes-256-gcm',
            $key,
            \OPENSSL_RAW_DATA,
            substr($blob, 0, 12),
            substr($blob, -16),
            'dopbase-sdk-record-v1',
        );
        self::assertSame(
            '{"v":1,"snapshot":{"projectId":"prj_1","project":"shop","environment":"dev",'
            . '"environmentId":"env_1","revision":"r1","entries":[{"key":"123","value":"x"}]},'
            . '"etag":"\"e1\"","fetchedAt":1800000000123}',
            $plain,
        );
    }

    #[DataProvider('damage')]
    public function testRefusesACopyThatWasChanged(\Closure $damage): void
    {
        $store = new MemoryStore();
        $vault = new Vault($store, self::HOST, self::TOKEN);
        $vault->write(self::state(['A' => '1']));
        $store->set($vault->id, $damage((string) $store->get($vault->id)));
        $error = self::thrown(\RuntimeException::class, static fn() => $vault->read());
        self::assertSame("the stored copy didn't decrypt", $error->getMessage());
    }

    /** @return iterable<string, array{\Closure(string): string}> */
    public static function damage(): iterable
    {
        yield 'ciphertext' => [static fn(string $blob) => substr_replace($blob, $blob[20] ^ "\x01", 20, 1)];
        yield 'tag' => [static fn(string $blob) => substr($blob, 0, -1) . ($blob[-1] ^ "\x01")];
        yield 'cut short' => [static fn(string $blob) => substr($blob, 0, 20)];
        yield 'empty' => [static fn() => ''];
    }

    public function testCantBeReadWithAnotherToken(): void
    {
        $store = new MemoryStore();
        $vault = new Vault($store, self::HOST, self::TOKEN);
        $vault->write(self::state(['A' => '1']));
        $other = new Vault($store, self::HOST, strrev(self::TOKEN));
        self::assertNull($other->read());

        $store->set($other->id, (string) $store->get($vault->id));
        self::thrown(\RuntimeException::class, static fn() => $other->read());
    }

    public function testKeepsTheLastCheckBesideTheCopy(): void
    {
        $vault = new Vault(new MemoryStore(), self::HOST, self::TOKEN);
        self::assertNull($vault->readAttempt());
        $vault->write(self::state(['A' => '1']));
        $vault->writeAttempt(new Attempt(1_800_000_001.5, Attempt::FAILED));
        self::assertEquals(new Attempt(1_800_000_001.5, Attempt::FAILED), $vault->readAttempt());
        self::assertSame(['A' => '1'], $vault->read()?->snapshot->values());
    }
}
