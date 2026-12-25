<?php

declare(strict_types=1);

namespace Dopbase\Tests\Http;

use Dopbase\Http\CurlTransport;
use Dopbase\Http\HttpRequest;
use Dopbase\Http\HttpResponse;
use Dopbase\Http\TransportError;
use Dopbase\Tests\Support\TcpServer;
use Dopbase\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CurlTransportTest extends TestCase
{
    private static TcpServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = new TcpServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /** @param non-empty-string $url */
    private static function get(string $url, float $timeout = 5, int $maxBody = 1000): HttpResponse
    {
        return (new CurlTransport())(new HttpRequest($url, ['Authorization' => 'Bearer t'], $timeout, $maxBody));
    }

    public function testSendsTheHeadersAndReadsTheAnswer(): void
    {
        $response = self::get(self::$server->url('/echo'));
        self::assertSame(200, $response->status);
        self::assertStringContainsString("\r\nAuthorization: Bearer t\r\n", $response->body());
        self::assertSame(['"abc"', 'req-1'], [$response->header('ETag'), $response->header('x-request-id')]);
    }

    public function testReturnsARedirectWithoutFollowingIt(): void
    {
        self::assertSame(302, self::get(self::$server->url('/redirect'))->status);
    }

    public function testStopsReadingAnEndlessBodyPastTheLimit(): void
    {
        $length = \strlen(self::get(self::$server->url('/endless'), maxBody: 1000)->body());
        self::assertGreaterThan(1000, $length);
        self::assertLessThan(100_000, $length);
    }

    public function testKeepsPlainHttpOffAProxy(): void
    {
        putenv('http_proxy=http://127.0.0.1:1');
        self::assertSame(200, self::get(self::$server->url('/echo'))->status);
    }

    #[DataProvider('failures')]
    public function testSaysWhyTheRequestFailed(\Closure $url, string $reason, float $timeout = 5): void
    {
        $error = self::thrown(TransportError::class, static fn() => self::get($url(), $timeout));
        self::assertSame($reason, $error->reason);
    }

    /** @return iterable<string, array{0: \Closure(): string, 1: string, 2?: float}> */
    public static function failures(): iterable
    {
        yield 'nothing listening' => [static fn() => 'http://127.0.0.1:1', 'CONNECTION_REFUSED'];
        yield 'unknown host' => [static fn() => 'http://dopbase.invalid', 'DNS_ERROR'];
        yield 'no answer in time' => [static fn() => self::$server->url('/slow'), 'TIMEOUT', 0.2];
        yield 'closed before answering' => [static fn() => self::$server->url('/drop'), 'CONNECTION_RESET'];
        yield 'closed mid body' => [static fn() => self::$server->url('/partial'), 'CONNECTION_RESET'];
    }

    public function testReportsAnUntrustedCertificateAsATlsError(): void
    {
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $request = openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $request);
        $certificate = openssl_csr_sign($request, null, $key, 1);
        self::assertNotFalse($certificate);
        openssl_x509_export($certificate, $pem);
        openssl_pkey_export($key, $privatePem);
        $file = $this->folder() . '/cert.pem';
        file_put_contents($file, $pem . $privatePem);

        $server = new TcpServer($file);
        try {
            $error = self::thrown(TransportError::class, static fn() => self::get($server->url('/echo', 'https')));
        } finally {
            $server->stop();
        }
        self::assertSame('TLS_ERROR', $error->reason);
    }
}
