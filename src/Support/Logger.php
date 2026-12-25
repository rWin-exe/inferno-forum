<?php

declare(strict_types=1);

namespace Inferno\Support;

use Stringable;
use Throwable;

/**
 * Structured JSON-lines logger, one file per day.
 */
final class Logger
{
    public function __construct(
        private readonly string $directory,
        private readonly LogLevel $threshold = LogLevel::Debug,
        private readonly string $channel = 'app',
    ) {
    }

    /** @param array<string, mixed> $context */
    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Debug, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Info, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Warning, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Error, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::Critical, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(LogLevel $level, string|Stringable $message, array $context = []): void
    {
        if ($level->value < $this->threshold->value) {
            return;
        }

        $record = [
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => strtolower($level->name),
            'channel' => $this->channel,
            'message' => (string) $message,
        ];
        if ($context !== []) {
            $record['context'] = array_map(self::normalize(...), $context);
        }

        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0o775, true);
        }
        @file_put_contents($this->directory . '/inferno-' . gmdate('Y-m-d') . '.log', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    private static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Throwable => [
                'class' => $value::class,
                'message' => $value->getMessage(),
                'file' => $value->getFile() . ':' . $value->getLine(),
                'trace' => array_slice(explode("\n", $value->getTraceAsString()), 0, 15),
            ],
            $value instanceof Stringable => (string) $value,
            is_object($value) => $value::class,
            default => $value,
        };
    }
}
