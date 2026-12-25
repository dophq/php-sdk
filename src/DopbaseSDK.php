<?php

declare(strict_types=1);

namespace Dopbase;

use Dopbase\Errors\DopbaseConfigError;
use Dopbase\Errors\DopbaseError;
use Dopbase\Errors\DopbaseValidationError;
use Dopbase\Http\CurlTransport;
use Dopbase\Http\FetchResult;
use Dopbase\Http\HttpRequest;
use Dopbase\Http\HttpResponse;
use Dopbase\Http\RuntimeApi;
use Dopbase\Internal\Attempt;
use Dopbase\Internal\Config;
use Dopbase\Internal\Env;
use Dopbase\Internal\Held;
use Dopbase\Internal\Injector;
use Dopbase\Internal\SchemaRunner;
use Dopbase\Internal\StoredState;
use Dopbase\Internal\Vault;
use Dopbase\Stores\CacheStore;
use Dopbase\Stores\FileStore;

/**
 * Loads the secrets of one Dopbase environment with a runner token and keeps
 * them fresh.
 *
 * `load()` does the network work and is cheap to call again. Under PHP-FPM,
 * create one per request: it reads the encrypted copy and asks the server only
 * once `ttl` has passed. In a worker, create one at startup and call `load()`
 * at the start of each request or job.
 *
 * @template T = array<string, string>
 */
class DopbaseSDK
{
    public const VERSION = '0.1.0';

    private readonly Config $config;
    private readonly RuntimeApi $api;
    private readonly ?Vault $vault;
    private readonly ?\Closure $schema;
    private readonly Injector $injector;

    /** @var array<string, string> */
    private readonly array $defaults;

    /** @var array<int, array{listener: \Closure, keys: list<string>|null}> */
    private array $changeListeners = [];

    /** @var array<int, \Closure> */
    private array $errorListeners = [];

    /** Wraps a Held, so that dd() and var_export() can't print the secrets. */
    private ?\SensitiveParameterValue $held = null;

    /** Sent as If-None-Match. Moves ahead of $held when new values fail the schema. */
    private ?string $etag = null;

    /** When the last check failed. load() doesn't wait on another check for one ttl. */
    private ?float $failedAt = null;
    private bool $stale = false;
    private ?DopbaseValidationError $rejected = null;
    private ?DopbaseError $stopped = null;
    private ?InjectOptions $sync = null;

    /**
     * @param string|null $host `DOPBASE_SERVER` when null
     * @param string|null $token `DOPBASE_TOKEN` when null
     * @param string|null $env `DOPBASE_ENV` when null. The environment you expect, as `env_…` or
     *                         `project/env`
     * @param string $refresh 'auto', 'once' or 'ttl'. 'auto' means 'ttl'
     * @param int|float|string|\DateInterval $ttl how long to trust values before checking again.
     *                                            Durations are milliseconds or a string like '30s'
     * @param int|float|string|\DateInterval|null $maxStale how stale values may get before `load()`
     *                                                      waits for fresh ones. '10m', or `ttl` if
     *                                                      longer, when null
     * @param int|float|string|\DateInterval $timeout for one request, body included
     * @param int $retries after a network error, 5xx, 408 or 429. 0 to 5
     * @param (callable(array<string, string>): (T|null))|null $schema checks or converts the
     *                                                                 values. Throw to refuse them;
     *                                                                 return nothing to keep them
     * @param array<string, string> $defaults values for keys the server doesn't return
     * @param bool|CacheStore|FallbackOptions $fallback false turns the stored copy off
     * @param (callable(HttpRequest): HttpResponse)|null $transport cURL when null
     * @param \Psr\Log\LoggerInterface|null $logger `error_log()` when null
     */
    public function __construct(
        ?string $host = null,
        #[\SensitiveParameter]
        ?string $token = null,
        ?string $env = null,
        string $refresh = 'auto',
        int|float|string|\DateInterval $ttl = '60s',
        int|float|string|\DateInterval|null $maxStale = null,
        int|float|string|\DateInterval $timeout = '5s',
        int $retries = 2,
        ?callable $schema = null,
        #[\SensitiveParameter]
        array $defaults = [],
        bool|CacheStore|FallbackOptions $fallback = true,
        ?callable $transport = null,
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
    ) {
        $options = match (true) {
            $fallback instanceof FallbackOptions => $fallback,
            $fallback instanceof CacheStore => new FallbackOptions($fallback),
            default => new FallbackOptions(),
        };
        $this->config = Config::resolve(
            $host,
            $token,
            $env,
            $refresh,
            $ttl,
            $maxStale,
            $timeout,
            $retries,
            $options->maxAge,
        );
        $this->vault = $fallback === false ? null : new Vault(
            $options->store ?? new FileStore(),
            $this->config->baseUrl,
            $this->config->token(),
        );
        $this->schema = $schema === null ? null : $schema(...);
        $this->defaults = self::checkDefaults($defaults);
        $this->injector = new Injector();
        $this->api = new RuntimeApi(
            $this->config,
            ($transport ?? new CurlTransport())(...),
            $this->pause(...),
            \sprintf('dopbase-php/%s php/%s', self::VERSION, \PHP_VERSION),
        );
    }

    /**
     * Makes the values available, asking the server only when the ones at hand are older than `ttl`.
     *
     * @param bool|InjectOptions $inject also write them to `getenv()`, `$_ENV` and `$_SERVER`
     * @param (callable(\Closure(): void): mixed)|null $waitUntil runs a function after the response,
     *                                                            such as Laravel's
     *                                                            `app()->terminating(...)`. Values
     *                                                            younger than `maxStale` are then
     *                                                            used at once and checked there
     *
     * @throws DopbaseError when there are no values to use
     */
    public function load(bool|InjectOptions $inject = false, ?callable $waitUntil = null): static
    {
        $waitUntil = $waitUntil === null ? null : $waitUntil(...);
        if ($this->held === null) {
            $this->firstLoad($waitUntil);
        } elseif ($this->config->refresh === 'ttl') {
            $this->revalidateIfDue($waitUntil);
        }
        if ($inject !== false) {
            $this->inject($inject === true ? new InjectOptions() : $inject);
        }

        return $this;
    }

    /**
     * Asks the server now, whatever `refresh` and `ttl` say, and updates the stored copy that other
     * processes read.
     *
     * @throws DopbaseError when the check fails, or the server's values don't pass the schema
     */
    public function refresh(): SnapshotInfo
    {
        if ($this->held === null) {
            $stored = $this->readStored();
            $this->applyFirst($this->api->fetch($stored?->etag), $stored);
            $this->persist();
        } else {
            if ($this->stopped !== null) {
                throw $this->stopped;
            }
            $this->revalidate(null);
            // A 304 for a refused revision: the server answered, but these aren't its values.
            if ($this->rejected !== null) {
                throw $this->rejected;
            }
        }

        return $this->info($this->held());
    }

    /** The value of `$key`, or null. With a schema, the key, property or offset of its output. */
    public function get(string $key): mixed
    {
        $values = $this->held()->values;
        if (\is_array($values)) {
            return $values[$key] ?? null;
        }
        if ($values instanceof \ArrayAccess) {
            return $values[$key] ?? null;
        }

        return \is_object($values) ? get_object_vars($values)[$key] ?? null : null;
    }

    /**
     * Like `get()`, but throws when the key isn't set.
     *
     * @throws DopbaseError with `errorCode` `KEY_MISSING`
     */
    public function require(string $key): mixed
    {
        return $this->get($key) ?? throw new DopbaseError(
            \sprintf('%s isn\'t set in "%s".', $key, $this->held()->stored->snapshot->environment),
            'KEY_MISSING',
        );
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * Every value. With a `schema`, its output.
     *
     * @return T
     */
    public function getAll(): mixed
    {
        /** @var T */
        return $this->held()->values;
    }

    /** Where the values came from and how fresh they are. Null before the first `load()`. */
    public function snapshot(): ?SnapshotInfo
    {
        return $this->held === null ? null : $this->info($this->held());
    }

    /**
     * Calls `$listener` when a later `load()` or `refresh()` in this process finds new values.
     *
     * @param callable(T, ChangeSet): mixed $listener
     * @param list<string>|null $keys hear about these keys only
     *
     * @return \Closure(): void unsubscribes
     */
    public function onChange(callable $listener, ?array $keys = null): \Closure
    {
        $this->changeListeners[] = ['listener' => $listener(...), 'keys' => $keys];
        $id = array_key_last($this->changeListeners);

        return function () use ($id): void {
            unset($this->changeListeners[$id]);
        };
    }

    /**
     * Calls `$listener` with failures that `load()` recovered from, instead of logging them.
     *
     * @param callable(DopbaseError): mixed $listener
     *
     * @return \Closure(): void unsubscribes
     */
    public function onError(callable $listener): \Closure
    {
        $this->errorListeners[] = $listener(...);
        $id = array_key_last($this->errorListeners);

        return function () use ($id): void {
            unset($this->errorListeners[$id]);
        };
    }

    /** @return array<string, mixed> never the token or a value */
    public function __debugInfo(): array
    {
        $held = $this->held === null ? null : $this->held();

        return [
            'host' => $this->config->baseUrl,
            'token' => 'dbs_***',
            'environment' => $held?->stored->snapshot->environment,
            'keys' => \count($held->raw ?? []),
        ];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException(static::class . " can't be serialized: it holds the runner token.");
    }

    /** @internal a seam for tests */
    protected function now(): float
    {
        return microtime(true);
    }

    /** @internal a seam for tests */
    protected function pause(float $seconds): void
    {
        usleep((int) round($seconds * 1_000_000));
    }

    // The first load of a process, which under PHP-FPM is every request

    private function firstLoad(?\Closure $waitUntil): void
    {
        $stored = $this->readStored();
        $attempt = null;
        if ($stored !== null && $this->config->refresh === 'ttl') {
            $age = $this->age($stored->fetchedAt);
            $attempt = $age < $this->config->ttl ? null : $this->readAttempt($stored);
            if ($age < $this->config->ttl || $this->anotherAsked($attempt, $age)) {
                if ($this->tryStored($stored)) {
                    $this->stale = $attempt?->outcome === Attempt::FAILED;
                    $this->failedAt = $this->stale ? $attempt?->at : null;
                    $this->debug($this->stale ? 'using the stored copy: the last check failed' : 'using the stored copy');

                    return;
                }
                // Written before a schema change, most likely. Ask the server, without its ETag.
                $stored = null;
            }
        }
        if ($stored !== null && $this->config->refresh === 'ttl') {
            // After a refusal it stays REFUSED, so no process uses the copy while this one asks.
            $this->writeAttempt($attempt === null ? Attempt::ASKING : $attempt->outcome);
            if (
                $waitUntil !== null
                && $attempt?->outcome !== Attempt::REFUSED
                && $this->age($stored->fetchedAt) < $this->config->maxStale
                && $this->tryStored($stored)
            ) {
                $this->stale = $attempt?->outcome === Attempt::FAILED;
                $waitUntil(fn() => $this->revalidateReporting(null));

                return;
            }
        }
        try {
            $this->applyFirst($this->api->fetch($stored?->etag), $stored);
        } catch (DopbaseError $error) {
            if (!$this->fallBack($error, $stored)) {
                throw $error;
            }

            return;
        }
        $this->background($this->persist(...), $waitUntil);
    }

    /**
     * Whether another process checked, or is checking, recently enough to go by its result. Its
     * success would show as a fresh stored copy, so the check is either running or has failed.
     */
    private function anotherAsked(?Attempt $attempt, float $age): bool
    {
        if ($attempt === null || $this->age($attempt->at) >= $this->config->ttl) {
            return false;
        }

        return match ($attempt->outcome) {
            Attempt::FAILED => $age <= $this->config->fallbackMaxAge,
            Attempt::ASKING => $age < $this->config->maxStale,
            Attempt::REFUSED => false,
        };
    }

    private function applyFirst(FetchResult $result, ?StoredState $stored): void
    {
        if ($result->snapshot !== null) {
            $this->apply(new StoredState($result->snapshot, $result->etag, $this->now()), 'live');
        } elseif ($stored !== null) {
            $this->debug('the stored copy is current (304)');
            $this->apply(new StoredState($stored->snapshot, $result->etag, $this->now()), 'live');
        }
    }

    /** Uses the stored copy after a failed first check. False when the failure has to be thrown. */
    private function fallBack(DopbaseError $error, ?StoredState $stored): bool
    {
        if ($stored === null) {
            return false;
        }
        $ttlMode = $this->config->refresh === 'ttl';
        $outcome = self::outcomeOf($error);
        // In 'once', a value that breaks the schema is a failed start.
        if ($outcome === Attempt::REFUSED || (!$ttlMode && !$error->isAvailabilityError())) {
            if ($ttlMode) {
                $this->writeAttempt($outcome);
            }

            return false;
        }
        if ($this->age($stored->fetchedAt) > $this->config->fallbackMaxAge || !$this->tryStored($stored)) {
            return false;
        }
        if ($ttlMode) {
            $this->writeAttempt($outcome);
        }
        $this->failedAt = $this->now();
        $this->stale = true;
        $this->debug('using the stored copy from ' . gmdate('Y-m-d\TH:i:s\Z', (int) $stored->fetchedAt));
        $this->emitError($error);

        return true;
    }

    private function tryStored(StoredState $stored): bool
    {
        try {
            $this->apply($stored, 'store');
        } catch (DopbaseValidationError $error) {
            $this->debug("ignoring the stored copy: {$error->getMessage()}");

            return false;
        }

        return true;
    }

    // Later checks in the same process

    private function revalidateIfDue(?\Closure $waitUntil): void
    {
        $age = $this->age($this->held()->stored->fetchedAt);
        if ($this->stopped !== null || $age < $this->config->ttl) {
            return;
        }
        // During an outage, don't make every request wait out the timeout and retries again.
        if ($this->failedAt !== null && $this->age($this->failedAt) < $this->config->ttl) {
            return;
        }
        if ($waitUntil !== null && $age < $this->config->maxStale) {
            $waitUntil(fn() => $this->revalidateReporting(null));

            return;
        }
        $this->revalidateReporting($waitUntil);
    }

    /** Keeps serving what we have: the error is reported, not thrown. */
    private function revalidateReporting(?\Closure $waitUntil): void
    {
        try {
            $this->revalidate($waitUntil);
        } catch (DopbaseError $error) {
            $this->emitError($error);
        }
    }

    private function revalidate(?\Closure $waitUntil): void
    {
        try {
            $result = $this->api->fetch($this->etag);
            if ($result->snapshot === null && $this->rejected !== null) {
                // Still the revision the schema refused. The held values are older than the server's.
                $this->debug('no changes (304) to the refused revision');
                $this->recordFailure();

                return;
            }
            $changes = $this->applyLater($result);
        } catch (DopbaseError $error) {
            if ($error->isAccessError()) {
                // A revoked token must not keep pulling. Keep the values, stop asking.
                $this->stopped = $error;
            }
            $this->recordFailure(self::outcomeOf($error));

            throw $error;
        }
        $this->failedAt = null;
        $this->stale = false;
        $this->background($this->persist(...), $waitUntil);
        if (!$changes->isEmpty()) {
            $this->notify($changes);
        }
    }

    private function applyLater(FetchResult $result): ChangeSet
    {
        $held = $this->held();
        if ($result->snapshot === null) {
            $this->debug('no changes (304)');
            $stored = new StoredState($held->stored->snapshot, $result->etag, $this->now());
            $this->hold(new Held($stored, 'live', $held->raw, $held->values));

            return new ChangeSet();
        }
        $state = new StoredState($result->snapshot, $result->etag, $this->now());
        try {
            $this->apply($state, 'live');
        } catch (DopbaseValidationError $error) {
            // Don't download the same rejected revision again on every check.
            $this->etag = $result->etag;
            $this->rejected = $error;

            throw $error;
        }
        $changes = ChangeSet::between($held->raw, $this->held()->raw);
        if (!$changes->isEmpty()) {
            $this->debug(\sprintf(
                'revision %s: %d added, %d changed, %d removed',
                substr($result->snapshot->revision, 0, 12),
                \count($changes->added),
                \count($changes->changed),
                \count($changes->removed),
            ));
            if ($this->sync !== null) {
                $this->inject($this->sync);
            }
        }

        return $changes;
    }

    // State

    /** Makes `$state` current, or throws the schema's refusal and keeps what was there. */
    private function apply(StoredState $state, string $source): void
    {
        /** @var 'live'|'store' $source */
        $raw = $state->snapshot->values() + $this->defaults;
        $values = $this->schema === null
            ? $raw
            : SchemaRunner::run($this->schema, $raw, $state->snapshot->environment);
        $this->hold(new Held($state, $source, $raw, $values));
        $this->rejected = null;
    }

    private function hold(Held $held): void
    {
        $this->held = new \SensitiveParameterValue($held);
        $this->etag = $held->stored->etag;
    }

    private function held(): Held
    {
        /** @var Held|null $held */
        $held = $this->held?->getValue();

        return $held ?? throw new DopbaseError('Secrets are not loaded yet. Call load() first.', 'NOT_LOADED');
    }

    /**
     * FAILED lets other processes use the stored copy. In 'ttl', a copy means the app was already
     * running, so a value that breaks the schema is a bad change to ride out, not a failed start.
     *
     * @return Attempt::FAILED|Attempt::REFUSED
     */
    private static function outcomeOf(DopbaseError $error): string
    {
        return $error->isAvailabilityError() || $error->errorCode === 'SCHEMA_INVALID'
            ? Attempt::FAILED
            : Attempt::REFUSED;
    }

    /** @param Attempt::* $outcome */
    private function recordFailure(string $outcome = Attempt::FAILED): void
    {
        $this->failedAt = $this->now();
        $this->stale = true;
        if ($this->config->refresh === 'ttl') {
            $this->writeAttempt($outcome);
        }
    }

    private function info(Held $held): SnapshotInfo
    {
        $snapshot = $held->stored->snapshot;

        return new SnapshotInfo(
            $snapshot->project,
            $snapshot->projectId,
            $snapshot->environment,
            $snapshot->environmentId,
            $snapshot->revision,
            new \DateTimeImmutable(\sprintf('@%.6F', $held->stored->fetchedAt)),
            $held->source,
            $this->stale,
        );
    }

    /** A clock that was set back must not make a copy from the "future" look fresh for hours. */
    private function age(float $since): float
    {
        return abs($this->now() - $since);
    }

    // The stored copy

    private function readStored(): ?StoredState
    {
        try {
            $stored = $this->vault?->read();
        } catch (\Exception $error) {
            $this->debug("couldn't read the stored copy: {$error->getMessage()}");

            return null;
        }
        if ($stored === null || $this->config->reference === null) {
            return $stored;
        }
        // The copy is keyed by host and token only. Never serve it past a DOPBASE_ENV it doesn't match.
        $snapshot = $stored->snapshot;
        $names = [$snapshot->environmentId, "{$snapshot->project}/{$snapshot->environment}"];
        if (\in_array($this->config->reference, $names, true)) {
            return $stored;
        }
        $this->debug("ignoring a stored copy of {$snapshot->environment}: env is {$this->config->reference}");

        return null;
    }

    private function persist(): void
    {
        try {
            $this->vault?->write($this->held()->stored);
        } catch (\Exception $error) {
            $this->warn(
                "Couldn't save the encrypted copy, so every new process has to ask the server: {$error->getMessage()}",
            );
        }
    }

    /** The last check any process made, unless the stored copy is newer than it. */
    private function readAttempt(StoredState $stored): ?Attempt
    {
        try {
            $attempt = $this->vault?->readAttempt();
        } catch (\Exception $error) {
            $this->debug("couldn't read the last check: {$error->getMessage()}");

            return null;
        }

        return $attempt !== null && $attempt->at > $stored->fetchedAt ? $attempt : null;
    }

    /** @param Attempt::* $outcome */
    private function writeAttempt(string $outcome): void
    {
        try {
            $this->vault?->writeAttempt(new Attempt($this->now(), $outcome));
        } catch (\Exception $error) {
            $this->debug("couldn't save the last check: {$error->getMessage()}");
        }
    }

    // Injection, listeners and logging

    private function inject(InjectOptions $options): void
    {
        $result = $this->injector->inject($this->held()->raw, $options);
        if (!$options->keepToken) {
            Env::take('DOPBASE_TOKEN', $options->putenv);
        }
        if ($options->sync) {
            $this->sync = $options;
        }
        if ($result['blocked'] !== []) {
            $this->warn(
                'Not injecting ' . implode(', ', $result['blocked'])
                . ': these names load extra code. List them in allow to inject them anyway, or in exclude to drop this warning.',
            );
        }
        $this->debug("injected {$result['set']} variables");
    }

    private function notify(ChangeSet $changes): void
    {
        foreach ($this->changeListeners as ['listener' => $listener, 'keys' => $keys]) {
            if ($keys === null || array_intersect($keys, $changes->keys()) !== []) {
                $this->call('onChange', $listener, $this->held()->values, $changes);
            }
        }
    }

    private function emitError(DopbaseError $error): void
    {
        if ($this->errorListeners === []) {
            $this->warn($error->getMessage());
        }
        foreach ($this->errorListeners as $listener) {
            $this->call('onError', $listener, $error);
        }
    }

    private function call(string $name, \Closure $listener, #[\SensitiveParameter] mixed ...$arguments): void
    {
        try {
            $listener(...$arguments);
        } catch (\Throwable $error) {
            // Not its message, which could quote one of the values it was given.
            $this->warn(\sprintf(
                'An %s listener threw %s at %s:%d.',
                $name,
                $error::class,
                $error->getFile(),
                $error->getLine(),
            ));
        }
    }

    /** @param \Closure(): void $work */
    private function background(\Closure $work, ?\Closure $waitUntil): void
    {
        $waitUntil === null ? $work() : $waitUntil($work);
    }

    private function debug(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->debug($message);
        } elseif (preg_match('/(^|,)\s*(dopbase|dopbase:\*|\*)\s*(,|$)/', Env::read('DEBUG') ?? '') === 1) {
            error_log("[dopbase] {$message}");
        }
    }

    private function warn(string $message): void
    {
        $this->logger !== null ? $this->logger->warning($message) : error_log("[dopbase] {$message}");
    }

    /**
     * @param array<mixed> $defaults
     *
     * @return array<string, string>
     */
    private static function checkDefaults(#[\SensitiveParameter] array $defaults): array
    {
        foreach ($defaults as $key => $value) {
            $key = (string) $key;
            if (!\is_string($value) || $key === '' || strpbrk($key, "=\0") !== false || str_contains($value, "\0")) {
                throw new DopbaseConfigError('defaults must map variable names to strings.');
            }
        }

        /** @var array<string, string> $defaults */
        return $defaults;
    }
}
