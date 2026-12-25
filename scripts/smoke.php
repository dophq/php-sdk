<?php

declare(strict_types=1);

/*
 * Installs the package into a clean project and runs it against a stand-in Dopbase server.
 *
 *   composer smoke
 *
 * The project gets the files Composer would download and the declared dependencies only, so a file
 * left out by .gitattributes or a missing dependency fails here even when the test suite, which
 * runs from the source tree, passes.
 */

use Dopbase\Tests\Support\TcpServer;

$root = dirname(__DIR__);
require $root . '/tests/Support/TcpServer.php';

$checks = [
    'installs without dev dependencies or tests' => <<<'PHP'
        $packages = array_map('basename', glob('vendor/*', GLOB_ONLYDIR));
        check($packages === ['composer', 'dopbase'], $packages);
        check(!is_dir('vendor/dopbase/sdk/tests'), 'tests are in the package');
        PHP,
    'loads, injects and hides the token' => <<<'PHP'
        $env = (new Dopbase\DopbaseSDK())->load(inject: true);
        check($env->get('GREETING') === 'hello' && getenv('GREETING') === 'hello', $env->getAll());
        check(getenv('DOPBASE_TOKEN') === false, 'DOPBASE_TOKEN is still set');
        check($env->snapshot()->source === 'live', $env->snapshot());
        check(str_contains(print_r($env, true), 'dbs_***'), $env);
        PHP,
    'register.php fills the environment' => <<<'PHP'
        require 'vendor/dopbase/sdk/register.php';
        check(getenv('GREETING') === 'hello', getenv('GREETING'));
        PHP,
    'falls back to the encrypted copy while the server is down' => <<<'PHP'
        $env = (new Dopbase\DopbaseSDK(ttl: 0, retries: 0))->load();
        $info = $env->snapshot();
        check($env->get('GREETING') === 'hello' && $info->source === 'store' && $info->stale, $info);
        PHP,
    'serves the testing classes without a server' => <<<'PHP'
        $env = (new Dopbase\Testing\TestDopbaseSDK(['FLAG' => 'off']))->load();
        $env->set(['FLAG' => 'on']);
        check($env->get('FLAG') === 'on', $env->getAll());
        PHP,
];

/**
 * @param list<string> $command
 * @param array<string, string> $env
 */
function run(array $command, string $folder, array $env = []): void
{
    $process = proc_open($command, [], $pipes, $folder, $env + getenv());
    if ($process === false || proc_close($process) !== 0) {
        throw new RuntimeException('Failed: ' . implode(' ', array_slice($command, 0, 4)));
    }
}

function delete(string $folder): void
{
    foreach (array_diff((array) scandir($folder), ['.', '..']) as $name) {
        $path = "{$folder}/{$name}";
        is_dir($path) && !is_link($path) ? delete($path) : unlink($path);
    }
    rmdir($folder);
}

// `composer smoke` sets this. Run directly, it needs the path of composer.phar.
$composer = getenv('COMPOSER_BINARY');
if ($composer === false) {
    fwrite(STDERR, "Run this with: composer smoke\n");

    exit(2);
}

$work = sys_get_temp_dir() . '/dopbase-smoke-' . bin2hex(random_bytes(6));
mkdir("{$work}/app", 0o700, true);
$server = new TcpServer();
$failed = 0;
try {
    run([PHP_BINARY, $composer, 'archive', '--quiet', '--format=zip', "--dir={$work}", '--file=package'], $root);
    (new PharData("{$work}/package.zip"))->extractTo("{$work}/package");
    file_put_contents("{$work}/app/composer.json", json_encode([
        'repositories' => [[
            'type' => 'path',
            'url' => "{$work}/package",
            'options' => ['symlink' => false, 'versions' => ['dopbase/sdk' => '0.0.0']],
        ]],
        'require' => ['dopbase/sdk' => '0.0.0'],
    ], JSON_THROW_ON_ERROR));
    run([PHP_BINARY, $composer, 'install', '--quiet', '--no-dev', '--no-interaction'], "{$work}/app");

    foreach ($checks as $name => $code) {
        if (str_contains($name, 'server is down')) {
            $server->stop();
        }
        file_put_contents("{$work}/app/check.php", <<<PHP
            <?php
            require 'vendor/autoload.php';
            function check(bool \$ok, mixed \$seen): void
            {
                if (!\$ok) {
                    fwrite(STDERR, print_r(\$seen, true) . "\\n");
                    exit(1);
                }
            }
            {$code}
            PHP);
        try {
            run([PHP_BINARY, 'check.php'], "{$work}/app", [
                'DOPBASE_SERVER' => "http://127.0.0.1:{$server->port}",
                'DOPBASE_TOKEN' => 'dbs_' . str_repeat('s', 43),
                'DOPBASE_CACHE_DIR' => "{$work}/cache",
            ]);
            echo "ok    {$name}\n";
        } catch (RuntimeException) {
            echo "FAIL  {$name}\n";
            ++$failed;
        }
    }
} finally {
    delete($work);
}

exit($failed === 0 ? 0 : 1);
