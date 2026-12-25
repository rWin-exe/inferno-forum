<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\Translator;
use Inferno\Install\EnvironmentSettings;
use Inferno\Install\Installer;
use Inferno\Install\ServerToken;
use Inferno\Kernel\Application;
use Inferno\Kernel\Paths;
use Inferno\Support\PhpFile;
use Inferno\Support\TimeZones;
use Inferno\Support\Value;
use Override;

#[AsCommand(
    name: 'install',
    description: 'Create the configuration, database schema and first administrator',
    usage: 'install --db=sqlite|mysql|pgsql [--db-path=…] [--db-host=… --db-port=… --db-name=… --db-user=… --db-pass=…] --url=… --title=… [--language=en] [--timezone=UTC] --admin=… --email=… --password=… [--env=production]',
)]
final class InstallCommand extends Command
{
    public function __construct(private readonly Paths $paths, private readonly ServerToken $token, private readonly EnvironmentSettings $environment)
    {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $output->title('Inferno Forum installer');
        $localConfig = $this->paths->localConfig;
        $file = $this->paths->relative($localConfig);
        if (is_file($localConfig) && !$input->flag('force')) {
            $output->error("{$file} already exists. Use --force to reinstall (existing data is kept; the installer refuses to run on a populated database).");
            return self::FAILURE;
        }

        // Checked first: failing to save the configuration after installing would leave a board without one.
        if (!self::writable(dirname($localConfig))) {
            $directory = $this->paths->relative(dirname($localConfig));
            $output->error("This user cannot write to {$directory}/, where the installer saves {$file}. Make the directory writable for the installation (see docs/DEPLOYMENT.md) and try again.");
            return self::FAILURE;
        }

        // The environment wins over the settings file: the board would look somewhere else than where this installs.
        foreach (['INFERNO_DB_' => ['db', 'db-path', 'db-host', 'db-port', 'db-name', 'db-user', 'db-pass'], 'INFERNO_URL' => ['url']] as $prefix => $options) {
            $names = implode(', ', $this->environment->names($prefix));
            $given = array_filter($options, static fn (string $option): bool => $input->option($option) !== null);
            if ($names !== '' && $given !== []) {
                $output->error('The environment settles this already (' . $names . '). Leave out --' . implode(', --', $given) . ', or unset the variables.');
                return self::FAILURE;
            }
        }

        $fromEnvironment = $this->environment->database();
        $driver = $fromEnvironment === null
            ? $input->option('db') ?? $input->ask('Database engine (sqlite, mysql, pgsql)', 'sqlite')
            : Value::string($fromEnvironment['driver'] ?? null);
        $database = $fromEnvironment ?? match ($driver) {
            'sqlite' => ['driver' => 'sqlite', 'database' => $input->option('db-path') ?? $input->ask('SQLite database file', $this->paths->storage('inferno.sqlite'))],
            'mysql', 'pgsql' => [
                'driver' => $driver,
                'host' => $input->option('db-host') ?? $input->ask('Host', '127.0.0.1'),
                'port' => (int) ($input->option('db-port') ?? $input->ask('Port', $driver === 'mysql' ? '3306' : '5432')),
                'database' => $input->option('db-name') ?? $input->ask('Database name', 'inferno'),
                'username' => $input->option('db-user') ?? $input->ask('Username', 'inferno'),
                'password' => $input->option('db-pass') ?? $input->ask('Password', '', secret: true),
                // A PostgreSQL connection with SCRAM authentication costs ~15 ms to open;
                // reusing it per PHP-FPM worker cut page times 2.5-3x in our benchmark.
                'persistent' => $driver === 'pgsql',
            ],
            default => null,
        };
        if ($database === null) {
            $output->error("Unsupported database engine \"{$driver}\".");
            return self::FAILURE;
        }

        try {
            // A relative SQLite path belongs to the installation directory, wherever this command runs.
            Connection::fromConfig($driver === 'sqlite' ? [...$database, 'database' => $this->paths->absolute(Value::string($database['database'] ?? null))] : $database)->scalar('SELECT 1');
        } catch (\Throwable $e) {
            $output->error('Could not connect to the database: ' . $e->getMessage());
            return self::FAILURE;
        }
        $output->success('Database connection works' . ($fromEnvironment === null ? '' : ' (' . $driver . ', named by ' . implode(', ', $this->environment->names('INFERNO_DB_')) . ')'));

        $url = $this->environment->url() ?? rtrim($input->option('url') ?? $input->ask('Public URL of the board', 'http://localhost:8080'), '/');
        $config = $this->environment->remaining($input->option('env') ?? 'production', $url, $database);

        $title = $input->option('title') ?? $input->ask('Board title', 'Inferno Forum');
        $language = $input->option('language') ?? $input->ask('Language of the board, such as en or de', 'en');
        $timezone = TimeZones::known($input->option('timezone') ?? $input->ask('Time zone of the board, such as Europe/Berlin', 'UTC'));
        if ($timezone === null) {
            $output->error('Unknown time zone. Use a name such as Europe/Berlin or America/New_York.');
            return self::FAILURE;
        }
        $admin = $input->option('admin') ?? $input->ask('Administrator username', 'Admin');
        $email = $input->option('email') ?? $input->ask('Administrator e-mail');
        $password = $input->option('password') ?? $input->ask('Administrator password (min. 10 characters)', secret: true);

        $app = new Application($this->paths->base, $config);
        $translator = $app->container->get(Translator::class);
        if (!in_array($language, $translator->availableLocales(), true)) {
            $output->error("The language \"{$language}\" is not installed. Available: " . implode(', ', $translator->availableLocales()) . '.');
            return self::FAILURE;
        }
        $translator->setLocale($language);
        try {
            $user = $app->container->get(Installer::class)->install(
                $title,
                $admin,
                $email,
                $password,
                static fn (string $step) => $output->info('  → ' . $step),
                $timezone,
            );
        } catch (ValidationException $e) {
            foreach ($e->errors as $field => $message) {
                $output->error("{$field}: {$message}");
            }
            return self::FAILURE;
        }

        PhpFile::write($localConfig, $config, 0o640);
        // A token left behind by a visit to the web installer is of no use any more.
        $this->token->delete(ServerToken::INSTALL);

        $output->success("Installed! Administrator \"{$user->username}\" created.");
        $output->line("  Configuration written to {$file}" . ($this->environment->givesKey() ? '.' : ' (keep it secret, it contains the app key).'));
        // A board for development has no web server yet; one in production is served by its own.
        $output->line($config['app']['env'] === 'production'
            ? "  Open {$url} and sign in as {$user->username}."
            : '  Start a development server with: bin/inferno serve');
        return self::SUCCESS;
    }

    /** A directory this user can write to, or could create (the container keeps the file in one made for it). */
    private static function writable(string $directory): bool
    {
        while (!is_dir($directory)) {
            if (dirname($directory) === $directory) {
                return false;
            }
            $directory = dirname($directory);
        }
        return is_writable($directory);
    }
}
