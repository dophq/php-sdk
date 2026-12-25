<?php

declare(strict_types=1);

namespace Dopbase\Tests\Support;

/** Runs tcp-server.php in its own process. */
final class TcpServer
{
    public readonly int $port;

    /** @var resource */
    private $process;

    public function __construct(?string $certificate = null)
    {
        $command = [\PHP_BINARY, __DIR__ . '/tcp-server.php', ...($certificate === null ? [] : [$certificate])];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new \RuntimeException("Couldn't start tcp-server.php.");
        }
        $this->process = $process;
        $this->port = (int) fgets($pipes[1]);
    }

    public function url(string $path, string $scheme = 'http'): string
    {
        return "{$scheme}://127.0.0.1:{$this->port}{$path}";
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
