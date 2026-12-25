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
        if ($secret) {
            shell_exec('stty -echo 2>/dev/null');
        }
        $answer = trim((string) fgets(STDIN));
        if ($secret) {
            shell_exec('stty echo 2>/dev/null');
            fwrite(STDOUT, PHP_EOL);
        }
        return $answer === '' ? ($default ?? '') : $answer;
    }
}
