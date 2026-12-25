<?php

declare(strict_types=1);

/*
 * Loads the secrets into the environment before the app's own code runs.
 * Require it first in the entry file, or point auto_prepend_file at it. If the
 * secrets can't be loaded, the app doesn't start.
 *
 * It isn't in Composer's autoload.files on purpose: that would make a network
 * call in every script and test that loads vendor/autoload.php.
 */

(static function (): void {
    // Not Composer's autoloader: Symfony's autoload_runtime.php starts the app only when it is the
    // first to load vendor/autoload.php, and otherwise returns an empty page.
    if (!class_exists(Dopbase\DopbaseSDK::class)) {
        spl_autoload_register(static function (string $class): void {
            if (str_starts_with($class, 'Dopbase\\')) {
                $file = __DIR__ . '/src/' . strtr(substr($class, 8), '\\', '/') . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });
    }
    try {
        (new Dopbase\DopbaseSDK())->load(inject: true);
    } catch (Dopbase\Errors\DopbaseError $error) {
        if (\in_array(\PHP_SAPI, ['cli', 'phpdbg', 'embed'], true)) {
            file_put_contents('php://stderr', "[dopbase] {$error->getMessage()}\n");
        } else {
            error_log("[dopbase] {$error->getMessage()}");
            // exit() alone would send an empty 200.
            http_response_code(500);
        }

        exit(1);
    }
})();
