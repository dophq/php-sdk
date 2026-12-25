# Contributing

Thanks for helping with the Dopbase PHP SDK. Bugs and feature requests go in
[issues](https://github.com/dophq/php-sdk/issues). Report security problems
privately, as [SECURITY.md](SECURITY.md) explains.

## Set up

You need PHP 8.2 or later, [Composer](https://getcomposer.org/) and, for
coverage, the pcov or Xdebug extension:

```bash
composer install
```

## Checks

CI runs these on every pull request, and they should pass before you open one:

```bash
composer lint
composer stan
composer coverage
composer smoke
```

`composer format` fixes what `composer lint` finds, and `composer test` runs the
tests without coverage. Line coverage below 90% fails the run.

The smoke test installs the package into a clean project without dev
dependencies and runs it against a stand-in server, so it catches a file that
`.gitattributes` leaves out or a dependency that isn't declared.

## Layout

```text
register.php       fills the environment before the app runs, public
src/
  DopbaseSDK.php   the SDK itself
  *.php            option and result classes, public
  Errors/          error classes, public
  Stores/          CacheStore, FileStore and MemoryStore, public
  Testing/         TestDopbaseSDK and FakeServer, public
  Http/            requests to the runtime gate and checks on the response
  Internal/        options, env vars, injection and the encrypted copy
tests/             mirrors src, with Support/ for shared fakes
scripts/           the coverage limit and the smoke test
```

Classes marked `@internal` can change in any release. In `Http/`, only
`HttpRequest`, `HttpResponse` and `TransportError` are public, for people who
write a transport.

The SDK follows the [Node SDK](https://github.com/dophq/node-sdk): the same
server protocol, error codes, defaults and storage format. A change to how the
SDK behaves usually belongs in both.

`register.php` must not load `vendor/autoload.php`. Symfony's runtime starts the
app only when it loads that file first.

## Tests

Put a test next to the code it covers: `src/Internal/Vault.php` is tested in
`tests/Internal/VaultTest.php`. Use `ScriptedServer` for the server and
`ClockSDK` for the clock, not real sleeps. A new `ClockSDK` on the same store
stands for a new PHP-FPM request. A test should fail when the behaviour it names
breaks, so check that by breaking the code once before you commit the test.

## Changelog

Add a line to `CHANGELOG.md` under the next version for anything users would
notice. Follow the format of the entries already there.

## Releasing

Maintainers release from `main`:

1. Set `VERSION` in `src/DopbaseSDK.php`, and add a `## <version> - <date>`
   section to `CHANGELOG.md`.
2. Merge that to `main` and wait for CI to pass. Packagist publishes a tag as
   soon as it is pushed.
3. Tag the merge commit with the bare version and push the tag:

   ```bash
   git tag 0.2.0
   git push origin 0.2.0
   ```

`release.yml` then runs CI, checks that the tag matches `VERSION`, is on `main`
and has a changelog section, and opens a GitHub release with that section.

The first release needs a one-time setup: submit
`https://github.com/dophq/php-sdk` on
[Packagist](https://packagist.org/packages/submit) and let it install its GitHub
hook, so that it sees new tags.
