<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

/** Runs fake-smtp-server.php, which takes one e-mail and remembers what was said to it. */
final class FakeSmtpServer
{
    /**
     * @return array{int, \Closure(): string} port and a function returning the transcript once the session ends
     */
    public static function start(): array
    {
        $transcriptFile = (string) tempnam(sys_get_temp_dir(), 'smtp');
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fake-smtp-server.php', $transcriptFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if ($process === false) {
            throw new \RuntimeException('The mail server did not start.');
        }
        $port = (int) trim((string) fgets($pipes[1]));
        if ($port <= 0) {
            throw new \RuntimeException('The mail server did not start: ' . stream_get_contents($pipes[2]));
        }

        $finish = static function () use ($process, $pipes, $transcriptFile): string {
            $deadline = microtime(true) + 5;
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(10_000);
            }
            proc_terminate($process);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $transcript = (string) file_get_contents($transcriptFile);
            unlink($transcriptFile);
            return $transcript;
        };
        return [$port, $finish];
    }
}
