# Dopbase SDK for PHP

[![CI](https://github.com/dophq/php-sdk/actions/workflows/ci.yml/badge.svg)](https://github.com/dophq/php-sdk/actions/workflows/ci.yml)
[![Packagist version](https://img.shields.io/packagist/v/dopbase/sdk.svg)](https://packagist.org/packages/dopbase/sdk)
[![PHP version](https://img.shields.io/packagist/dependency-v/dopbase/sdk/php.svg)](https://packagist.org/packages/dopbase/sdk)
[![License](https://img.shields.io/packagist/l/dopbase/sdk.svg)](https://github.com/dophq/php-sdk/blob/main/LICENSE)

Load secrets and PHP environment variables at runtime, in Laravel, Symfony,
WordPress and plain PHP. It can replace `vlucas/phpdotenv`, and your code can
keep reading `getenv()` and `$_ENV`.

This is the official PHP SDK for [Dopbase](https://dopbase.com), the
[open-source](https://github.com/dophq/dopbase),
[self-hosted secrets manager](https://dopbase.com) that ships as a single
binary. It uses a runner token to load a Dopbase environment's secrets and
environment variables into your app at runtime, so no `.env` file travels with
your code.

Under PHP-FPM every request starts from nothing, so the SDK keeps an encrypted
copy of the values on disk. Requests read that copy, and about once a minute one
of them asks the server whether anything changed. If Dopbase is down, the copy
keeps the app running. See [how Dopbase works](https://dopbase.com/how-it-works)
for the server side.

It runs on PHP 8.2+ on Linux, macOS and Windows and needs the `curl`, `json` and
`openssl` extensions. It has no Composer dependencies.

Jump to [Laravel](#laravel-env-variables-and-secrets),
[Symfony](#symfony-environment-variables),
[WordPress](#wordpress-environment-variables),
[PHP-FPM](#php-fpm-environment-variables) or
[moving from phpdotenv](#migrate-from-phpdotenv).

## Install

```bash
composer require dopbase/sdk
```

## Quick start

Create a [runner token](https://docs.dopbase.com/reference/glossary) for the
environment in the Dopbase Admin UI or with
[`dopbase token create`](https://docs.dopbase.com/cli/commands), then set two
env vars:

```bash
DOPBASE_SERVER=acme.dopbase.dev
DOPBASE_TOKEN=dbs_...
```

No server yet? Follow the
[quick start](https://docs.dopbase.com/guide/quick-start) to run one, or use
[Dopbase Cloud](https://docs.dopbase.com/cloud/).

```php
use Dopbase\DopbaseSDK;

$env = (new DopbaseSDK())->load();

$env->get('DATABASE_URL');
```

The token decides which environment you get, so the SDK needs nothing else.
`load()` reads the stored copy when it can and asks the server when it has to.
Calling it again is cheap.

### Typed and validated values

Pass any callable that takes the array of values. Whatever it returns, an array
or an object, is what `get()` and `getAll()` read from:

```php
final class Settings
{
    public function __construct(
        public readonly string $DATABASE_URL,
        public readonly int $PORT,
    ) {}
}

$env = (new DopbaseSDK(schema: fn (array $values) => new Settings(
    DATABASE_URL: $values['DATABASE_URL'],
    PORT: (int) ($values['PORT'] ?? 3000),
)))->load();

$env->get('PORT');       // int
$env->getAll()->PORT;    // the Settings instance
```

To refuse values, throw. A `DopbaseValidationError` can name the keys that are
wrong:

```php
use Dopbase\Errors\DopbaseIssue;
use Dopbase\Errors\DopbaseValidationError;

$schema = function (array $values): void {
    if (!filter_var($values['API_URL'] ?? '', FILTER_VALIDATE_URL)) {
        throw new DopbaseValidationError('Bad settings', [new DopbaseIssue('must be a URL', 'API_URL')]);
    }
};
```

A schema that returns nothing keeps the values as they are. For any other
exception, the SDK reports its class and leaves out its message, which could
quote a secret. For Laravel's `ValidationException` it reports the field names.

### React to secret changes without a restart

Queue workers, Octane, RoadRunner and Swoole keep one process running. Call
`load()` at the start of each job or request there, and listen for changes:

```php
$env->onChange(fn (array $values) => $db->reconnect($values['DATABASE_URL']), ['DATABASE_URL']);

$env->onChange(fn (array $values, $changes) => print implode(', ', $changes->keys()));
```

`$changes` has `added`, `changed` and `removed`, which hold key names only.
`onChange()` returns a function that unsubscribes. Under PHP-FPM you don't need
listeners, because the next request reads the new values.

### Set PHP environment variables (getenv, $_ENV and $_SERVER)

For code that reads `getenv()`, `$_ENV` or `$_SERVER`, inject the values at the
top of the entry file:

```php
(new DopbaseSDK())->load(inject: true);
```

Or require the ready-made file, which does the same and stops the app with a 500
(status 1 on the command line) if the secrets can't be loaded:

```php
require __DIR__ . '/vendor/dopbase/sdk/register.php';
```

It works without a change to the code too, through php.ini or the FPM pool:

```ini
auto_prepend_file = /app/vendor/dopbase/sdk/register.php
```

Injected values last for one request, and PHP-FPM resets the environment after
it.

Variables that are already set are left alone unless you pass `override`. The
SDK never sets `PATH`, `HOME`, `PS1`, `PS2`, or names starting with `DOPBASE_`,
`XDG_` or `LC_`. Names that make a program load extra code (`PHPRC`,
`PHP_INI_SCAN_DIR`, `LD_PRELOAD`, `GIT_SSH_COMMAND` and others) are skipped with
a warning unless you list them in `allow`.

After loading, `DOPBASE_TOKEN` is removed from the environment, so child
processes and libraries can't read it. Another SDK in the same process still
finds it. A child process that uses the SDK itself needs `keepToken`. With
`putenv: false`, `getenv()` and child processes still see the token.

```php
use Dopbase\InjectOptions;

(new DopbaseSDK())->load(inject: new InjectOptions(prefix: 'APP_', sync: true));
```

| Inject option     | Effect                                                                 |
| ----------------- | ---------------------------------------------------------------------- |
| `override`        | Replace variables that are already set                                 |
| `only`, `exclude` | Inject only these keys, or never these                                 |
| `prefix`          | Inject only keys that start with this                                  |
| `allow`           | Code-loading names to inject anyway                                    |
| `keepToken`       | Leave `DOPBASE_TOKEN` in the environment                               |
| `sync`            | Write later changes into the environment too                           |
| `putenv`          | `false` fills `$_ENV` and `$_SERVER` only. `putenv()` isn't thread-safe |

PHP-FPM treats `getenv()` a little differently. See
[PHP-FPM environment variables](#php-fpm-environment-variables).

### Migrate from phpdotenv

[`vlucas/phpdotenv`](https://github.com/vlucas/phpdotenv) reads a `.env` file
from disk. This SDK reads the same values from your Dopbase server, so they stay
out of the repo and the image:

| phpdotenv                                       | dopbase                                       |
| ----------------------------------------------- | --------------------------------------------- |
| `Dotenv::createImmutable(__DIR__)->load()`      | `(new DopbaseSDK())->load(inject: true)`      |
| `Dotenv::createMutable(__DIR__)->load()`        | `inject: new InjectOptions(override: true)`   |
| `$dotenv->required('DATABASE_URL')`             | `$env->require('DATABASE_URL')`               |
| A `.env` file next to the app                   | `DOPBASE_SERVER` and `DOPBASE_TOKEN`          |

If you already have a `.env` file,
[import it into Dopbase](https://docs.dopbase.com/guide/import-env) first. For
the background on `.env` files and their limits, see
[dotenv explained](https://dopbase.com/blog/dotenv-explained) and
[the .env file format](https://dopbase.com/blog/env-file-format). If a `.env`
file with real values was ever committed, read
[why removing the file isn't enough](https://dopbase.com/blog/committed-a-secret-removing-the-file-is-not-enough).

## Configuration

| Env var             | Option  | Meaning                                                                                                                                         |
| ------------------- | ------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `DOPBASE_SERVER`    | `host`  | The server, such as `acme.dopbase.dev`                                                                                                          |
| `DOPBASE_TOKEN`     | `token` | A runner token: `dbs_` followed by 43 characters                                                                                                |
| `DOPBASE_ENV`       | `env`   | Optional. The environment you expect (`env_…` or `project/env`). If the token belongs to another one, the server refuses before reading a value |
| `DOPBASE_CACHE_DIR` |         | Where the encrypted copy is kept. Defaults to a per-user folder in the temp dir                                                                 |

`DOPBASE_SERVER` takes a bare host (`acme.dopbase.dev` means
`https://acme.dopbase.dev`) or a URL with a base path such as
`https://example.com/dopbase`. Plain `http://` is allowed only for `localhost`,
`127.0.0.1` and `[::1]`. The Dopbase CLI reads the same variable. The SDK
ignores `DOPBASE_HOST`, which a Dopbase server uses for the address it listens
on, and `DOPBASE_URL`, the CLI's name for it before Dopbase 0.2.4.

How projects and environments fit together is covered in
[Projects, environments, and secrets](https://docs.dopbase.com/guide/projects-environments-secrets),
and the CLI's names for them in
[Target projects and environments](https://docs.dopbase.com/cli/environment-targeting).

Options are named arguments, and they win over env vars.

| Option      | Default                   | Notes                                                                             |
| ----------- | ------------------------- | --------------------------------------------------------------------------------- |
| `refresh`   | `'auto'`                  | `'ttl'` or `'once'`. `'auto'` means `'ttl'`. See below                            |
| `ttl`       | `'60s'`                   | How long values are trusted before checking again                                 |
| `maxStale`  | `'10m'`, or `ttl` if longer | How stale values may get before `load()` waits for fresh ones                   |
| `timeout`   | `'5s'`                    | For the whole request, body included                                              |
| `retries`   | `2`                       | After a network error, 5xx, 408 or 429. At most 5                                 |
| `schema`    |                           | A callable that checks or converts the values                                     |
| `defaults`  |                           | Values for keys the server doesn't return                                         |
| `fallback`  | `true`: a file, `'7d'`    | `false` turns the stored copy off. Also takes a `CacheStore` or `FallbackOptions` |
| `transport` | cURL                      | A function from `HttpRequest` to `HttpResponse`                                   |
| `logger`    | `error_log()`             | Any PSR-3 logger. `DEBUG=dopbase` turns debug logs on without one                 |

Durations are milliseconds, as in the Node SDK, so `ttl: 60_000` is a minute and
`ttl: 60` is 60 milliseconds. They can also be a `DateInterval` or a string such
as `'500ms'`, `'30s'`, `'5m'`, `'1h'` or `'7d'`, which is easier to read.

The default transport honours `HTTPS_PROXY` and `NO_PROXY`.

## Refresh and secret rotation

Every check sends the last ETag as `If-None-Match`. While nothing has changed,
Dopbase answers `304 Not Modified` without decrypting anything or writing an
[audit event](https://docs.dopbase.com/reference/audit-events), so frequent
checks are cheap. Each real change costs one full response.

| `refresh` | What happens                                                                         |
| --------- | ------------------------------------------------------------------------------------ |
| `'ttl'`   | Values are trusted for `ttl`, across processes. The next `load()` after that checks |
| `'once'`  | One request at the first `load()` of every process. Meant for console commands       |

In `'ttl'` mode all processes on a machine share the stored copy and the time of
the last check:

- While the copy is younger than `ttl`, `load()` reads it and makes no request.
- The first `load()` after `ttl` asks the server and waits for the answer. Other
  processes that start in the meantime use the copy, as long as it's younger than
  `maxStale`.
- If that check fails, everyone keeps the copy for one more `ttl`. During an
  outage, one request per `ttl` waits for the timeout and the retries.

To keep that wait out of every response, pass `waitUntil`, a function that runs
its argument after the response is sent. `load()` then returns the copy at once
and hands the check over, until the copy is older than `maxStale`:

```php
$env->load(waitUntil: fn (\Closure $check) => register_shutdown_function(function () use ($check): void {
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    $check();
}));
```

`refresh()` asks the server right away, whatever the mode, and updates the copy
that other processes read. Run it on each machine after a deploy or a rotation
to skip the wait for `ttl`. It throws if the check fails, or if the server's
current values fail the schema.

## Frameworks and platforms

The Dopbase server must be reachable over HTTPS from wherever the code runs. If
your containers get their values from a Compose file today, see
[Docker Compose env files](https://dopbase.com/blog/docker-compose-env-file)
for how `.env`, `env_file` and `--env-file` differ.

In the frameworks below, set `DOPBASE_SERVER` and `DOPBASE_TOKEN` in the real
environment. The SDK runs before the framework reads its own `.env` file.

### Laravel env variables and secrets

Create `bootstrap/dopbase.php`:

```php
<?php

use Dopbase\DopbaseSDK;
use Dopbase\InjectOptions;
use Illuminate\Foundation\Console\ServeCommand;

// `artisan test` passes its environment to PHPUnit, where it would win over phpunit.xml and point
// the tests at the real database.
if (($_SERVER['argv'][1] ?? '') === 'test') {
    return;
}

// `artisan serve` starts a web server without the variables that aren't on this list. Add DOPBASE_ENV
// if you set it.
if (PHP_SAPI === 'cli') {
    array_push(ServeCommand::$passthroughVariables, 'DOPBASE_SERVER', 'DOPBASE_TOKEN');
}

// The scheduler and queue:listen start artisan again, and that process needs the token.
(new DopbaseSDK())->load(inject: new InjectOptions(keepToken: true));
```

Require it in `public/index.php` and in `artisan`, right after Composer's
autoloader:

```php
require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/../bootstrap/dopbase.php'; // __DIR__.'/bootstrap/dopbase.php' in artisan
```

`env()` in your config files now returns the values from Dopbase, and they win
over `.env`.

`php artisan config:cache` writes the resolved config, secrets included, to
`bootstrap/cache/config.php` in plain text. The cached values also stay the same
until you run it again. If you cache the config, keep secrets out of it and read
them from the SDK through the container:

```php
// AppServiceProvider::register()
$this->app->singleton(DopbaseSDK::class, fn () => (new DopbaseSDK())->load(
    waitUntil: fn (\Closure $check) => $this->app->terminating($check),
));
```

```php
Route::get('/flags', fn (DopbaseSDK $env) => ['checkout' => $env->get('CHECKOUT_FLAG')]);
```

`queue:work` and Octane read the config once, when they start. Restart them
after a secret changes, or call `load()` on the SDK at the start of each job or
request and read values from it.

### Symfony environment variables

Require `register.php` as the first line of `public/index.php` and
`bin/console`:

```php
require dirname(__DIR__).'/vendor/dopbase/sdk/register.php';

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';
```

`%env(DATABASE_URL)%` then resolves to the value from Dopbase, and wins over
`.env`. Symfony reads env vars at runtime, so secrets don't end up in
`var/cache`.

### WordPress environment variables

At the top of `wp-config.php`, with the SDK installed through Composer:

```php
require_once __DIR__ . '/vendor/autoload.php';

$dopbase = (new Dopbase\DopbaseSDK())->load();

define('DB_NAME', $dopbase->require('DB_NAME'));
define('DB_PASSWORD', $dopbase->require('DB_PASSWORD'));
```

### PHP-FPM environment variables

PHP-FPM clears the environment of its workers by default. Pass the variables on
in the pool configuration, or set `clear_env = no`, as the official Docker image
does:

```ini
env[DOPBASE_SERVER] = $DOPBASE_SERVER
env[DOPBASE_TOKEN] = $DOPBASE_TOKEN
```

Two things to know about `getenv()` there:

- In `$_SERVER`, and in `getenv()` under FPM, `HTTP_FOO` is the client's `Foo:`
  request header. The SDK never writes `HTTP_*` names to `$_SERVER`, and a client
  can shadow one in `getenv()`. Read a secret with such a name through `get()`.
- `getenv()` returns values passed with `fastcgi_param` before anything else. If
  you set `DOPBASE_TOKEN` that way, `getenv('DOPBASE_TOKEN')` still returns it
  after loading, although child processes don't get it. Set it in the container
  or with `env[DOPBASE_TOKEN]` in the pool to hide it completely.

### Queue workers and other long-running processes

```php
$env = new DopbaseSDK();

while ($job = $queue->pop()) {
    $env->load();
    handle($job, $env->get('API_KEY'));
}
```

Between checks, `load()` reads from memory.

### AWS Lambda with Bref

Set `DOPBASE_SERVER` and `DOPBASE_TOKEN` on the function. The copy is kept in
`/tmp`, so it lasts as long as the instance.

## Error handling and offline fallback

| Situation                                                            | What the SDK does                                                                                                                                                                                  |
| -------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Network error, timeout, 5xx, 408 or 429                              | Retries with backoff. If it still fails, uses the values in memory or the stored copy, if that's younger than `fallback`'s `maxAge`. `snapshot()->stale` is `true`                                    |
| Token missing, revoked or expired (401), or not a runner token (403) | Never falls back. The first `load()` of a process throws `DopbaseAuthError`. A process that already has values keeps them, reports the error and stops checking                                     |
| `env` names another environment                                      | `DopbaseScopeError`                                                                                                                                                                                |
| Server too old to have `/api/v1/runtime/secrets`                     | `DopbaseUnsupportedServerError`                                                                                                                                                                    |
| New values fail the schema                                           | Keeps the old values, in memory or from the stored copy, reports the error and sets `snapshot()->stale`. With no older values that pass, or in `'once'` mode, `load()` throws. `refresh()` throws until the server has values that pass |
| No network and no stored copy                                        | `load()` throws, so the app fails instead of running without secrets                                                                                                                               |

Failures that `load()` recovers from go to `onError` listeners, or to the logger
if there are none.

```php
$env->onError(fn (DopbaseError $error) => report($error));

$env->snapshot();
// SnapshotInfo(project, projectId, environment, environmentId, revision,
//              fetchedAt, source: 'live' | 'store', stale)
```

A revoked token is noticed at the next check, so a new process can read the
stored copy for up to one `ttl` after you revoke it. With `waitUntil`, the
request that hands over that check still uses the copy, and so do requests that
start before the check has finished.

Every error is a `Dopbase\Errors\DopbaseError`. Its code is in `errorCode`,
since PHP keeps `getCode()` for integers. When the error came from a response,
it also has a `status` and the server's `requestId`.

A `DopbaseNetworkError` says why the request failed in its `errorCode`. All of
them are retried and can fall back to the stored copy.

| `errorCode`          | Meaning                                                                     |
| -------------------- | --------------------------------------------------------------------------- |
| `TLS_ERROR`          | The server's certificate isn't trusted, has expired, or is for another host |
| `CONNECTION_REFUSED` | Nothing is listening at `DOPBASE_SERVER`                                    |
| `DNS_ERROR`          | The host name doesn't resolve                                               |
| `CONNECTION_RESET`   | The connection closed before the server finished answering                  |
| `TIMEOUT`            | No answer within `timeout`                                                  |
| `NETWORK_ERROR`      | Anything else. The message includes the reason                              |

For a local server with a self-signed certificate, use `http://localhost:<port>`
(plain HTTP is allowed for localhost), or trust the certificate with
`curl.cainfo` in php.ini. For problems on the server itself, see
[Troubleshooting the server and CLI](https://docs.dopbase.com/reference/troubleshooting).

## Security

- Error messages, logs, `var_dump()`, `print_r()`, `json_encode()` and Symfony's
  `dd()` never show a secret value or the token when you pass them the SDK. The
  SDK's own calls in a stack trace hide their arguments too, so an error tracker
  doesn't collect them. The SDK refuses to be serialized.
- The stored copy is encrypted with AES-256-GCM. The key is derived from the
  token and the host with HKDF, so another token can't read it. The folder is
  readable by its owner only (mode 0700), each file is mode 0600, and the SDK
  refuses a folder that someone else owns or can write to.
- The stored copy uses the same format as the Node and Python SDKs, so they can
  share `DOPBASE_CACHE_DIR` when they run as the same user.
- Redirects are refused, and HTTPS is required except on localhost.
- Responses are checked the way
  [`dopbase run`](https://docs.dopbase.com/guide/run-an-application) checks
  them: at most 1000 entries and 4 MiB, no empty or duplicate keys, no `=` or
  NUL in keys.
- Injected values are ordinary environment variables. `phpinfo()` and debug
  pages that print `$_ENV` or `$_SERVER` show them, so prefer `get()` in new
  code.

The server side is described in the
[Dopbase security model](https://docs.dopbase.com/reference/security), and
audits and scans are published as
[public security updates](https://docs.dopbase.com/security/).

## Testing your app

`TestDopbaseSDK` serves values from memory through the real response handling,
schema and change events. It extends `DopbaseSDK`, so it fits wherever your code
asks for one:

```php
use Dopbase\Testing\TestDopbaseSDK;

$env = (new TestDopbaseSDK(['FLAG' => 'off']))->load();
$env->set(['FLAG' => 'on']); // onChange listeners have run when this returns
```

## API reference

- `load(inject:, waitUntil:)` makes the values available and returns the SDK.
- `get($key)` returns the value, or `null`.
- `require($key)` throws `DopbaseError` with `errorCode` `KEY_MISSING` if the key
  isn't set.
- `has($key)` tells you whether a key is set.
- `getAll()` returns every value, or the schema's output.
- `refresh()` asks the server now and returns the new `SnapshotInfo`.
- `snapshot()` returns where the values came from and how fresh they are, or
  `null` before the first `load()`.
- `onChange($listener, $keys)` and `onError($listener)` return a function that
  unsubscribes.

## How it differs from the Node SDK

The two follow the same protocol, error codes, defaults and storage format.
These parts are different in PHP:

- There is no background polling, because a PHP request can't outlive its
  response. `refresh: 'poll'` throws, `'auto'` always means `'ttl'`, and there is
  no `interval` and no `close()`.
- The stored copy also serves normal requests inside `ttl`. In Node it's only
  for cold starts during an outage and on serverless.
- Processes share the time and result of the last check through a second small
  encrypted file next to the copy.
- `waitUntil` also works on the first `load()` of a process.
- When new values fail the schema, a new process falls back to an older copy that
  passes. In Node the first `load()` throws.
- `refresh()` works before `load()`.

## FAQ

### How do I load environment variables in PHP without a .env file?

Keep them in Dopbase, set `DOPBASE_SERVER` and `DOPBASE_TOKEN` on the machine,
and call `(new DopbaseSDK())->load(inject: true)` at the top of the entry file.
`getenv('DATABASE_URL')` and `$_ENV['DATABASE_URL']` then return the values from
your Dopbase server.

### Where should a PHP app store API keys and passwords?

Outside the repo, the web root and the container image. A
[self-hosted secrets manager](https://dopbase.com/how-it-works) keeps them
encrypted in one place, with an audit log and access per environment, and the app
fetches them at runtime.

### Can Dopbase replace phpdotenv?

Yes, for any app that can reach your Dopbase server. `load(inject: true)` fills
`getenv()`, `$_ENV` and `$_SERVER` the way phpdotenv does, and no `.env` file is
deployed with the app.

### Does every request call the Dopbase server?

No. By default a machine makes about one request a minute, however many PHP-FPM
workers it has, and that request is usually answered with a 304.

### What happens when the Dopbase server is down?

The app keeps running on the encrypted copy, as long as it's younger than
`maxAge` (7 days by default). A revoked or expired token never falls back.

### Do I have to restart PHP-FPM after a secret changes?

No. Requests pick the change up within `ttl`, 60 seconds by default. Long-running
workers pick it up at their next `load()`. Values you copied elsewhere, such as
Laravel's cached config, keep the old value.

### How does Dopbase compare with Vault, Doppler or AWS Secrets Manager?

Dopbase is one binary that you run yourself. The Dopbase blog compares it with
[HashiCorp Vault](https://dopbase.com/blog/hashicorp-vault-alternative),
[Doppler](https://dopbase.com/blog/best-open-source-secrets-manager-alternative-to-doppler)
and [AWS Secrets Manager](https://dopbase.com/blog/aws-secrets-manager-alternative).

### My containers have a read-only file system

Mount a writable folder, for example a tmpfs, and set `DOPBASE_CACHE_DIR` to it.
Without one the SDK still works, but every request has to ask the server, and
an outage takes the app down. It logs a warning when it can't save the copy.

## Requirements

A Dopbase server with the runtime gate (`GET /api/v1/runtime/secrets`) and a
runner token. To set one up, follow the
[quick start](https://docs.dopbase.com/guide/quick-start) or the
[self-hosted](https://docs.dopbase.com/self-hosting/) guide, or read
[Self-hosted vs Cloud](https://docs.dopbase.com/cloud/self-hosted-vs-cloud) to
pick one. PHP 8.2 or later with the `curl`, `json` and `openssl` extensions.

## Learn more

- [Dopbase](https://dopbase.com), the self-hosted secrets manager this SDK reads from, and
  [how it works](https://dopbase.com/how-it-works)
- [Dopbase server on GitHub](https://github.com/dophq/dopbase)
- [Dopbase documentation](https://docs.dopbase.com/), the
  [quick start](https://docs.dopbase.com/guide/quick-start) and the
  [REST API reference](https://docs.dopbase.com/reference/api)
- The SDKs for [Node.js](https://github.com/dophq/node-sdk),
  [Python](https://github.com/dophq/py-sdk) and
  [Go](https://github.com/dophq/go-sdk)
- [A secrets manager for AI coding agents](https://dopbase.com/ai-agents) and
  [can AI coding agents read your .env file?](https://dopbase.com/blog/coding-agent-can-read-env)
- The [Dopbase blog](https://dopbase.com/blog), for example
  [the best open source, self-hosted secrets managers](https://dopbase.com/blog/best-open-source-self-hosted-secrets-manager),
  [sharing env variables with a team](https://dopbase.com/blog/share-env-variables-with-team),
  [managing .env secrets across projects](https://dopbase.com/blog/manage-env-secrets-multiple-projects) and
  [why development shouldn't use production secrets](https://dopbase.com/blog/development-should-not-have-production-secrets)
- [Changelog](https://github.com/dophq/php-sdk/blob/main/CHANGELOG.md)
- [Contributing](https://github.com/dophq/php-sdk/blob/main/CONTRIBUTING.md) and the
  [security policy](https://github.com/dophq/php-sdk/blob/main/SECURITY.md)
- [Issues and feature requests](https://github.com/dophq/php-sdk/issues)

## License

Apache-2.0
