<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Backup\BackupCrypto;
use Inferno\Backup\BackupRestorer;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Override;
use RuntimeException;

/**
 * Restores a backup into the database in the configuration: an empty one,
 * or with --force one whose contents are replaced. Pointing the
 * configuration at another kind of database first moves the board there.
 */
#[AsCommand(
    name: 'restore',
    description: 'Restore a backup into the configured database (empty, or replaced with --force)',
    usage: 'restore <file> [--force]',
)]
final class RestoreCommand extends Command
{
    public function __construct(
        private readonly BackupRestorer $restorer,
        private readonly Connection $db,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $file = $input->argument(0);
        if ($file === null || !is_file($file)) {
            $output->error('Name the backup file to restore: restore <file>');
            return self::FAILURE;
        }
        $passphrase = null;
        if (BackupCrypto::isEncrypted($file)) {
            $passphrase = getenv('INFERNO_BACKUP_PASSPHRASE') ?: null;
            if ($passphrase === null && $input->isInteractive()) {
                $passphrase = $input->ask('Passphrase of the backup', secret: true);
            }
        }
        $force = $input->flag('force');
        if ($force && $input->isInteractive()
            && $input->ask("Everything in the {$this->db->driver()} database will be replaced by the backup. Type \"replace\" to go on") !== 'replace') {
            $output->line('Nothing was changed.');
            return self::FAILURE;
        }

        $output->title('Restoring');
        try {
            $result = $this->restorer->restore($file, $passphrase, $force, static function (string $what, int $count) use ($output): void {
                $output->line(sprintf('  %-32s %s', $what, number_format($count)));
            });
        } catch (RuntimeException $e) {
            $output->error($e->getMessage());
            return self::FAILURE;
        }
        foreach ($result['warnings'] as $warning) {
            $output->warning($warning);
        }
        if ($result['migrated'] !== []) {
            $output->line('Brought up to date: ' . implode(', ', $result['migrated']));
        }
        $output->success(sprintf('Restored %d tables with %s rows and %d files into %s. The search index was rebuilt.', $result['tables'], number_format($result['rows']), $result['files'], $this->db->driver()));
        return self::SUCCESS;
    }
}
