<?php

declare(strict_types=1);

namespace Dopbase\Internal;

use Dopbase\Errors\DopbaseConfigError;

/** @internal */
final class Config
{
    private const RUNTIME_PATH = '/api/v1/runtime/secrets';
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];
    private const DEFAULT_MAX_STALE = 600.0;

    /**
     * @param string $baseUrl the server's origin plus any base path, without a trailing slash
     * @param non-empty-string $endpoint
     * @param 'once'|'ttl' $refresh
     */
    private function __construct(
        public readonly string $baseUrl,
        public readonly string $endpoint,
        private readonly \SensitiveParameterValue $token,
        public readonly ?string $reference,
        public readonly string $refresh,
        public readonly float $ttl,
        public readonly float $maxStale,
        public readonly float $timeout,
        public readonly int $retries,
        public readonly float $fallbackMaxAge,
    ) {}

    public static function resolve(
        ?string $host,
        #[\SensitiveParameter]
        ?string $token,
        ?string $env,
        string $refresh,
        int|float|string|\DateInterval $ttl,
        int|float|string|\DateInterval|null $maxStale,
        int|float|string|\DateInterval $timeout,
        int $retries,
        int|float|string|\DateInterval $fallbackMaxAge,
    ): self {
        $baseUrl = self::normalizeHost($host ?? Env::read('DOPBASE_SERVER'));
        $token = self::checkToken($token ?? Env::read('DOPBASE_TOKEN'));
        $reference = ($env ?? Env::read('DOPBASE_ENV')) ?: null;
        $query = $reference === null ? '' : '?reference=' . self::encodeComponent($reference);

        $ttl = Duration::seconds($ttl, 'ttl');
        // Unset, it grows with ttl, so `ttl: '1h'` alone is enough.
        $maxStale = $maxStale === null
            ? max(self::DEFAULT_MAX_STALE, $ttl)
            : Duration::seconds($maxStale, 'maxStale');
        if ($maxStale < $ttl) {
            throw new DopbaseConfigError('maxStale must be at least as long as ttl.');
        }
        $timeout = Duration::seconds($timeout, 'timeout');
        if ($timeout <= 0) {
            throw new DopbaseConfigError('timeout must be more than 0.');
        }
        if ($retries < 0 || $retries > 5) {
            throw new DopbaseConfigError('retries must be a whole number from 0 to 5.');
        }

        return new self(
            $baseUrl,
            $baseUrl . self::RUNTIME_PATH . $query,
            new \SensitiveParameterValue($token),
            $reference,
            self::resolveRefresh($refresh),
            $ttl,
            $maxStale,
            $timeout,
            $retries,
            Duration::seconds($fallbackMaxAge, 'fallback maxAge'),
        );
    }

    public function token(): string
    {
        /** @var string */
        return $this->token->getValue();
    }

    /**
     * `acme.dopbase.dev` becomes `https://acme.dopbase.dev`. Keeps a base path, drops a trailing
     * slash. The result must equal what the Node SDK's normalizeHost gives, because the key of the
     * stored copy is derived from it.
     */
    public static function normalizeHost(?string $raw): string
    {
        $host = trim($raw ?? '');
        if ($host === '') {
            throw new DopbaseConfigError(
                'No Dopbase server. Set DOPBASE_SERVER (for example acme.dopbase.dev) or pass host:.'
                    . self::oldNameHint(),
                'HOST_MISSING',
            );
        }
        $url = preg_match('~\A[a-z][a-z\d+.-]*://~i', $host) === 1 ? $host : "https://{$host}";
        // parse_url replaces control characters with "_" instead of refusing them.
        $parts = preg_match('/[\x00-\x1f\x7f]/', $url) === 1 ? false : parse_url($url);
        if ($parts === false) {
            throw self::invalidHost("DOPBASE_SERVER isn't a valid host or URL.");
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme === 'dop') {
            throw self::invalidHost(
                "dop:// connection strings aren't supported. Set DOPBASE_SERVER and DOPBASE_TOKEN instead.",
            );
        }
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw self::invalidHost('DOPBASE_SERVER must use https://.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw self::invalidHost("DOPBASE_SERVER can't contain credentials. Put the token in DOPBASE_TOKEN.");
        }
        if (($parts['query'] ?? '') !== '' || ($parts['fragment'] ?? '') !== '') {
            throw self::invalidHost("DOPBASE_SERVER can't have a query string or #fragment.");
        }
        $hostname = self::hostname($parts['host'] ?? '');
        if ($hostname === null) {
            throw self::invalidHost("DOPBASE_SERVER isn't a valid host or URL.");
        }
        if ($scheme === 'http' && !\in_array($hostname, self::LOCAL_HOSTS, true)) {
            throw new DopbaseConfigError(
                'Plain http:// is only allowed for localhost. Use https:// for this host.',
                'HOST_INSECURE',
            );
        }
        $port = $parts['port'] ?? null;
        $default = $scheme === 'https' ? 443 : 80;
        $path = preg_replace_callback(
            '~[^A-Za-z0-9/%:@!$&\'()*+,;=\-._\~]~',
            static fn(array $match): string => rawurlencode($match[0]),
            $parts['path'] ?? '',
        );

        return "{$scheme}://{$hostname}" . ($port === null || $port === $default ? '' : ":{$port}")
            . rtrim((string) $path, '/');
    }

    /** Lowercase, with IPv6 in its short form, as WHATWG URLs write it. Null if it isn't a host. */
    private static function hostname(string $raw): ?string
    {
        if (str_starts_with($raw, '[')) {
            $packed = @inet_pton(trim($raw, '[]'));

            return $packed === false ? null : '[' . inet_ntop($packed) . ']';
        }
        $name = strtolower($raw);

        return preg_match('/\A[a-z0-9_]([a-z0-9_.-]*[a-z0-9_])?\z/', $name) === 1 ? $name : null;
    }

    private static function invalidHost(string $message): DopbaseConfigError
    {
        return new DopbaseConfigError($message, 'HOST_INVALID');
    }

    // Dopbase 0.2.4 renamed the CLI's DOPBASE_URL to DOPBASE_SERVER, and to the server DOPBASE_HOST
    // is the address it listens on, such as 0.0.0.0, which can be set next to an app. Neither is
    // read as the server to call, so a stale one only gets a hint.
    private static function oldNameHint(): string
    {
        $set = array_filter(['DOPBASE_HOST', 'DOPBASE_URL'], static fn(string $name) => Env::read($name) !== null);
        if ($set === []) {
            return '';
        }

        return "\n" . implode(' and ', $set) . (\count($set) > 1 ? ' are' : ' is')
            . ' set, but the SDK reads the server only from DOPBASE_SERVER.';
    }

    private static function checkToken(#[\SensitiveParameter] ?string $token): string
    {
        $value = trim($token ?? '');
        if ($value === '') {
            throw new DopbaseConfigError('No runner token. Set DOPBASE_TOKEN or pass token:.', 'TOKEN_MISSING');
        }
        if (preg_match('/\Adbs_[A-Za-z0-9_-]{43}\z/', $value) !== 1) {
            throw new DopbaseConfigError(
                "DOPBASE_TOKEN isn't a runner token. It should be dbs_ followed by 43 characters.",
                'TOKEN_INVALID',
            );
        }

        return $value;
    }

    /** @return 'once'|'ttl' */
    private static function resolveRefresh(string $mode): string
    {
        return match ($mode) {
            'auto', 'ttl' => 'ttl',
            'once' => 'once',
            'poll' => throw new DopbaseConfigError(
                "refresh: 'poll' needs a background thread, which PHP doesn't have. Use 'ttl' and call "
                . 'load() at the start of each request or job.',
            ),
            'stream' => throw new DopbaseConfigError(
                "refresh: 'stream' needs change events from the Dopbase server, which aren't available "
                . "yet. Use 'ttl'.",
            ),
            default => throw new DopbaseConfigError("refresh must be 'auto', 'once' or 'ttl'."),
        };
    }

    /** JavaScript's encodeURIComponent, so every SDK sends the same URL. */
    private static function encodeComponent(string $value): string
    {
        return strtr(rawurlencode($value), ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')']);
    }
}
