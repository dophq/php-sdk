<?php

declare(strict_types=1);

namespace Dopbase\Tests\Support;

use Dopbase\Internal\Env;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    public const TOKEN = 'dbs_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var array<string, string> */
    private array $processEnv;

    /** @var array<mixed> */
    private array $superglobals;
    private string $previousLog;
    private string $log;

    /** @var list<string> */
    private array $folders = [];

    protected function setUp(): void
    {
        $this->processEnv = getenv();
        $this->superglobals = [$_ENV, $_SERVER];
        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $name) {
            if (str_starts_with((string) $name, 'DOPBASE_') || $name === 'DEBUG') {
                self::setEnv((string) $name, null);
            }
        }
        (new \ReflectionProperty(Env::class, 'taken'))->setValue(null, []);
        $this->log = $this->folder() . '/error.log';
        $this->previousLog = (string) ini_set('error_log', $this->log);
        ClockSDK::$now = 1_800_000_000.0;
        ClockSDK::$pauses = [];
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog);
        foreach (array_keys(array_diff_key(getenv(), $this->processEnv)) as $name) {
            putenv((string) $name);
        }
        foreach ($this->processEnv as $name => $value) {
            putenv("{$name}={$value}");
        }
        [$_ENV, $_SERVER] = $this->superglobals;
        foreach ($this->folders as $folder) {
            self::delete($folder);
        }
    }

    protected static function setEnv(string $name, ?string $value): void
    {
        putenv($value === null ? $name : "{$name}={$value}");
        unset($_ENV[$name], $_SERVER[$name]);
    }

    /** What the default logger wrote. */
    protected function logged(): string
    {
        return is_file($this->log) ? (string) file_get_contents($this->log) : '';
    }

    /** A new folder, deleted after the test. */
    protected function folder(): string
    {
        $folder = sys_get_temp_dir() . '/dopbase-test-' . bin2hex(random_bytes(6));
        mkdir($folder, 0o700);

        return $this->folders[] = $folder;
    }

    /**
     * @template E of \Throwable
     *
     * @param class-string<E> $class
     *
     * @return E
     */
    protected static function thrown(string $class, callable $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error, "{$error->getMessage()}\n{$error->getTraceAsString()}");

            return $error;
        }
        self::fail("Expected {$class}, but nothing was thrown.");
    }

    private static function delete(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::delete("{$path}/{$name}");
            }
            rmdir($path);
        } elseif (is_link($path) || is_file($path)) {
            unlink($path);
        }
    }
}
