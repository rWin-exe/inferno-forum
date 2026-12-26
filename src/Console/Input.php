<?php

declare(strict_types=1);

namespace Inferno\Console;

/**
 * Parsed command line: positional arguments and --options (--name=value,
 * --name value, --flag). Interactive prompts read from STDIN.
 */
final class Input
{
    /** @var list<string> */
    public private(set) array $arguments = [];
    /** @var array<string, string|true> */
    public private(set) array $options = [];

    /**
     * @param list<string> $argv arguments after the command name
     */
    public function __construct(array $argv, private readonly bool $interactive = true)
    {
        for ($i = 0, $count = count($argv); $i < $count; $i++) {
            $arg = $argv[$i];
            if (str_starts_with($arg, '--')) {
                $option = substr($arg, 2);
                if (str_contains($option, '=')) {
                    [$name, $value] = explode('=', $option, 2);
                    $this->options[$name] = $value;
                } elseif (isset($argv[$i + 1]) && !str_starts_with($argv[$i + 1], '--') && !in_array($option, ['force', 'quiet', 'no-interaction', 'demo', 'fresh', 'yes'], true)) {
                    $this->options[$option] = $argv[++$i];
                } else {
                    $this->options[$option] = true;
                }
            } else {
                $this->arguments[] = $arg;
            }
        }
    }

    public function argument(int $index, ?string $default = null): ?string
    {
        return $this->arguments[$index] ?? $default;
    }

    public function option(string $name, ?string $default = null): ?string
    {
        $value = $this->options[$name] ?? null;
        return is_string($value) ? $value : $default;
    }

    public function flag(string $name): bool
    {
        return isset($this->options[$name]);
    }

    public function isInteractive(): bool
    {
        return $this->interactive && !$this->flag('no-interaction') && stream_isatty(STDIN);
    }

    public function ask(string $question, ?string $default = null, bool $secret = false): string
    {
        if (!$this->isInteractive()) {
            return $default ?? '';
        }
        fwrite(STDOUT, $question . ($default !== null && !$secret ? " [{$default}]" : '') . ': ');
        $answer = trim($secret ? self::readHidden() : (string) fgets(STDIN));
        return $answer === '' ? ($default ?? '') : $answer;
    }

    /** Reads a line without showing it. */
    private static function readHidden(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $line = self::readWithPowerShell();
            if ($line === null) {
                fwrite(STDERR, PHP_EOL . 'This console cannot hide what you type. Your input will be visible: ');
                $line = (string) fgets(STDIN);
            }
            return $line;
        }
        shell_exec('stty -echo 2>/dev/null');
        $line = (string) fgets(STDIN);
        shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
        return $line;
    }

    /**
     * Windows has no stty, and PHP no other way to hide what is typed there.
     * PowerShell, a part of Windows, reads a line and shows asterisks.
     *
     * @return string|null null when it could not
     */
    private static function readWithPowerShell(): ?string
    {
        // By its full path: Windows would look in the current directory first.
        $program = (getenv('SystemRoot') ?: 'C:\Windows') . '\System32\WindowsPowerShell\v1.0\powershell.exe';
        if (!is_file($program)) {
            return null;
        }
        // The line comes back as bytes: text would be converted to the console's character set.
        $script = <<<'POWERSHELL'
            $ErrorActionPreference = 'Stop'
            $line = Read-Host -AsSecureString
            $bytes = [Text.Encoding]::UTF8.GetBytes([Net.NetworkCredential]::new('', $line).Password)
            [Console]::OpenStandardOutput().Write($bytes, 0, $bytes.Length)
            POWERSHELL;
        $process = @proc_open([$program, '-NoLogo', '-NoProfile', '-Command', $script], [STDIN, ['pipe', 'w'], ['file', 'NUL', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $line = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($process) === 0 && $line !== false ? $line : null;
    }
}
