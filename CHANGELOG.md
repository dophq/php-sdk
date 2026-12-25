# Changelog

All notable changes to the Dopbase PHP SDK are documented in this file.

## 0.1.0 - 2026-12-25

First release of the [Dopbase](https://dopbase.com) PHP SDK, published on
Packagist as `dopbase/sdk`. It loads an environment's secrets from a Dopbase
server at runtime in PHP web apps, workers and console commands, and picks up
changes without a restart. It follows the
[Node SDK](https://github.com/dophq/node-sdk) 0.1.2. The README lists
[what is different in PHP](README.md#how-it-differs-from-the-node-sdk).

### Added

- `DopbaseSDK` loads secrets from `GET /api/v1/runtime/secrets` with
  `DOPBASE_SERVER` and `DOPBASE_TOKEN`. Set `DOPBASE_ENV` to check that the
  token belongs to the environment you expect.
- Refresh modes `'ttl'` (the default) and `'once'`. All PHP-FPM workers on a
  machine share one check per `ttl`, and an unchanged environment costs a 304.
  See [Refresh](README.md#refresh-and-secret-rotation).
- `load(waitUntil: ...)` answers with the stored values and checks for new ones
  after the response, for example with Laravel's `terminating()`.
- `get`, `getAll`, `has` and `require`, with a `schema` callable to check or
  convert values and `defaults` for missing keys.
- `onChange`, `onError`, `snapshot()` and `refresh()`.
- An encrypted copy of the last good values (a file or your own `CacheStore`)
  that new processes read, and that keeps the app running through network errors
  and 5xx responses. The Node and Python SDKs can read it too. See
  [Offline fallback](README.md#error-handling-and-offline-fallback).
- `load(inject: true)` and `register.php` fill `getenv()`, `$_ENV` and
  `$_SERVER` as a phpdotenv replacement, block names such as `PHPRC` and
  `LD_PRELOAD`, and remove `DOPBASE_TOKEN` afterwards. `register.php` also works
  as an `auto_prepend_file`.
- `Dopbase\Testing\TestDopbaseSDK` for app tests without a server.
