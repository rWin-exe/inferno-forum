<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

/**
 * Another process that has a file open for a moment, as one that answers a
 * request of its own does. Windows does not let the file be replaced
 * meanwhile.
 */
final class FileReader
{
    /**
     * Returns once the file is open.
     *
     * @return resource the process, for proc_close()
     */
    public static function open(string $file, int $milliseconds)
    {
        $code = '$file = fopen($argv[1], "rb"); echo "open"; usleep((int) $argv[2] * 1000);';
        $process = proc_open([PHP_BINARY, '-r', $code, '--', $file, (string) $milliseconds], [1 => ['pipe', 'w']], $pipes);
        if ($process === false || fread($pipes[1], 4) !== 'open') {
            throw new \RuntimeException("No process opened {$file}.");
        }
        return $process;
    }

    /**
     * The same, but nobody else can open the file meanwhile, as at the moment
     * Windows replaces it. Other systems have no such thing: there it is
     * open().
     *
     * @return resource the process, for proc_close()
     */
    public static function openAlone(string $file, int $milliseconds)
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return self::open($file, $milliseconds);
        }
        $path = str_replace("'", "''", $file);
        $code = "\$file = [IO.File]::Open('{$path}', 'Open', 'Read', 'None'); [Console]::Out.Write('open'); [Console]::Out.Flush(); [Threading.Thread]::Sleep({$milliseconds}); \$file.Close()";
        $program = (getenv('SystemRoot') ?: 'C:\Windows') . '\System32\WindowsPowerShell\v1.0\powershell.exe';
        $process = proc_open([$program, '-NoProfile', '-NonInteractive', '-Command', $code], [1 => ['pipe', 'w']], $pipes);
        if ($process === false || fread($pipes[1], 4) !== 'open') {
            throw new \RuntimeException("No process opened {$file}.");
        }
        return $process;
    }
}
