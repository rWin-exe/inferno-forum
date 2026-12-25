<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Console;

use Inferno\Console\Output;
use PHPUnit\Framework\TestCase;

final class OutputTest extends TestCase
{
    /** What "bin/inferno cron > /dev/null" is about: only what went wrong is left. */
    public function testErrorsAndWarningsGoToTheErrorOutput(): void
    {
        $script = 'require $argv[1]; $o = new Inferno\Console\Output();'
            . '$o->line("a line"); $o->success("done"); $o->info("a note"); $o->warning("careful"); $o->error("broken");';
        $process = proc_open([PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 3) . '/src/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("a line\n✔ done\na note\n", stream_get_contents($pipes[1]));
        self::assertSame("! careful\n✘ broken\n", stream_get_contents($pipes[2]));
        self::assertSame(0, proc_close($process));
    }

    public function testAnyOtherStreamGetsEverything(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $output = new Output($stream);
        $output->line('a line');
        $output->error('broken');
        rewind($stream);
        self::assertSame("a line\n✘ broken\n", stream_get_contents($stream));
    }
}
