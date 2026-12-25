<?php

declare(strict_types=1);

namespace Dopbase\Stores;

use Dopbase\Internal\Env;

/** One encrypted file per host and token, readable by the current user only. */
final class FileStore implements CacheStore
{
    public readonly string $directory;

    /**
     * @param string|null $directory `DOPBASE_CACHE_DIR` when null, or else a per-user folder in the
     *                               temp dir
     */
    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? self::defaultDirectory();
    }

    public function get(string $key): ?string
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        if (!self::io(static fn() => is_file($path) ? 1 : 0)) {
            return null;
        }
        $this->checkDirectory();

        return self::io(static fn() => file_get_contents($path));
    }

    public function set(string $key, string $value): void
    {
        $path = $this->path($key);
        // Another process may create it first, so only checkDirectory decides whether this worked.
        self::quietly(fn() => mkdir($this->directory, 0o700, true));
        $this->checkDirectory();
        // Write then rename, so a reader never sees half a file.
        $temp = \sprintf('%s.%d.%s.tmp', $path, getmypid(), bin2hex(random_bytes(6)));
        try {
            $file = self::io(static fn() => fopen($temp, 'xb'));
            try {
                self::io(static fn() => chmod($temp, 0o600));
                $written = self::io(static fn() => fwrite($file, $value));
            } finally {
                fclose($file);
            }
            if ($written !== \strlen($value)) {
                throw new \RuntimeException("Couldn't write all of {$temp}.");
            }
            self::io(static fn() => rename($temp, $path));
        } catch (\Throwable $error) {
            self::quietly(static fn() => unlink($temp));

            throw $error;
        }
    }

    /** mkdir's mode doesn't apply to a folder that already exists, so check who owns it. */
    private function checkDirectory(): void
    {
        clearstatcache(true, $this->directory);
        $info = self::io(fn() => lstat($this->directory));
        if (\PHP_OS_FAMILY === 'Windows') {
            return;
        }
        $isDirectory = ($info['mode'] & 0o170000) === 0o040000;
        if (!$isDirectory || $info['uid'] !== self::userId() || ($info['mode'] & 0o002) !== 0) {
            throw new \RuntimeException(
                "{$this->directory} must be a folder this user owns and others can't write to.",
            );
        }
    }

    private function path(string $key): string
    {
        if (preg_match('/\A[0-9a-f]+\z/', $key) !== 1) {
            throw new \InvalidArgumentException('Store keys must be hex.');
        }

        return $this->directory . \DIRECTORY_SEPARATOR . $key . '.bin';
    }

    private static function defaultDirectory(): string
    {
        $configured = Env::read('DOPBASE_CACHE_DIR');
        if ($configured !== null) {
            return $configured;
        }
        $user = \PHP_OS_FAMILY === 'Windows'
            ? preg_replace('/[^\w.-]/', '_', get_current_user())
            : self::userId();

        // The temp dir is shared, so another user could create a fixed name first.
        return rtrim(sys_get_temp_dir(), '/\\') . \DIRECTORY_SEPARATOR . "dopbase-{$user}";
    }

    /** The user this process runs as. getmyuid() is the owner of the script file, not that user. */
    private static function userId(): int
    {
        if (\function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        // ext-posix is a separate package on RHEL. A new file belongs to whoever made it.
        $probe = self::io(static fn() => tmpfile());

        return self::io(static fn() => fstat($probe))['uid'];
    }

    /** @param \Closure(): mixed $call */
    private static function quietly(\Closure $call): void
    {
        try {
            self::io($call);
        } catch (\RuntimeException) {
        }
    }

    /**
     * Runs a filesystem call and throws what PHP would only warn about, without
     * reaching the app's own error handler.
     *
     * @template T
     *
     * @param \Closure(): (T|false) $call
     *
     * @return T
     */
    private static function io(\Closure $call): mixed
    {
        $warning = 'unknown error';
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });
        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }
        if ($result === false) {
            throw new \RuntimeException($warning);
        }

        return $result;
    }
}
