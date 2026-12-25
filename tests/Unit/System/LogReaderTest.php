<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\System;

use Inferno\Kernel\Paths;
use Inferno\Support\Logger;
use Inferno\System\LogReader;
use PHPUnit\Framework\TestCase;

final class LogReaderTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/inferno-logs-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/storage/logs', 0o777, true);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->base . '/storage/logs/*') ?: []);
        rmdir($this->base . '/storage/logs');
        rmdir($this->base . '/storage');
        rmdir($this->base);
    }

    public function testWarningsAndErrorsComeNewestFirstAcrossDays(): void
    {
        $this->write('2026-11-23', [['info', 'Routine'], ['error', 'Old failure']]);
        $this->write('2026-11-25', [['warning', 'First today'], ['debug', 'Noise'], ['critical', 'Second today']]);
        file_put_contents($this->base . '/storage/logs/inferno-2026-11-25.log', "not json\n", FILE_APPEND);

        $entries = new LogReader(new Paths($this->base))->recent();
        self::assertSame(['Second today', 'First today', 'Old failure'], array_column($entries, 'message'));
        self::assertSame(['critical', 'warning', 'error'], array_column($entries, 'level'));
        self::assertSame(strtotime('2026-11-25T11:00:00Z'), $entries[0]['time']);
        self::assertSame(['Second today'], array_column(new LogReader(new Paths($this->base))->recent(limit: 1), 'message'));
    }

    public function testRepeatsAreCountedOnce(): void
    {
        $this->write('2026-11-24', [['error', 'SMTP refused'], ['warning', 'Slow']]);
        $this->write('2026-11-25', [['error', 'SMTP refused'], ['error', 'SMTP refused']]);
        $entries = new LogReader(new Paths($this->base))->recent();
        self::assertSame(['SMTP refused', 'Slow'], array_column($entries, 'message'));
        self::assertSame([3, 1], array_column($entries, 'count'));
        self::assertSame(strtotime('2026-11-25T10:00:00Z'), $entries[0]['time'], 'The newest of the repeats.');
    }

    public function testDetailsOfExceptionsAreKept(): void
    {
        new Logger($this->base . '/storage/logs')->error('Sending failed', ['exception' => new \RuntimeException('Connection refused')]);
        $entry = new LogReader(new Paths($this->base))->recent()[0];
        self::assertSame('Sending failed', $entry['message']);
        self::assertSame([\RuntimeException::class, 'Connection refused'], [$entry['context']['exception']['class'], $entry['context']['exception']['message']]);
    }

    public function testOnlyTheEndOfAHugeFileIsRead(): void
    {
        $file = $this->base . '/storage/logs/inferno-2026-11-25.log';
        $line = json_encode(['time' => '2026-11-25T09:00:00Z', 'level' => 'error', 'channel' => 'app', 'message' => str_repeat('x', 1000)]) . "\n";
        file_put_contents($file, str_repeat($line, 2000));
        file_put_contents($file, json_encode(['time' => '2026-11-25T10:00:00Z', 'level' => 'error', 'channel' => 'app', 'message' => 'Latest']) . "\n", FILE_APPEND);

        $entries = new LogReader(new Paths($this->base))->recent();
        self::assertSame('Latest', $entries[0]['message']);
        self::assertSame(1000, mb_strlen($entries[1]['message']), 'No line is cut in half.');
        self::assertCount(2, $entries, 'Still whole lines only.');
        self::assertGreaterThan(900, $entries[1]['count']);
        self::assertLessThan(1000, $entries[1]['count'], 'About the last megabyte was read, not all two megabytes.');
    }

    /**
     * @param list<array{0: string, 1: string}> $lines level, message
     */
    private function write(string $day, array $lines): void
    {
        $content = '';
        foreach ($lines as $i => [$level, $message]) {
            $content .= json_encode(['time' => $day . 'T' . sprintf('%02d', 9 + $i) . ':00:00Z', 'level' => $level, 'channel' => 'app', 'message' => $message]) . "\n";
        }
        file_put_contents($this->base . '/storage/logs/inferno-' . $day . '.log', $content);
    }
}
