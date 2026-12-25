<?php

declare(strict_types=1);

namespace Dopbase\Internal;

/**
 * The process environment, `$_ENV` and `$_SERVER` as one. Which of them holds
 * a variable depends on the SAPI, php.ini and how it was set.
 *
 * @internal
 */
final class Env
{
    /**
     * What take() removed, so a later SDK in the same process (one the app
     * creates after register.php) still finds DOPBASE_TOKEN.
     *
     * @var array<string, \SensitiveParameterValue>
     */
    private static array $taken = [];

    /** An empty value counts as unset. */
    public static function read(string $name): ?string
    {
        foreach ([getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null] as $value) {
            if (\is_string($value) && $value !== '') {
                return $value;
            }
        }
        $taken = isset(self::$taken[$name]) ? self::$taken[$name]->getValue() : null;

        return \is_string($taken) ? $taken : null;
    }

    /** Removes a variable but keeps it for read(). With `$putenv`, child processes don't inherit it. */
    public static function take(string $name, bool $putenv): void
    {
        $value = self::read($name);
        if ($value !== null) {
            self::$taken[$name] = new \SensitiveParameterValue($value);
            self::remove($name, $putenv);
        }
    }

    public static function has(string $name): bool
    {
        if (self::isRequestHeader($name)) {
            return getenv($name, true) !== false || isset($_ENV[$name]);
        }

        return getenv($name) !== false || isset($_ENV[$name]) || isset($_SERVER[$name]);
    }

    public static function set(string $name, #[\SensitiveParameter] string $value, bool $putenv): void
    {
        if ($putenv && \function_exists('putenv')) {
            putenv("{$name}={$value}");
        }
        $_ENV[$name] = $value;
        if (!self::isRequestHeader($name)) {
            $_SERVER[$name] = $value;
        }
    }

    public static function remove(string $name, bool $putenv): void
    {
        // Hardened hosts list putenv in disable_functions, which makes calling it a fatal error.
        if ($putenv && \function_exists('putenv')) {
            putenv($name);
        }
        unset($_ENV[$name]);
        if (!self::isRequestHeader($name)) {
            unset($_SERVER[$name]);
        }
    }

    /**
     * In a web request `$_SERVER['HTTP_FOO']` is the client's `Foo:` header. A client must not be
     * able to stop a secret from being injected, and a secret must not pass for a header.
     */
    private static function isRequestHeader(string $name): bool
    {
        return str_starts_with($name, 'HTTP_');
    }
}
