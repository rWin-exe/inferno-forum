<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Kernel\Paths;
use Override;

#[AsCommand(name: 'serve', description: 'Run the PHP development server (--host=127.0.0.1 --port=8080 --workers=4)')]
final class ServeCommand extends Command
{
    public function __construct(private readonly Paths $paths)
    {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $host = $input->option('host') ?? '127.0.0.1';
        $port = (int) ($input->option('port') ?? '8080');
        $workers = clamp((int) ($input->option('workers') ?? '4'), 1, 32);

        $output->info("Inferno Forum development server on http://{$host}:{$port} ({$workers} workers). Press Ctrl+C to stop.");
        $process = proc_open(
            [PHP_BINARY, '-S', "{$host}:{$port}", '-t', $this->paths->public(), $this->paths->public('index.php')],
            [STDIN, STDOUT, STDERR],
            $pipes,
            null,
            [...getenv(), 'PHP_CLI_SERVER_WORKERS' => (string) $workers],
        );
        return is_resource($process) ? proc_close($process) : self::FAILURE;
    }
}
