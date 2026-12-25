<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

/** PHP's built-in web server on a free port of this machine, for the files of a directory. */
final class LocalWebServer
{
    /** @var resource */
    private $process;
    public readonly int $port;

    public function __construct(string $directory)
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new \RuntimeException('No free port.');
        }
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", '-t', $directory],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($process === false) {
            throw new \RuntimeException('The web server did not start.');
        }
        $this->process = $process;
        $deadline = microtime(true) + 5;
        while (@fsockopen('127.0.0.1', $this->port) === false) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('The web server did not answer.');
            }
            usleep(20_000);
        }
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
