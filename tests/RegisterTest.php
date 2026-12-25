<?php

declare(strict_types=1);

namespace Dopbase\Tests;

use Dopbase\Tests\Support\TcpServer;
use Dopbase\Tests\Support\TestCase;

/** Runs register.php the way an app does, in its own process. */
final class RegisterTest extends TestCase
{
    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function php(array $arguments, string $server): array
    {
        $env = [
            'DOPBASE_SERVER' => $server,
            'DOPBASE_TOKEN' => self::TOKEN,
            'DOPBASE_CACHE_DIR' => $this->folder(),
        ];
        $process = proc_open(
            [\PHP_BINARY, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + getenv(),
        );
        self::assertNotFalse($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    public function testAutoPrependFileFillsTheEnvironmentAndHidesTheToken(): void
    {
        $server = new TcpServer();
        $app = $this->folder() . '/app.php';
        file_put_contents($app, '<?php echo getenv("GREETING"), "|", getenv("DOPBASE_TOKEN") === false ? "hidden" : "visible";');
        try {
            $result = $this->php(
                ['-d', 'auto_prepend_file=' . \dirname(__DIR__) . '/register.php', $app],
                "http://127.0.0.1:{$server->port}",
            );
        } finally {
            $server->stop();
        }
        self::assertSame([0, 'hello|hidden', ''], $result);
    }

    /** Symfony's autoload_runtime.php doesn't run the app if something loaded autoload.php before it. */
    public function testLeavesComposersAutoloaderForTheAppToLoad(): void
    {
        $server = new TcpServer();
        $app = $this->folder() . '/app.php';
        $root = var_export(\dirname(__DIR__), true);
        file_put_contents($app, "<?php require {$root} . '/register.php';
            echo (require_once {$root} . '/vendor/autoload.php') === true ? 'loaded already' : 'app loads it';");
        try {
            $result = $this->php([$app], "http://127.0.0.1:{$server->port}");
        } finally {
            $server->stop();
        }
        self::assertSame([0, 'app loads it', ''], $result);
    }

    public function testStopsWithStatus1BeforeTheAppWhenSecretsCantLoad(): void
    {
        $app = $this->folder() . '/app.php';
        file_put_contents($app, '<?php require ' . var_export(\dirname(__DIR__) . '/register.php', true) . '; echo "app ran";');
        [$code, $out, $err] = $this->php([$app], 'ftp://nope');
        self::assertSame([1, ''], [$code, $out]);
        self::assertSame("[dopbase] DOPBASE_SERVER must use https://.\n", $err);
    }
}
