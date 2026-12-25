<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Cache\CacheDirectory;
use Inferno\Console\Commands\CronCommand;
use Inferno\Console\Commands\SetupTokenCommand;
use Inferno\Console\Commands\UpgradeCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Extension\ExtensionManager;
use Inferno\Install\Installer;
use Inferno\Install\ServerToken;
use Inferno\Kernel\Application;
use Inferno\Security\Keyring;
use Inferno\Support\PhpFile;
use Inferno\Tests\Support\ExtensionFixtures;
use Inferno\Tests\Support\TemporaryInstallation;
use PHPUnit\Framework\TestCase;

/**
 * Updating a board whose new files have been deployed: it stays closed
 * until the database has caught up, the update runs in the browser for
 * whoever holds the token (or on the command line), and compiled caches
 * follow the code's version.
 */
final class WebUpgraderTest extends TestCase
{
    use TemporaryInstallation;

    private const string NEW_MIGRATION = '2099_01_01_000100_upgrade_probe';

    protected function setUp(): void
    {
        $this->createInstallation();
        PhpFile::write($this->base . '/config/local.php', [
            'app' => ['env' => 'production', 'url' => 'https://forum.example.test', 'key' => Keyring::generate()],
            'database' => ['driver' => 'sqlite', 'database' => 'storage/inferno.sqlite'],
            'security' => ['password' => ['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1]],
        ]);
        new Application($this->base)->container->get(Installer::class)->install('Upgrade Test', 'Owner', 'owner@example.test', 'A-sturdy-passphrase-42');
    }

    protected function tearDown(): void
    {
        $this->removeInstallation();
    }

    public function testAnUpToDateBoardOpensNormally(): void
    {
        $home = $this->request('GET', '/');
        self::assertSame(200, $home->status);
        self::assertStringContainsString('Upgrade Test', $home->content);
        self::assertFileDoesNotExist($this->base . '/' . ServerToken::UPGRADE);
    }

    public function testTheBoardIsClosedUntilTheDatabaseIsUpdated(): void
    {
        $this->deployMigration('$schema->create(\'upgrade_probe\', static function (Blueprint $t): void { $t->id(); });');

        $page = $this->request('GET', '/threads/1/anything');
        self::assertSame(503, $page->status);
        self::assertSame('300', $page->headers->get('Retry-After'));
        self::assertStringContainsString('<h1>This board is being updated</h1>', $page->content);
        self::assertStringContainsString('1 change to the database is', $page->content);
        self::assertStringNotContainsString(self::NEW_MIGRATION, $page->content, 'Visitors learn nothing about the database.');
        self::assertStringNotContainsString($this->token(), $page->content);
        self::assertSame('600', substr(sprintf('%o', fileperms($this->base . '/' . ServerToken::UPGRADE)), -3));

        $api = $this->request('GET', '/api/v1/me');
        self::assertSame([503, 'application/json'], [$api->status, $api->headers->get('Content-Type')]);
        self::assertStringContainsString('being updated', (string) json_decode($api->content, true)['error']);
        self::assertSame('board_updating', json_decode($api->content, true)['code']);
        self::assertStringContainsString('Dieses Forum wird aktualisiert', $this->request('GET', '/', headers: ['Accept-Language' => 'de'])->content);

        // Background work waits too.
        $output = fopen('php://memory', 'w+');
        self::assertSame(1, new Application($this->base)->container->get(CronCommand::class)->run(new Input([], false), new Output($output)));
    }

    public function testTheTokenHolderAppliesTheUpdateInTheBrowser(): void
    {
        $this->deployMigration('$schema->create(\'upgrade_probe\', static function (Blueprint $t): void { $t->id(); });');
        $this->request('GET', '/');
        // A compiled template left from the old files.
        file_put_contents($this->base . '/storage/cache/views/old-template.php', '<?php // old');

        $wrong = $this->request('POST', '/', ['token' => 'AAAA-BBBB-CCCC-DDDD']);
        self::assertSame(422, $wrong->status);
        self::assertStringContainsString('This is not the update token', $wrong->content);
        $expired = $this->request('POST', '/', ['token' => $this->token(), '_token' => str_repeat('0', 32)]);
        self::assertStringContainsString('The form had expired', $expired->content);
        self::assertFalse($this->hasProbeTable());

        $done = $this->request('POST', '/', ['token' => strtolower($this->token())]);
        self::assertSame(200, $done->status, strip_tags($done->content));
        self::assertStringContainsString('The update is complete', $done->content);
        self::assertStringContainsString('<code>' . self::NEW_MIGRATION . '</code>', $done->content);
        self::assertStringContainsString('href="https://forum.example.test"', $done->content);
        self::assertTrue($this->hasProbeTable());
        self::assertFileDoesNotExist($this->base . '/' . ServerToken::UPGRADE);
        self::assertFileDoesNotExist($this->base . '/storage/cache/views/old-template.php');

        $home = $this->request('GET', '/');
        self::assertSame(200, $home->status);
        self::assertStringContainsString('Upgrade Test', $home->content);
    }

    public function testAnEmptyDatabaseIsNotUpdatedIntoAHalfInstalledBoard(): void
    {
        foreach (glob($this->base . '/storage/inferno.sqlite*') ?: [] as $file) {
            unlink($file);
        }
        [$code, $printed] = $this->upgrade();
        self::assertSame(1, $code);
        self::assertStringContainsString('This database holds no board that could be updated.', $printed);
        $db = Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->base . '/storage/inferno.sqlite']);
        self::assertSame(0, (int) $db->scalar("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'"));
    }

    public function testAFailedUpdateKeepsTheBoardClosedAndExplainsWhy(): void
    {
        $this->deployMigration('throw new \RuntimeException(\'Disk full\');');
        $this->request('GET', '/');
        $failed = $this->request('POST', '/', ['token' => $this->token()]);
        self::assertSame(500, $failed->status);
        self::assertStringContainsString('The update failed', $failed->content);
        self::assertStringContainsString('Disk full', $failed->content);
        self::assertSame(503, $this->request('GET', '/')->status);
        self::assertStringContainsString('The update failed', (string) file_get_contents((string) glob($this->base . '/storage/logs/*.log')[0]));
    }

    public function testTheCommandLineUpdateDoesTheSame(): void
    {
        $this->deployMigration('$schema->create(\'upgrade_probe\', static function (Blueprint $t): void { $t->id(); });');
        $this->request('GET', '/');
        self::assertFileExists($this->base . '/' . ServerToken::UPGRADE);

        // Another server is updating right now (the container image updates at every start): this one leaves it.
        $db = Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->base . '/storage/inferno.sqlite']);
        $db->insert('leases', ['name' => 'upgrade', 'holder' => 'elsewhere', 'expires_at' => time() + 600], idColumn: null);
        [$code, $printed] = $this->upgrade('--if-needed');
        self::assertSame([0, false], [$code, $this->hasProbeTable()], $printed);
        self::assertStringContainsString('Another server is updating the board right now', $printed);
        $db->delete('leases', ['name' => 'upgrade']);

        [$code, $printed] = $this->upgrade('--if-needed');
        self::assertSame(0, $code, $printed);
        self::assertStringContainsString(self::NEW_MIGRATION, $printed);
        self::assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM leases'), 'Given back.');
        // Started again with nothing waiting, it leaves the caches alone.
        [, $again] = $this->upgrade('--if-needed');
        self::assertStringContainsString('is up to date', $again);
        self::assertStringNotContainsString('templates compiled', $again);
        self::assertTrue($this->hasProbeTable());
        self::assertFileDoesNotExist($this->base . '/' . ServerToken::UPGRADE, 'The browser token is of no use any more.');
        self::assertSame(200, $this->request('GET', '/')->status);
    }

    public function testTheTokenCommandShowsTheUpdateTokenWhileAnUpdateWaits(): void
    {
        $command = function (): array {
            $stream = fopen('php://memory', 'w+');
            $code = new Application($this->base)->container->get(SetupTokenCommand::class)->run(new Input([], false), new Output($stream));
            rewind($stream);
            return [$code, (string) stream_get_contents($stream)];
        };
        [$code, $printed] = $command();
        self::assertSame([0, true], [$code, str_contains($printed, 'no token is needed')], $printed);
        self::assertFileDoesNotExist($this->base . '/' . ServerToken::UPGRADE);

        $this->deployMigration('$schema->create(\'upgrade_probe\', static function (Blueprint $t): void { $t->id(); });');
        // A real release names its newest migration in the code, so "up to date" is not remembered across it.
        new CacheDirectory(new Application($this->base)->paths)->clear();
        [$code, $printed] = $command();
        self::assertSame(0, $code, $printed);
        self::assertStringContainsString('Update token: ' . $this->token(), $printed);
        self::assertStringContainsString('or run bin/inferno upgrade instead', $printed);

        // It is the token the update page takes.
        $this->request('GET', '/');
        $done = $this->request('POST', '/', ['token' => strtolower($this->token())]);
        self::assertSame(200, $done->status, strip_tags($done->content));
        self::assertTrue($this->hasProbeTable());
    }

    public function testTheCommandLineUpdateAlsoRunsTheUpdatesOfExtensions(): void
    {
        // An extension in the installation's extensions/ directory, installed, then replaced by a newer version.
        $directory = ExtensionFixtures::copyExample($this->base . '/extensions');
        new Application($this->base)->container->get(ExtensionManager::class)->install('example/welcome-wall');
        $manifest = (array) json_decode((string) file_get_contents($directory . '/extension.json'), true);
        file_put_contents($directory . '/extension.json', json_encode(['version' => '1.1.0'] + $manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        ExtensionFixtures::put($directory . '/migrations/2026_12_20_000100_create_notes.php', '<?php return new class extends Inferno\\Database\\Migration {
            public function up(Inferno\\Database\\Schema\\Schema $schema): void
            {
                $schema->create(\'example_welcome_wall_notes\', static function (Inferno\\Database\\Schema\\Blueprint $t): void { $t->id(); });
            }
        };');
        // The board stays open; only the extension waits for its update. (Pages cached for guests
        // before the files changed are still served until they expire; they run none of its code.)
        self::assertSame([200, 404], [$this->request('GET', '/')->status, $this->request('GET', '/welcome')->status]);

        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = new Application($this->base)->container->get(UpgradeCommand::class)->run(new Input([], false), new Output($stream));
        rewind($stream);
        $printed = (string) stream_get_contents($stream);

        self::assertSame(0, $code, $printed);
        self::assertStringContainsString('Extension example/welcome-wall updated to 1.1.0.', $printed);
        $db = new Application($this->base)->container->get(Connection::class);
        self::assertSame('1.1.0', $db->scalar("SELECT version FROM extensions WHERE id = 'example/welcome-wall'"));
        self::assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM migrations WHERE name = 'example/welcome-wall:2026_12_20_000100_create_notes'"));
        self::assertSame(200, $this->request('GET', '/welcome')->status);
    }

    public function testCompiledCachesAreRenewedWhenTheCodesVersionChanges(): void
    {
        $leftover = $this->base . '/storage/cache/views/leftover.php';
        new Application($this->base);
        mkdir(dirname($leftover), 0o777, true);
        file_put_contents($leftover, '<?php // compiled');
        new Application($this->base);
        self::assertFileExists($leftover, 'Same version: kept.');

        PhpFile::write($this->base . '/storage/cache/stamp.php', '0.9.0+2026_01_01_000000_old');
        new Application($this->base);
        self::assertFileDoesNotExist($leftover, 'Another version: renewed.');
        self::assertSame(CacheDirectory::stamp(), include $this->base . '/storage/cache/stamp.php');
    }

    /** Ships a new migration with the next release, as an update would. */
    private function deployMigration(string $up): void
    {
        file_put_contents($this->base . '/database/migrations/' . self::NEW_MIGRATION . '.php', <<<PHP
            <?php

            declare(strict_types=1);

            use Inferno\\Database\\Migration;
            use Inferno\\Database\\Schema\\Blueprint;
            use Inferno\\Database\\Schema\\Schema;

            return new class extends Migration {
                public function up(Schema \$schema): void
                {
                    {$up}
                }
            };
            PHP);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function upgrade(string ...$argv): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = new Application($this->base)->container->get(UpgradeCommand::class)->run(new Input(array_values($argv), false), new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }

    private function hasProbeTable(): bool
    {
        $db = Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->base . '/storage/inferno.sqlite']);
        return (int) $db->scalar("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'upgrade_probe'") === 1;
    }

    private function token(): string
    {
        return trim((string) file_get_contents($this->base . '/' . ServerToken::UPGRADE));
    }
}
