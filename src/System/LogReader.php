<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Kernel\Paths;
use Inferno\Support\Value;

/**
 * Reads the newest warnings and errors from the board's log files
 * (storage/logs, one JSON line per entry), so administrators without access
 * to the server can see what went wrong.
 */
final readonly class LogReader
{
    /** Only the end of each file is read, however large it grew. */
    private const int TAIL_BYTES = 1_048_576;

    public function __construct(private Paths $paths)
    {
    }

    /**
     * Repeats of the same message are counted in the newest entry rather
     * than listed again.
     *
     * @return list<array{time: int, level: string, message: string, context: array<array-key, mixed>, count: int}> newest first
     */
    public function recent(int $limit = 25, int $days = 14): array
    {
        $files = glob($this->paths->storage('logs') . '/inferno-*.log') ?: [];
        rsort($files, SORT_STRING);
        $entries = [];
        foreach (array_slice($files, 0, $days) as $file) {
            foreach (array_reverse(self::tail($file)) as $line) {
                $record = json_decode($line, true);
                if (!is_array($record) || !in_array($record['level'] ?? null, ['warning', 'error', 'critical'], true)) {
                    continue;
                }
                $message = mb_substr(Value::string($record['message'] ?? null), 0, 2000);
                $key = $record['level'] . "\0" . $message;
                if (isset($entries[$key])) {
                    $entries[$key]['count']++;
                    continue;
                }
                if (count($entries) >= $limit) {
                    // Only repeats of the entries already listed are still counted.
                    continue;
                }
                $entries[$key] = [
                    'time' => (int) strtotime(Value::string($record['time'] ?? null)),
                    'level' => (string) $record['level'],
                    'message' => $message,
                    'context' => is_array($record['context'] ?? null) ? $record['context'] : [],
                    'count' => 1,
                ];
            }
        }
        return array_values($entries);
    }

    /**
     * @return list<string> the complete lines at the end of the file
     */
    private static function tail(string $file): array
    {
        $size = @filesize($file);
        $handle = $size ? @fopen($file, 'rb') : false;
        if ($handle === false) {
            return [];
        }
        $offset = max(0, $size - self::TAIL_BYTES);
        fseek($handle, $offset);
        $lines = explode("\n", (string) stream_get_contents($handle));
        fclose($handle);
        if ($offset > 0) {
            // The first line was cut off.
            array_shift($lines);
        }
        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }
}
