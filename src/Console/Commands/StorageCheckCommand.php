<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Kernel\Paths;
use Inferno\Storage\FileRemover;
use Inferno\Storage\FileStore;
use Inferno\Storage\StorageException;
use Inferno\Storage\Stores;
use Override;

/**
 * Writes, reads (whole and in part) and removes a small test file in each
 * of the stores config/storage.php names: the quickest way to find a wrong
 * key, a bucket the key may not write to, or a directory the web server's
 * user cannot write.
 */
#[AsCommand(
    name: 'storage:check',
    description: 'Check that files can be written, read and removed where the board keeps them',
    usage: 'storage:check',
)]
final class StorageCheckCommand extends Command
{
    public function __construct(
        private readonly Stores $stores,
        private readonly FileRemover $remover,
        private readonly Paths $paths,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $output->title('File storage: ' . ($this->stores->remote ? 'S3 bucket' : 'this server\'s disk'));
        if ($this->stores->problem !== '') {
            $output->error($this->stores->problem);
            $output->line('Fix the "storage" settings in ' . $this->paths->relative($this->paths->localConfig) . ' and run this again.');
            return self::FAILURE;
        }

        $stores = array_combine(FileRemover::STORES, array_map($this->stores->named(...), FileRemover::STORES));
        if ($this->stores->appearanceCopies !== null) {
            $stores['copies of the look'] = $this->stores->appearanceCopies;
        }
        $rows = [];
        $failed = 0;
        foreach ($stores as $name => $store) {
            [$problem, $milliseconds] = self::probe($store);
            $failed += $problem === null ? 0 : 1;
            $rows[] = [$name, $store->describe(), $problem ?? "OK ({$milliseconds} ms)"];
        }
        $output->table(['Store', 'Where', 'Result'], $rows);

        $waiting = $this->remover->waiting();
        if ($waiting > 0) {
            $output->warning("{$waiting} " . ($waiting === 1 ? 'file waits' : 'files wait') . ' to be removed; cron tries again on every run.');
        }
        if ($failed > 0) {
            $output->error($failed === 1 ? 'One store does not work.' : "{$failed} stores do not work.");
            return self::FAILURE;
        }
        $output->success('Files can be written, read and removed in every store.');
        return self::SUCCESS;
    }

    /**
     * @return array{string|null, int} what went wrong (null when all went well) and how long it took
     */
    private static function probe(FileStore $store): array
    {
        $key = 'inferno-check-' . bin2hex(random_bytes(8)) . '.txt';
        $contents = 'Inferno Forum storage check ' . bin2hex(random_bytes(16));
        $started = hrtime(true);
        try {
            $store->putContents($key, $contents, 'text/plain; charset=utf-8');
            try {
                if ($store->get($key) !== $contents) {
                    return ['The file read back is not the one written.', 0];
                }
                $stream = $store->open($key, 7, 5);
                $piece = is_resource($stream) ? stream_get_contents($stream, 5) : null;
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if ($piece !== substr($contents, 7, 5)) {
                    return ['Reading part of a file gave the wrong bytes.', 0];
                }
            } finally {
                $store->delete($key);
            }
            if ($store->exists($key)) {
                return ['A removed file is still there.', 0];
            }
        } catch (StorageException $e) {
            return [$e->getMessage(), 0];
        }
        return [null, (int) round((hrtime(true) - $started) / 1e6)];
    }
}
