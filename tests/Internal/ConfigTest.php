<?php

declare(strict_types=1);

namespace Dopbase\Tests\Internal;

use Dopbase\Errors\DopbaseConfigError;
use Dopbase\Internal\Config;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConfigTest extends TestCase
{
    private static function resolve(mixed ...$options): Config
    {
        return Config::resolve(...$options + [
            'host' => null,
            'token' => null,
            'env' => null,
            'refresh' => 'auto',
            'ttl' => '60s',
            'maxStale' => null,
            'timeout' => '5s',
            'retries' => 2,
            'fallbackMaxAge' => '7d',
        ]);
    }

    #[DataProvider('hosts')]
    public function testNormalizesHostsLikeTheNodeSdk(string $raw, string $expected): void
    {
        self::assertSame($expected, Config::normalizeHost($raw));
    }

    /** @return iterable<array{string, string}> */
    public static function hosts(): iterable
    {
        yield ['acme.dopbase.dev', 'https://acme.dopbase.dev'];
        yield ['https://acme.dopbase.dev/', 'https://acme.dopbase.dev'];
        yield ['https://example.com/dopbase///', 'https://example.com/dopbase'];
        yield ['https://acme.dopbase.dev:8443', 'https://acme.dopbase.dev:8443'];
        yield ['http://localhost:8080', 'http://localhost:8080'];
        yield ['http://127.0.0.1:8080', 'http://127.0.0.1:8080'];
        yield ['  acme.dopbase.dev  ', 'https://acme.dopbase.dev'];
        // What WHATWG URL does in the Node SDK, so both derive the same cache key.
        yield ['HTTPS://ACME.Dopbase.DEV', 'https://acme.dopbase.dev'];
        yield ['https://acme.dopbase.dev:443/', 'https://acme.dopbase.dev'];
        yield ['http://localhost:80', 'http://localhost'];
        yield ['http://[0:0:0:0:0:0:0:1]:8080', 'http://[::1]:8080'];
        yield ['https://example.com/a b', 'https://example.com/a%20b'];
    }

    #[DataProvider('badHosts')]
    public function testRefusesBadHostsWithACode(?string $raw, string $code): void
    {
        $error = self::thrown(DopbaseConfigError::class, static fn() => Config::normalizeHost($raw));
        self::assertSame($code, $error->errorCode);
    }

    /** @return iterable<array{string|null, string}> */
    public static function badHosts(): iterable
    {
        yield ['http://acme.dopbase.dev', 'HOST_INSECURE'];
        yield ['http://localhost.evil.dev', 'HOST_INSECURE'];
        yield ['dop://dbs_x@acme.dopbase.dev', 'HOST_INVALID'];
        yield ['ftp://acme.dopbase.dev', 'HOST_INVALID'];
        yield ['https://user:pass@acme.dopbase.dev', 'HOST_INVALID'];
        yield ['https://acme.dopbase.dev?x=1', 'HOST_INVALID'];
        yield ['https://acme.dopbase.dev#top', 'HOST_INVALID'];
        yield ['https://', 'HOST_INVALID'];
        yield ['https://acme.dopbase.dev:99999', 'HOST_INVALID'];
        yield ['https://exa mple.com', 'HOST_INVALID'];
        yield ["https://acme\n.dopbase.dev", 'HOST_INVALID'];
        yield ['https://[zz]', 'HOST_INVALID'];
        yield ['', 'HOST_MISSING'];
        yield [null, 'HOST_MISSING'];
    }

    public function testSaysWhatToSetInsteadOfAConnectionString(): void
    {
        $error = self::thrown(
            DopbaseConfigError::class,
            static fn() => Config::normalizeHost('dop://dbs_x@acme.dopbase.dev'),
        );
        self::assertStringContainsString('Set DOPBASE_SERVER and DOPBASE_TOKEN instead', $error->getMessage());
    }

    public function testReadsServerTokenAndEnvFromTheEnvironment(): void
    {
        self::setEnv('DOPBASE_SERVER', 'acme.dopbase.dev');
        self::setEnv('DOPBASE_TOKEN', self::TOKEN);
        self::setEnv('DOPBASE_ENV', 'payment-service/production');
        $config = self::resolve();
        self::assertSame(self::TOKEN, $config->token());
        self::assertSame(
            'https://acme.dopbase.dev/api/v1/runtime/secrets?reference=payment-service%2Fproduction',
            $config->endpoint,
        );
    }

    public function testLetsOptionsWinOverTheEnvironment(): void
    {
        self::setEnv('DOPBASE_SERVER', 'env.dopbase.dev');
        self::setEnv('DOPBASE_ENV', 'from-env');
        $config = self::resolve(host: 'option.dopbase.dev', token: self::TOKEN, env: 'env_1');
        self::assertSame('https://option.dopbase.dev', $config->baseUrl);
        self::assertSame('env_1', $config->reference);
    }

    public function testEncodesTheReferenceLikeEncodeUriComponent(): void
    {
        $config = self::resolve(host: 'acme.dopbase.dev', token: self::TOKEN, env: "a b!*'()~&");
        self::assertStringEndsWith("?reference=a%20b!*'()~%26", $config->endpoint);
    }

    public function testNamesOldServerVariablesThatAreSetInstead(): void
    {
        self::setEnv('DOPBASE_HOST', '0.0.0.0');
        self::setEnv('DOPBASE_URL', 'https://acme.dopbase.dev');
        $error = self::thrown(DopbaseConfigError::class, static fn() => self::resolve(token: self::TOKEN));
        self::assertSame('HOST_MISSING', $error->errorCode);
        self::assertStringContainsString('DOPBASE_HOST and DOPBASE_URL are set, but', $error->getMessage());
    }

    public function testGrowsAnUnsetMaxStaleWithALongerTtl(): void
    {
        self::assertSame(600.0, self::resolve(host: 'a.dev', token: self::TOKEN)->maxStale);
        self::assertSame(3600.0, self::resolve(host: 'a.dev', token: self::TOKEN, ttl: '1h')->maxStale);
    }

    public function testNamesAMissingToken(): void
    {
        $error = self::thrown(DopbaseConfigError::class, static fn() => self::resolve(host: 'a.dev'));
        self::assertSame('TOKEN_MISSING', $error->errorCode);
    }

    public function testNamesAMalformedTokenWithoutPrintingIt(): void
    {
        $error = self::thrown(
            DopbaseConfigError::class,
            static fn() => self::resolve(host: 'a.dev', token: 'dbs_tooshort'),
        );
        self::assertSame('TOKEN_INVALID', $error->errorCode);
        self::assertStringNotContainsString('tooshort', $error->getMessage());
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('badOptions')]
    public function testRefusesBadOptions(array $options, string $message): void
    {
        $error = self::thrown(
            DopbaseConfigError::class,
            static fn() => self::resolve(...$options, host: 'a.dev', token: self::TOKEN),
        );
        self::assertStringContainsString($message, $error->getMessage());
    }

    /** @return iterable<array{array<string, mixed>, string}> */
    public static function badOptions(): iterable
    {
        yield [['maxStale' => '1s'], 'maxStale must be at least as long as ttl'];
        yield [['timeout' => 0], 'timeout must be more than 0'];
        yield [['retries' => -1], 'retries must be'];
        yield [['retries' => 6], 'retries must be'];
        yield [['refresh' => 'sometimes'], "refresh must be 'auto', 'once' or 'ttl'"];
        yield [['refresh' => 'poll'], "needs a background thread, which PHP doesn't have"];
        yield [['refresh' => 'stream'], 'needs change events'];
    }
}
