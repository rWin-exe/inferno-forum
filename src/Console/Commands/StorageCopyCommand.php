<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Kernel\Config;
use Inferno\Kernel\Paths;
use Inferno\Storage\StorageCopier;
use Inferno\Storage\StorageException;
use Inferno\Storage\Stores;
use Inferno\Support\Value;
use Override;

/**
 * Moves a board's files into the S3 bucket named in its settings (or, with
 * --to-local, back onto this server's disk). Only what the other side lacks
 * is copied and nothing is removed, so it is safe to run again: once
 * before switching the driver, and once after, for what was uploaded in
 * between.
 */
#[AsCommand(
    name: 'storage:copy',
    description: 'Copy attachments, avatars and the files of the board\'s look into the S3 bucket, or back with --to-local',
    usage: 'storage:copy [--to-local] [--dry-run]',
)]
final class StorageCopyCommand extends Command
{
    /** How many files that could not be copied are named before the rest are only counted. */
    private const int LISTED = 20;

    public function __construct(
        private readonly StorageCopier $copier,
        private readonly Config $config,
        private readonly Paths $paths,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        try {
            $bucket = Stores::s3($this->config->map('storage.s3'), $this->paths);
        } catch (StorageException $e) {
            $output->error('The bucket is not set up: ' . $e->getMessage());
            $output->line('Put its settings under "storage" => ["s3" => [...]] in ' . $this->paths->relative($this->paths->localConfig) . ' (see docs/DEPLOYMENT.md).');
            return self::FAILURE;
        }
        $disk = Stores::local($this->paths);
        $toLocal = $input->flag('to-local');
        $dryRun = $input->flag('dry-run');
        [$from, $to] = $toLocal ? [$bucket, $disk] : [$disk, $bucket];

        $output->title($dryRun ? 'What would be copied' : 'Copying files');
        $output->line('From: ' . ($toLocal ? $bucket->s3?->address() : 'this server (storage/attachments, public/data)'));
        $output->line('To:   ' . ($toLocal ? 'this server (storage/attachments, public/data)' : $bucket->s3?->address()));
        $output->line();

        $listed = [];
        $checked = 0;
        $counts = $this->copier->copy($from, $to, $dryRun, static function (string $store, string $key, string $outcome, string $error) use ($output, &$listed, &$checked): void {
            $checked++;
            if (($outcome === 'missing' || $outcome === 'failed') && count($listed) < self::LISTED) {
                $listed[] = "{$store}/{$key}: " . ($outcome === 'missing' ? 'not found where it is copied from' : $error);
            }
            if ($checked % 500 === 0) {
                $output->line("{$checked} files so far …");
            }
        });

        $output->table(
            [$dryRun ? 'To copy' : 'Copied', 'Already there', 'Not found', 'Failed'],
            [[$counts['copied'], $counts['present'], $counts['missing'], $counts['failed']]],
        );
        foreach ($listed as $line) {
            $output->line('  ' . $line);
        }
        $unlisted = $counts['missing'] + $counts['failed'] - count($listed);
        if ($unlisted > 0) {
            $output->line("  … and {$unlisted} more.");
        }
        if ($counts['missing'] > 0) {
            $output->warning('Files the database names but that were not found had gone missing before; they stay missing on the other side too.');
        }
        if ($counts['failed'] > 0) {
            $output->error('Some files could not be copied. Run the command again: it continues with what is still missing.');
            return self::FAILURE;
        }
        if ($dryRun) {
            $output->success('Nothing was copied (--dry-run).');
            return self::SUCCESS;
        }
        $output->success('Done. Nothing was removed on either side.');
        $driver = $toLocal ? 'local' : 's3';
        if (Value::string($this->config->get('storage.driver', 'local')) !== $driver) {
            $output->line("Next: set \"driver\" => \"{$driver}\" under \"storage\" in {$this->paths->relative($this->paths->localConfig)} on every web server, then run this command once more to copy what was uploaded in the meantime.");
        }
        return self::SUCCESS;
    }
}
