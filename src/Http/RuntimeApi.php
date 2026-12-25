<?php

declare(strict_types=1);

namespace Dopbase\Http;

use Dopbase\Errors\DopbaseAuthError;
use Dopbase\Errors\DopbaseError;
use Dopbase\Errors\DopbaseNetworkError;
use Dopbase\Errors\DopbaseScopeError;
use Dopbase\Errors\DopbaseServerError;
use Dopbase\Errors\DopbaseUnsupportedServerError;
use Dopbase\Internal\Config;

/**
 * `GET /api/v1/runtime/secrets`, conditional on the last ETag.
 *
 * @internal
 */
final class RuntimeApi
{
    /** The CLI caps runtime responses at the same size. */
    public const MAX_BODY_BYTES = 4 * 1024 * 1024;
    private const MAX_ERROR_BODY_BYTES = 64 * 1024;
    private const MAX_RETRY_AFTER = 5.0;

    /**
     * @param \Closure(HttpRequest): HttpResponse $transport
     * @param \Closure(float): void $sleep
     */
    public function __construct(
        private readonly Config $config,
        private readonly \Closure $transport,
        private readonly \Closure $sleep,
        private readonly string $userAgent,
    ) {}

    /** Retries network errors, 5xx, 408 and 429. */
    public function fetch(?string $etag): FetchResult
    {
        for ($attempt = 0; ; ++$attempt) {
            try {
                return $this->attempt($etag);
            } catch (DopbaseError $error) {
                $delay = $this->retryDelay($error, $attempt);
                if ($delay === null) {
                    throw $error;
                }
                ($this->sleep)($delay);
            }
        }
    }

    private function attempt(?string $etag): FetchResult
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->config->token(),
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];
        if ($etag !== null) {
            $headers['If-None-Match'] = $etag;
        }
        $request = new HttpRequest($this->config->endpoint, $headers, $this->config->timeout, self::MAX_BODY_BYTES);
        try {
            $response = ($this->transport)($request);
        } catch (DopbaseError $error) {
            throw $error;
        } catch (\Exception $error) {
            throw $this->networkError($error);
        }

        return $this->interpret($response, $etag);
    }

    /** Seconds to wait before the next attempt, or null to give up. */
    private function retryDelay(DopbaseError $error, int $attempt): ?float
    {
        if ($attempt >= $this->config->retries || !$error->isAvailabilityError()) {
            return null;
        }
        $retryAfter = $error instanceof DopbaseServerError ? $error->retryAfter : null;
        if ($retryAfter !== null) {
            return $retryAfter > self::MAX_RETRY_AFTER ? null : $retryAfter;
        }

        // Full jitter on 250 ms, 500 ms, 1 s, ... capped at 2 s.
        return mt_rand() / mt_getrandmax() * min(2.0, 0.25 * 2 ** $attempt);
    }

    private function interpret(HttpResponse $response, ?string $etag): FetchResult
    {
        $status = $response->status;
        $requestId = $response->header('x-request-id');
        if ($status === 304) {
            if ($etag === null) {
                throw new DopbaseError('Dopbase answered 304 to a request without an ETag.', 'RESPONSE_INVALID', 304, $requestId);
            }

            return new FetchResult($response->header('etag') ?? $etag, null);
        }
        if ($status >= 300 && $status < 400) {
            throw new DopbaseError(
                "Dopbase at {$this->config->baseUrl} answered with a redirect, which the SDK refuses. Check DOPBASE_SERVER.",
                'REDIRECT_REFUSED',
                $status,
                $requestId,
            );
        }
        if ($status < 200 || $status >= 300) {
            throw $this->errorFor($response, $requestId);
        }
        if (\strlen($response->body()) > self::MAX_BODY_BYTES) {
            throw RuntimeSnapshot::invalid('the body is larger than 4 MiB.', $requestId);
        }
        try {
            $envelope = json_decode($response->body(), false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // Usually a web page: a base path in DOPBASE_SERVER that the server's console answers.
            throw RuntimeSnapshot::invalid(
                "the body is not JSON. Check that DOPBASE_SERVER ({$this->config->baseUrl}) points at the Dopbase server.",
                $requestId,
            );
        }
        if (!$envelope instanceof \stdClass || ($envelope->success ?? null) !== true) {
            throw RuntimeSnapshot::invalid('success is not true.', $requestId);
        }

        return new FetchResult(
            $response->header('etag'),
            RuntimeSnapshot::parse($envelope->data ?? null, $requestId),
        );
    }

    private function errorFor(HttpResponse $response, ?string $requestId): DopbaseError
    {
        $status = $response->status;
        $body = json_decode(substr($response->body(), 0, self::MAX_ERROR_BODY_BYTES), true);
        $error = \is_array($body) ? $body['error'] ?? null : null;
        $pairs = \is_array($error) ? array_filter($error, is_string(...)) : [];
        $code = (string) (array_key_first($pairs) ?? "HTTP_{$status}");
        $said = [];
        foreach ($pairs as $name => $message) {
            $said[] = "{$name}: {$message}";
        }
        $said = $said === [] ? '' : ' (' . implode('; ', $said) . ')';
        $server = "Dopbase at {$this->config->baseUrl}";

        return match (true) {
            $status === 401 => new DopbaseAuthError(
                "Dopbase refused the runner token: it's missing, revoked or expired{$said}.",
                $code,
                $status,
                $requestId,
            ),
            $status === 403 && $code === 'TOKEN_SCOPE_INVALID' => new DopbaseScopeError(
                "The runner token doesn't belong to the environment in DOPBASE_ENV{$said}.",
                $code,
                $status,
                $requestId,
            ),
            $status === 403 && $code === 'RUNNER_TOKEN_REQUIRED' => new DopbaseAuthError(
                "Dopbase refused the token: it needs a runner token{$said}.",
                $code,
                $status,
                $requestId,
            ),
            $status === 403 => new DopbaseAuthError(
                "Dopbase refused the runner token access to its environment{$said}.",
                $code,
                $status,
                $requestId,
            ),
            $status === 404 => new DopbaseUnsupportedServerError(
                "{$server} has no /api/v1/runtime/secrets. Upgrade the server to a release with the "
                    . 'runtime gate, or check DOPBASE_SERVER.',
                $code,
                $status,
                $requestId,
            ),
            $status === 408, $status === 429, $status >= 500 => new DopbaseServerError(
                "{$server} returned {$status}{$said}.",
                $code,
                $status,
                $requestId,
                self::parseRetryAfter($response->header('retry-after')),
            ),
            default => new DopbaseError("{$server} returned {$status}{$said}.", $code, $status, $requestId),
        };
    }

    private static function parseRetryAfter(?string $header): ?float
    {
        if ($header === null) {
            return null;
        }
        if (is_numeric($header)) {
            return max(0.0, (float) $header);
        }
        $when = strtotime($header);

        return $when === false ? null : max(0.0, $when - microtime(true));
    }

    /** First line: what happened. Second line, when there's one: what to do about it. */
    private function networkError(\Exception $error): DopbaseNetworkError
    {
        $url = $this->config->baseUrl;
        $code = $error instanceof TransportError ? $error->reason : 'NETWORK_ERROR';
        // A transport the app wrote may put the request's headers in its message.
        $leaks = str_contains($error->getMessage(), $this->config->token());
        $detail = str_replace($this->config->token(), 'dbs_***', $error->getMessage()) ?: $error::class;
        $host = (string) parse_url($url, \PHP_URL_HOST);
        $local = \in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        $message = match ($code) {
            'TIMEOUT' => \sprintf(
                "Dopbase at %s didn't answer within %d ms.\nCheck that DOPBASE_SERVER is right, or raise `timeout`.",
                $url,
                (int) round($this->config->timeout * 1000),
            ),
            'TLS_ERROR' => "Couldn't verify the TLS certificate of {$url} ({$detail}).\n" . ($local
                ? 'For local development, use ' . preg_replace('/^https/', 'http', $url)
                    . ', or trust the certificate with curl.cainfo in php.ini.'
                : "Check the server's certificate, or trust its CA with curl.cainfo in php.ini."),
            'CONNECTION_REFUSED' => "Nothing is answering at {$url}.\n"
                . 'Check that the Dopbase server is running and that DOPBASE_SERVER is right.',
            'DNS_ERROR' => "Couldn't find the host {$host}.\nCheck DOPBASE_SERVER.",
            'CONNECTION_RESET' => "Dopbase at {$url} closed the connection before answering ({$detail}).",
            default => "Couldn't reach Dopbase at {$url}: {$detail}",
        };

        return new DopbaseNetworkError($message, $code, previous: $leaks ? null : $error);
    }
}
