<?php

declare(strict_types=1);

namespace Dopbase\Tests\Http;

use Dopbase\Errors\DopbaseAuthError;
use Dopbase\Errors\DopbaseError;
use Dopbase\Errors\DopbaseNetworkError;
use Dopbase\Errors\DopbaseScopeError;
use Dopbase\Errors\DopbaseServerError;
use Dopbase\Errors\DopbaseUnsupportedServerError;
use Dopbase\Http\FetchResult;
use Dopbase\Http\HttpResponse;
use Dopbase\Http\RuntimeApi;
use Dopbase\Http\TransportError;
use Dopbase\Internal\Config;
use Dopbase\Tests\Support\ScriptedServer;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RuntimeApiTest extends TestCase
{
    private ScriptedServer $server;

    /** @var list<float> */
    private array $pauses = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new ScriptedServer();
    }

    private function fetch(?string $etag = null, int $retries = 0, string $host = 'https://acme.dopbase.dev'): FetchResult
    {
        $config = Config::resolve($host, self::TOKEN, null, 'auto', '60s', null, '5s', $retries, '7d');
        $sleep = function (float $seconds): void {
            $this->pauses[] = $seconds;
        };

        return (new RuntimeApi($config, ($this->server)(...), $sleep, 'dopbase-php/test'))->fetch($etag);
    }

    /** @param list<HttpResponse|\Exception> $answers */
    private function answerInTurn(array $answers): void
    {
        $this->server->answer = static function () use (&$answers): HttpResponse {
            $next = array_shift($answers);

            return $next instanceof \Exception ? throw $next : $next ?? throw new \LogicException('one request too many');
        };
    }

    public function testSendsTheTokenAndParsesA200WithItsEtag(): void
    {
        $result = $this->fetch();
        self::assertSame(['"r1"', ['A' => '1']], [$result->etag, $result->snapshot?->values()]);
        $request = $this->server->requests[0];
        self::assertSame('https://acme.dopbase.dev/api/v1/runtime/secrets', $request->url);
        self::assertSame([
            'Authorization' => 'Bearer ' . self::TOKEN,
            'Accept' => 'application/json',
            'User-Agent' => 'dopbase-php/test',
        ], $request->headers());
    }

    public function testSendsIfNoneMatchAndReadsA304(): void
    {
        self::assertEquals(new FetchResult('"r1"', null), $this->fetch('"r1"'));
    }

    /** @param class-string<DopbaseError> $class */
    #[DataProvider('statuses')]
    public function testMapsEachStatusToItsError(int $status, string $code, string $class): void
    {
        $this->server->answer = static fn() => ScriptedServer::error($status, $code, ['X-Request-Id' => 'req-9']);
        $error = self::thrown(DopbaseError::class, fn() => $this->fetch());
        self::assertSame($class, $error::class);
        self::assertSame([$code, $status, 'req-9'], [$error->errorCode, $error->status, $error->requestId]);
    }

    /** @return iterable<array{int, string, class-string<DopbaseError>}> */
    public static function statuses(): iterable
    {
        yield [401, 'AUTHENTICATION_INVALID', DopbaseAuthError::class];
        yield [403, 'TOKEN_SCOPE_INVALID', DopbaseScopeError::class];
        yield [403, 'RUNNER_TOKEN_REQUIRED', DopbaseAuthError::class];
        yield [404, 'ROUTE_NOT_FOUND', DopbaseUnsupportedServerError::class];
        yield [408, 'TIMEOUT', DopbaseServerError::class];
        yield [429, 'RATE_LIMITED', DopbaseServerError::class];
        yield [503, 'UNAVAILABLE', DopbaseServerError::class];
        yield [418, 'TEAPOT', DopbaseError::class];
    }

    public function testUsesTheStatusAsTheCodeWhenTheBodyIsntDopbase(): void
    {
        $this->server->answer = static fn() => new HttpResponse(502, [], '<html>');
        self::assertSame('HTTP_502', self::thrown(DopbaseServerError::class, fn() => $this->fetch())->errorCode);
    }

    #[DataProvider('unusable')]
    public function testRefusesAnAnswerThatIsntTheRuntimeGate(HttpResponse $response, string $code, string $message): void
    {
        $this->server->answer = static fn() => $response;
        $error = self::thrown(DopbaseError::class, fn() => $this->fetch());
        self::assertSame($code, $error->errorCode);
        self::assertStringContainsString($message, $error->getMessage());
    }

    /** @return iterable<string, array{HttpResponse, string, string}> */
    public static function unusable(): iterable
    {
        yield 'web page' => [new HttpResponse(200, [], '<html>'), 'RESPONSE_INVALID', 'the body is not JSON'];
        yield 'invalid UTF-8' => [new HttpResponse(200, [], "\"\xff\""), 'RESPONSE_INVALID', 'the body is not JSON'];
        yield 'no success' => [new HttpResponse(200, [], '{"data":{}}'), 'RESPONSE_INVALID', 'success is not true'];
        yield 'too large' => [new HttpResponse(200, [], str_repeat(' ', 4 * 1024 * 1024 + 1)), 'RESPONSE_INVALID', 'larger than 4 MiB'];
        yield 'redirect' => [new HttpResponse(302, ['Location' => 'https://evil.dev']), 'REDIRECT_REFUSED', 'answered with a redirect'];
        yield '304 to a plain request' => [new HttpResponse(304), 'RESPONSE_INVALID', 'without an ETag'];
    }

    public function testRetriesOutagesWithGrowingJitterThenSucceeds(): void
    {
        $this->answerInTurn([
            ScriptedServer::error(503, 'UNAVAILABLE'),
            new TransportError('reset', 'CONNECTION_RESET'),
            new HttpResponse(200, [], ScriptedServer::body(['A' => 'ok'])),
        ]);
        self::assertSame(['A' => 'ok'], $this->fetch(retries: 2)->snapshot?->values());
        self::assertCount(2, $this->pauses);
        self::assertLessThanOrEqual(0.25, $this->pauses[0]);
        self::assertLessThanOrEqual(0.5, $this->pauses[1]);
    }

    public function testStopsRetryingAfterRetries(): void
    {
        $this->server->down();
        self::thrown(DopbaseNetworkError::class, fn() => $this->fetch(retries: 2));
        self::assertSame(3, $this->server->count());
    }

    public function testNeverRetriesAnAuthError(): void
    {
        $this->server->refuse(401, 'AUTHENTICATION_INVALID');
        self::thrown(DopbaseAuthError::class, fn() => $this->fetch(retries: 5));
        self::assertSame(1, $this->server->count());
    }

    public function testWaitsAsLongAsAShortRetryAfterSays(): void
    {
        $this->answerInTurn([
            ScriptedServer::error(429, 'RATE_LIMITED', ['Retry-After' => '3']),
            new HttpResponse(200, [], ScriptedServer::body([])),
        ]);
        $this->fetch(retries: 1);
        self::assertSame([3.0], $this->pauses);
    }

    #[DataProvider('longWaits')]
    public function testGivesUpAtOnceWhenRetryAfterIsLong(string $header): void
    {
        $this->server->answer = static fn() => ScriptedServer::error(429, 'RATE_LIMITED', ['Retry-After' => $header]);
        self::thrown(DopbaseServerError::class, fn() => $this->fetch(retries: 2));
        self::assertSame(1, $this->server->count());
    }

    /** @return iterable<array{string}> */
    public static function longWaits(): iterable
    {
        yield 'seconds' => ['60'];
        yield 'date' => [gmdate('D, d M Y H:i:s \G\M\T', time() + 3600)];
    }

    public function testSuggestsPlainHttpForALocalTlsFailure(): void
    {
        $this->answerInTurn([new TransportError('self-signed', 'TLS_ERROR')]);
        $error = self::thrown(DopbaseNetworkError::class, fn() => $this->fetch(host: 'https://localhost:8840'));
        self::assertSame('TLS_ERROR', $error->errorCode);
        self::assertStringContainsString('use http://localhost:8840,', $error->getMessage());
    }

    public function testHidesATokenThatACustomTransportPutInItsMessage(): void
    {
        $this->answerInTurn([new \RuntimeException('GET failed, Authorization: Bearer ' . self::TOKEN)]);
        $error = self::thrown(DopbaseNetworkError::class, fn() => $this->fetch());
        self::assertStringEndsWith('GET failed, Authorization: Bearer dbs_***', $error->getMessage());
        self::assertStringNotContainsString(self::TOKEN, (string) $error);
    }

    public function testReportsAnUnknownFailureWithItsCause(): void
    {
        $cause = new \RuntimeException('no route');
        $this->answerInTurn([$cause]);
        $error = self::thrown(DopbaseNetworkError::class, fn() => $this->fetch());
        self::assertSame('NETWORK_ERROR', $error->errorCode);
        self::assertSame("Couldn't reach Dopbase at https://acme.dopbase.dev: no route", $error->getMessage());
        self::assertSame($cause, $error->getPrevious());
    }
}
