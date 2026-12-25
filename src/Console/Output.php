<?php

declare(strict_types=1);

namespace Inferno\Console;

final class Output
{
    /** @var resource where errors and warnings go */
    private readonly mixed $errors;

    /**
     * Errors and warnings go to the error output when everything else goes to
     * the standard output, so "bin/inferno cron > /dev/null" still reports them.
     *
     * @param resource $stream
     * @param resource|null $errors null: as described, and for any other stream the stream itself
     */
    public function __construct(private readonly mixed $stream = STDOUT, mixed $errors = null)
    {
        $this->errors = $errors ?? ($stream === STDOUT ? STDERR : $stream);
    }

    public function line(string $text = ''): void
    {
        fwrite($this->stream, $text . PHP_EOL);
    }

    public function info(string $text): void
    {
        $this->line($this->color('36', $text));
    }

    public function success(string $text): void
    {
        $this->line($this->color('32', '✔ ' . $text));
    }

    public function warning(string $text): void
    {
        fwrite($this->errors, $this->color('33', '! ' . $text, $this->errors) . PHP_EOL);
    }

    public function error(string $text): void
    {
        fwrite($this->errors, $this->color('31', '✘ ' . $text, $this->errors) . PHP_EOL);
    }

    public function title(string $text): void
    {
        $this->line();
        $this->line($this->color('1;38;5;208', $text));
        $this->line($this->color('2', str_repeat('─', mb_strlen($text))));
    }

    /**
     * @param list<string> $headers
     * @param list<list<string|int>> $rows
     */
    public function table(array $headers, array $rows): void
    {
        $widths = array_map(mb_strlen(...), $headers);
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strlen((string) $cell));
            }
        }
        $this->line($this->color('1', self::cells($headers, $widths)));
        foreach ($rows as $row) {
            $this->line(self::cells($row, $widths));
        }
    }

    /**
     * @param list<string|int> $cells
     * @param array<int, int> $widths
     */
    private static function cells(array $cells, array $widths): string
    {
        $padded = [];
        foreach ($cells as $i => $cell) {
            $padded[] = mb_str_pad((string) $cell, $widths[$i] ?? 0);
        }
        return implode('  ', $padded);
    }

    /**
     * @param resource|null $stream where the text goes, if not to the output's own stream: only a terminal gets colours
     */
    private function color(string $code, string $text, mixed $stream = null): string
    {
        return stream_isatty($stream ?? $this->stream) && getenv('NO_COLOR') === false ? "\033[{$code}m{$text}\033[0m" : $text;
    }
}
