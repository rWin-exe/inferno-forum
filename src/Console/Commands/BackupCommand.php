<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Backup\BackupWriter;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Paths;
use Override;

/**
 * Writes a backup of the database and the files into one ZIP, optionally
 * encrypted with a passphrase (from INFERNO_BACKUP_PASSPHRASE, or asked for).
 * With --dir and --keep it names the file by date and keeps the newest few,
 * for a daily cron job.
 */
#[AsCommand(
    name: 'backup',
    description: 'Back up the database and the files into one ZIP that restores into any supported database',
    usage: 'backup [--output=FILE | --dir=DIR [--keep=N]] [--without-files] [--encrypt]',
)]
final class BackupCommand extends Command
{
    public function __construct(
        private readonly BackupWriter $writer,
        private readonly Paths $paths,
        private readonly Clock $clock,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $passphrase = null;
        if ($input->flag('encrypt')) {
            $passphrase = getenv('INFERNO_BACKUP_PASSPHRASE') ?: null;
            if ($passphrase === null && $input->isInteractive()) {
                $passphrase = $input->ask('Passphrase', secret: true);
                if ($passphrase !== $input->ask('The passphrase again', secret: true)) {
                    $output->error('The two passphrases differ.');
                    return self::FAILURE;
                }
            }
            if ($passphrase === null || strlen($passphrase) < 12) {
                $output->error('An encrypted backup needs a passphrase of at least 12 characters, in INFERNO_BACKUP_PASSPHRASE or typed in.');
                return self::FAILURE;
            }
        }

        $dir = $input->option('dir');
        $name = 'inferno-backup-' . gmdate('Y-m-d-His', $this->clock->timestamp()) . ($passphrase !== null ? '.zip.enc' : '.zip');
        $target = $input->option('output') ?? ($dir !== null ? rtrim($dir, '/') . '/' . $name : $this->paths->storage('backups/' . $name));
        $directory = dirname($target);
        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            $output->error("{$directory} cannot be created.");
            return self::FAILURE;
        }

        $output->title('Backing up');
        $summary = $this->writer->write($target, !$input->flag('without-files'), $passphrase, static function (string $what, int $count) use ($output): void {
            $output->line(sprintf('  %-32s %s', $what, number_format($count)));
        });
        @chmod($target, 0o600);
        $output->success(sprintf(
            'Wrote %s: %d tables, %s rows, %d files%s (%s MB).',
            $target,
            $summary['tables'],
            number_format($summary['rows']),
            $summary['files'],
            $summary['missing'] > 0 ? " ({$summary['missing']} not found in storage)" : '',
            number_format($summary['bytes'] / 1048576, 1),
        ));

        // Keep the newest few backups in the directory, for a daily cron job.
        $keep = (int) ($input->option('keep') ?? '0');
        if ($dir !== null && $keep > 0) {
            $files = glob(rtrim($dir, '/') . '/inferno-backup-*.zip*') ?: [];
            $complete = array_filter($files, static fn (string $file): bool => preg_match('/\.zip(?:\.enc)?$/', $file) === 1);
            rsort($complete, SORT_STRING);
            foreach (array_slice($complete, $keep) as $file) {
                if (is_file($file) && unlink($file)) {
                    $output->line('Removed the older backup ' . basename($file) . '.');
                }
            }
            // What a backup that was killed left there; a newer one may still be at work on it.
            foreach (array_diff($files, $complete) as $file) {
                if (str_ends_with($file, '.part') && filemtime($file) < $this->clock->timestamp() - 86_400 && unlink($file)) {
                    $output->line('Removed the unfinished backup ' . basename($file) . '.');
                }
            }
        }
        return self::SUCCESS;
    }
}
