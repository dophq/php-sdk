<?php

declare(strict_types=1);

namespace Dopbase\Http;

/**
 * The default transport. Refuses redirects, honours `HTTPS_PROXY` and
 * `NO_PROXY`, caps the body.
 *
 * @internal
 */
final class CurlTransport
{
    public function __invoke(HttpRequest $request): HttpResponse
    {
        $handle = curl_init();
        $lines = [];
        foreach ($request->headers() as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $timeout = max(1, (int) ceil($request->timeout * 1000));
        $headers = [];
        $body = '';
        $full = false;
        $options = [
            \CURLOPT_URL => $request->url,
            \CURLOPT_HTTPHEADER => $lines,
            // Following a redirect would send the token to wherever it points.
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_TIMEOUT_MS => $timeout,
            \CURLOPT_CONNECTTIMEOUT_MS => $timeout,
            // Without this, libcurl's timeouts use SIGALRM, which breaks threaded servers.
            \CURLOPT_NOSIGNAL => true,
            // A proxy's own answer to CONNECT isn't the server's.
            \CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
            \CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return \strlen($line);
            },
            \CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$body, &$full, $request): int {
                $body .= $chunk;
                $full = \strlen($body) > $request->maxBody;

                return $full ? 0 : \strlen($chunk);
            },
        ];
        if (str_starts_with($request->url, 'http://')) {
            // Plain HTTP is only for this machine. HTTP_PROXY would carry the token off it.
            $options[\CURLOPT_NOPROXY] = '*';
        }
        curl_setopt_array($handle, $options);

        // $full stops the transfer on purpose, which curl reports as a write error.
        if (curl_exec($handle) === false && !$full) {
            throw self::failure($handle);
        }

        return new HttpResponse(curl_getinfo($handle, \CURLINFO_RESPONSE_CODE), $headers, $body);
    }

    private static function failure(\CurlHandle $handle): TransportError
    {
        $number = curl_errno($handle);
        $errno = curl_getinfo($handle, \CURLINFO_OS_ERRNO);
        // ECONNRESET and ECONNREFUSED on Linux, macOS and Windows. ext-posix and ext-sockets,
        // which have the names, are both optional.
        $reset = \in_array($errno, [104, 54, 10054], true);
        $refused = \in_array($errno, [111, 61, 10061], true);
        $reason = match ($number) {
            \CURLE_COULDNT_RESOLVE_HOST, \CURLE_COULDNT_RESOLVE_PROXY => 'DNS_ERROR',
            \CURLE_COULDNT_CONNECT => $refused ? 'CONNECTION_REFUSED' : 'NETWORK_ERROR',
            \CURLE_OPERATION_TIMEDOUT => 'TIMEOUT',
            \CURLE_SSL_CONNECT_ERROR => $reset ? 'CONNECTION_RESET' : 'TLS_ERROR',
            \CURLE_SSL_PEER_CERTIFICATE, \CURLE_SSL_CACERT_BADFILE, \CURLE_SSL_CERTPROBLEM,
            \CURLE_SSL_CIPHER => 'TLS_ERROR',
            \CURLE_GOT_NOTHING, \CURLE_SEND_ERROR, \CURLE_RECV_ERROR, \CURLE_PARTIAL_FILE => 'CONNECTION_RESET',
            default => 'NETWORK_ERROR',
        };

        return new TransportError(curl_error($handle) ?: (curl_strerror($number) ?? "curl error {$number}"), $reason);
    }
}
