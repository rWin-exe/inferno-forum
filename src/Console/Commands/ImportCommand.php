<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Import\Bbpress\BbpressImporter;
use Inferno\Import\Discourse\DiscourseImporter;
use Inferno\Import\Flarum\FlarumImporter;
use Inferno\Import\Fluxbb\FluxbbImporter;
use Inferno\Import\ImportException;
use Inferno\Import\ImportSource;
use Inferno\Import\ImportWriter;
use Inferno\Import\Importer;
use Inferno\Import\Invision\InvisionImporter;
use Inferno\Import\ModerationWriter;
use Inferno\Import\Mybb\MybbImporter;
use Inferno\Import\Nodebb\NodebbImporter;
use Inferno\Import\Phpbb\PhpbbImporter;
use Inferno\Import\Smf\SmfImporter;
use Inferno\Import\Vanilla\VanillaImporter;
use Inferno\Import\Vbulletin\VbulletinImporter;
use Inferno\Import\Woltlab\WoltlabImporter;
use Inferno\Import\Wpforo\WpforoImporter;
use Inferno\Import\Xenforo\XenforoImporter;
use Inferno\Kernel\Container;
use Override;

#[AsCommand(
    name: 'import',
    description: 'Import another forum (phpbb, mybb, smf, nodebb, flarum, discourse, vanilla, xenforo, fluxbb, punbb, bbpress, wpforo, invision, vbulletin, woltlab, burningboard) into this freshly installed board',
    usage: 'import phpbb|mybb|smf|nodebb|flarum|discourse|vanilla|xenforo|fluxbb|punbb|bbpress|wpforo|invision|vbulletin|woltlab|burningboard --db=mysql|pgsql|sqlite|redis|mongo-export [--db-host=… --db-port=… --db-name=… --db-user=… --db-pass=…] [--db-path=…] [--prefix=phpbb_|mybb_|smf_|GDN_|xf_|wp_|ibf_|wcf1_|bb1_] [--path=/old/board] [--yes]',
)]
final class ImportCommand extends Command
{
    /** @var array<string, class-string<Importer>> */
    private const array IMPORTERS = [
        'phpbb' => PhpbbImporter::class,
        'mybb' => MybbImporter::class,
        'smf' => SmfImporter::class,
        'nodebb' => NodebbImporter::class,
        'flarum' => FlarumImporter::class,
        'discourse' => DiscourseImporter::class,
        'vanilla' => VanillaImporter::class,
        'xenforo' => XenforoImporter::class,
        'fluxbb' => FluxbbImporter::class,
        'punbb' => FluxbbImporter::class,
        'bbpress' => BbpressImporter::class,
        'wpforo' => WpforoImporter::class,
        'invision' => InvisionImporter::class,
        'vbulletin' => VbulletinImporter::class,
        'woltlab' => WoltlabImporter::class,
        'burningboard' => WoltlabImporter::class,
    ];

    public function __construct(
        private readonly Container $container,
        private readonly Connection $db,
        private readonly ImportWriter $writer,
        private readonly ModerationWriter $moderation,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $key = strtolower((string) $input->argument(0, ''));
        $class = self::IMPORTERS[$key] ?? null;
        if ($class === null) {
            $output->error('Name the forum software to import: ' . implode(', ', array_keys(self::IMPORTERS)) . '.');
            return self::FAILURE;
        }
        $output->title('Import from ' . $class::title());

        $engines = $class::databases();
        $driver = $input->option('db') ?? $input->ask('Database of the old board (' . implode(', ', $engines) . ')', $engines[0]);
        $database = !in_array($driver, $engines, true) ? null : match ($driver) {
            'sqlite' => ['driver' => 'sqlite', 'database' => $input->option('db-path') ?? $input->ask('SQLite database file')],
            'mongo-export' => ['driver' => 'mongo-export', 'file' => $input->option('db-path') ?? $input->ask('File written by mongoexport (the "objects" collection)')],
            'redis' => [
                'driver' => 'redis',
                'host' => $input->option('db-host') ?? $input->ask('Host (or socket path)', '127.0.0.1'),
                'port' => (int) ($input->option('db-port') ?? $input->ask('Port', '6379')),
                'database' => (int) ($input->option('db-name') ?? $input->ask('Database number', '0')),
                'username' => $input->option('db-user') ?? '',
                'password' => $input->option('db-pass') ?? $input->ask('Password (empty for none)', '', secret: true),
            ],
            default => [
                'driver' => $driver,
                'host' => $input->option('db-host') ?? $input->ask('Host', '127.0.0.1'),
                'port' => (int) ($input->option('db-port') ?? $input->ask('Port', $driver === 'mysql' ? '3306' : '5432')),
                'database' => $input->option('db-name') ?? $input->ask('Database name'),
                'username' => $input->option('db-user') ?? $input->ask('User name'),
                'password' => $input->option('db-pass') ?? $input->ask('Password', '', secret: true),
            ],
        };
        if ($database === null) {
            $output->error("{$class::title()} cannot be read from \"{$driver}\"; use " . implode(', ', $engines) . '.');
            return self::FAILURE;
        }
        $source = new ImportSource(
            $database,
            $input->option('prefix') ?? $class::defaultPrefix(),
            rtrim($input->option('path') ?? '', '/'),
        );
        if ($source->path !== '' && !is_dir($source->path)) {
            $output->error("The old board's directory {$source->path} does not exist.");
            return self::FAILURE;
        }

        if (!$input->flag('yes') && strtolower($input->ask('Members, forums and posts will be written into this board. Continue? (yes/no)', 'no')) !== 'yes') {
            $output->line('Nothing was imported.');
            return self::FAILURE;
        }

        try {
            $report = $this->container->get($class)->run($source, $this->writer, $this->moderation, $this->db, $output);
        } catch (ImportException $e) {
            $output->error($e->getMessage());
            return self::FAILURE;
        }

        $output->success('Import complete.');
        foreach ($report->counts as $what => $count) {
            $output->line(sprintf('  %-40s %d', ucfirst($what), $count));
        }
        foreach ($report->notes as $note) {
            $output->info('  ' . $note);
        }
        if ($report->warnings !== []) {
            // Part of the report, so it stays with its list when the output goes to a file.
            $output->info(count($report->warnings) === 1 ? '1 thing to look at:' : count($report->warnings) . ' things to look at:');
            foreach (array_slice($report->warnings, 0, 50) as $warning) {
                $output->line('  - ' . $warning);
            }
            if (count($report->warnings) > 50) {
                $output->line('  … and ' . (count($report->warnings) - 50) . ' more of the same kind.');
            }
        }
        return self::SUCCESS;
    }
}
