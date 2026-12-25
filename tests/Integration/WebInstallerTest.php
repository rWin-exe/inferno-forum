<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\SetupChecklist;
use Inferno\Admin\SetupStep;
use Inferno\Console\Commands\InstallCommand;
use Inferno\Console\Commands\SetupTokenCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Install\Requirements;
use Inferno\Install\ServerToken;
use Inferno\Kernel\Application;
use Inferno\Kernel\Paths;
use Inferno\Mail\PhpMailTransport;
use Inferno\Mail\SmtpTransport;
use Inferno\Mail\Transport;
use Inferno\Tests\Support\FakeSmtpServer;
use Inferno\Tests\Support\LocalWebServer;
use Inferno\Tests\Support\TemporaryInstallation;
use Inferno\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * The installer in the browser, run in a throwaway copy of an installation
 * that has no config/local.php yet: the server check, the install token, the
 * form's checks, a real installation, and the board it switches on.
 */
final class WebInstallerTest extends TestCase
{
    private const string PASSWORD = 'A-sturdy-passphrase-42';

    use TemporaryInstallation;

    protected function setUp(): void
    {
        $this->createInstallation();
    }

    protected function tearDown(): void
    {
        putenv('INFERNO_LOCAL_CONFIG');
        putenv('INFERNO_TRUSTED_PROXIES');
        putenv('INFERNO_CRON');
        putenv('INFERNO_CRON_INTERVAL');
        foreach (['INFERNO_DB_DRIVER', 'INFERNO_DB_NAME', 'INFERNO_URL', 'INFERNO_KEY_FILE'] as $name) {
            putenv($name);
        }
        $this->removeInstallation();
    }

    public function testEveryAddressShowsTheServerCheckAndTheTokenStaysOnTheServer(): void
    {
        $page = $this->request('GET', '/threads/1/anything');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('<h1>Install Inferno Forum</h1>', $page->content);
        self::assertStringContainsString('PHP 8.6 or newer', $page->content);
        self::assertStringContainsString("script-src 'self';", (string) $page->headers->get('Content-Security-Policy'));
        self::assertSame(['no-store', 'DENY'], [$page->headers->get('Cache-Control'), $page->headers->get('X-Frame-Options')]);
        self::assertTrue($page->cookies['inferno_setup']->httpOnly);

        $token = $this->token();
        self::assertMatchesRegularExpression('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/', $token);
        self::assertStringNotContainsString($token, $page->content, 'Only someone who can read the server\'s files learns it.');
        self::assertSame('600', substr(sprintf('%o', fileperms($this->base . '/' . ServerToken::INSTALL)), -3));
        self::assertStringContainsString(ServerToken::INSTALL, $page->content);

        $german = $this->request('GET', '/', headers: ['Accept-Language' => 'de-DE,de;q=0.9,en;q=0.5']);
        self::assertStringContainsString('<h1>Inferno Forum installieren</h1>', $german->content);
        self::assertStringContainsString('<html lang="de"', $german->content);
        self::assertSame($token, $this->token(), 'The token stays the same until it is used.');
    }

    public function testAWrongTokenOrAnExpiredFormChangesNothing(): void
    {
        $this->request('GET', '/');
        $expired = $this->request('POST', '/', [...$this->form(), '_token' => str_repeat('0', 32)]);
        self::assertSame(422, $expired->status);
        self::assertStringContainsString('The form had expired', $expired->content);

        $wrong = $this->request('POST', '/', [...$this->form(), 'token' => 'AAAA-BBBB-CCCC-DDDD']);
        self::assertSame(422, $wrong->status);
        self::assertStringContainsString('This is not the install token', $wrong->content);
        self::assertStringContainsString('aria-invalid="true"', $wrong->content);
        self::assertStringContainsString('value="owner@example.test"', $wrong->content, 'What was entered is kept…');
        self::assertStringNotContainsString(self::PASSWORD, $wrong->content, '…except passwords.');
        self::assertFileDoesNotExist($this->base . '/storage/inferno.sqlite');
        self::assertFileDoesNotExist($this->base . '/config/local.php');

        // Odd input is refused like any other mistake.
        self::assertSame(422, $this->request('POST', '/', [...$this->form(), 'title' => ['x'], 'db_driver' => ['sqlite']])->status);

        // The token may be typed in lower case, with or without dashes.
        $relaxed = $this->request('POST', '/', [...$this->form(), 'token' => strtolower(str_replace('-', ' ', $this->token())), 'url' => 'ftp://forum.example.test']);
        self::assertStringNotContainsString('This is not the install token', $relaxed->content);
        self::assertStringContainsString('starting with https:// or http://', $relaxed->content);
    }

    public function testTheDatabaseFileMustBeWritableAndOutOfReach(): void
    {
        $this->request('GET', '/');
        foreach (['public/data/board.sqlite', 'public/../public/board.sqlite'] as $path) {
            $page = $this->request('POST', '/', [...$this->form(), 'db_path' => $path]);
            self::assertSame(422, $page->status);
            self::assertStringContainsString('Keep the database file outside public/', $page->content);
        }
        foreach (['missing/directory/board.sqlite', 'storage/cache'] as $path) {
            self::assertStringContainsString('does not exist or is not writable', $this->request('POST', '/', [...$this->form(), 'db_path' => $path])->content);
        }
        self::assertSame([], glob($this->base . '/public/data/*.sqlite'));
        self::assertFileDoesNotExist($this->base . '/config/local.php');
    }

    public function testAnInvalidAdministratorIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->request('GET', '/');
        $weak = $this->request('POST', '/', [...$this->form(), 'admin_password' => 'short', 'admin_password_confirmation' => 'short']);
        self::assertSame(422, $weak->status);
        self::assertStringContainsString('id="admin_password-error"', $weak->content);

        $mismatch = $this->request('POST', '/', [...$this->form(), 'admin_password_confirmation' => 'A-different-passphrase-42']);
        self::assertStringContainsString('id="admin_password_confirmation-error"', $mismatch->content);

        $name = $this->request('POST', '/', [...$this->form(), 'admin_username' => '--', 'admin_email' => 'not an address']);
        self::assertStringContainsString('id="admin_username-error"', $name->content);
        self::assertStringContainsString('id="admin_email-error"', $name->content);

        self::assertSame([], $this->sqlite()->column("SELECT name FROM sqlite_master WHERE type = 'table'"), 'No half-installed database.');
        self::assertFileDoesNotExist($this->base . '/config/local.php');
        self::assertFileExists($this->base . '/' . ServerToken::INSTALL);
    }

    public function testInstallingWritesTheConfigurationAndSwitchesTheBoardOn(): void
    {
        $this->request('GET', '/');
        $done = $this->request('POST', '/', $this->form());
        self::assertSame(200, $done->status, strip_tags($done->content));
        self::assertStringContainsString('Inferno Forum is installed', $done->content);
        self::assertStringContainsString('href="https://forum.example.test/login"', $done->content);
        self::assertStringContainsString('Have the maintenance run every 5 to 15 minutes.', $done->content);
        self::assertStringContainsString('Set up how the board sends e-mails in config/local.php', $done->content);
        self::assertStringContainsString('Keep config/local.php secret: it contains the board’s key. The web server no longer needs to write to config/.', $done->content);

        $config = require $this->base . '/config/local.php';
        self::assertSame(['production', 'https://forum.example.test'], [$config['app']['env'], $config['app']['url']]);
        self::assertSame(32, strlen((string) base64_decode($config['app']['key'], true)));
        self::assertSame(['driver' => 'sqlite', 'database' => 'storage/inferno.sqlite'], $config['database'], 'Relative, so the installation can be moved.');
        self::assertSame('640', substr(sprintf('%o', fileperms($this->base . '/config/local.php')), -3));
        self::assertFileDoesNotExist($this->base . '/' . ServerToken::INSTALL, 'The token is used up.');

        $db = $this->sqlite();
        self::assertSame('"My Test Community"', $db->scalar("SELECT value FROM options WHERE name = 'board_title'"));
        $admin = $db->first('SELECT username, email, password_hash FROM users WHERE id = 1') ?? [];
        self::assertSame(['Owner', 'owner@example.test'], [$admin['username'], $admin['email']]);
        self::assertTrue(password_verify(self::PASSWORD, (string) $admin['password_hash']));

        // From now on the board answers, and the installer is gone.
        $board = new Application($this->base);
        self::assertTrue($board->isInstalled());
        $home = $board->handle(Request::create('GET', '/'));
        self::assertSame(200, $home->status);
        self::assertStringContainsString('My Test Community', $home->content);
        self::assertStringNotContainsString('Install Inferno Forum', $board->handle(Request::create('POST', '/', $this->form(withToken: false)))->content);
    }

    public function testTheInstallersLanguageAndTimeZoneBecomeTheBoards(): void
    {
        $german = ['Accept-Language' => 'de-AT,de;q=0.9,en;q=0.5'];
        $page = $this->request('GET', '/', headers: $german);
        // A script offers the browser's time zone until one was chosen.
        self::assertMatchesRegularExpression('~<select [^>]*id="timezone"[^>]* data-browser-zone>~', $page->content);
        self::assertStringContainsString('/assets/js/setup.js', $page->content);

        $refused = $this->request('POST', '/', [...$this->form(), 'timezone' => 'Mars/Olympus_Mons'], $german);
        self::assertSame(422, $refused->status);
        self::assertStringNotContainsString('data-browser-zone', $refused->content);
        $refused = $this->request('POST', '/', [...$this->form(), 'timezone' => 'Asia/Calcutta', 'title' => ''], $german);
        self::assertStringContainsString('<option value="Asia/Kolkata" selected>', $refused->content, 'As it stands in the list.');
        self::assertFileDoesNotExist($this->base . '/config/local.php');

        $done = $this->request('POST', '/', [...$this->form(), 'timezone' => 'Europe/Vienna'], $german);
        self::assertSame(200, $done->status, strip_tags($done->content));
        $db = $this->sqlite();
        self::assertSame(['de', 'Europe/Vienna'], self::languageAndZone($db));
        self::assertSame('Europe/Vienna', $db->scalar('SELECT timezone FROM users WHERE id = 1'));
        // A visitor whose browser asks for no installed language reads the board in German.
        self::assertStringContainsString('<html lang="de"', new Application($this->base)->handle(Request::create('GET', '/', [], ['Accept-Language' => 'fi']))->content);

        // Its forums and groups are German originals, with their names in the other languages beside them.
        self::assertSame(['Allgemeines', 'allgemeines'], array_values($db->first('SELECT title, slug FROM nodes WHERE id = 5') ?? []));
        self::assertSame(['Gäste', 'Gast'], array_values($db->first('SELECT title, user_title FROM user_groups WHERE id = 1') ?? []));
        $english = new Application($this->base)->handle(Request::create('GET', '/', [], ['Accept-Language' => 'en']))->content;
        self::assertStringContainsString('General Discussion', $english);
        self::assertStringContainsString('/forums/5/allgemeines', $english);
        self::assertStringNotContainsString('Allgemeines', $english);
        $board = new Application($this->base)->container;
        $board->get(Translator::class)->setLocale('de');
        $arranged = array_find($board->get(SetupChecklist::class)->steps(), static fn (SetupStep $step): bool => $step->key === 'forums');
        self::assertFalse($arranged?->done, 'The forums are still those of the installer.');
    }

    public function testABoardThatIsAlreadyInstalledIsNotTouched(): void
    {
        $this->request('GET', '/');
        $this->request('POST', '/', $this->form());
        // The configuration is lost; the database is still there.
        unlink($this->base . '/config/local.php');

        $this->request('GET', '/');
        $again = $this->request('POST', '/', [...$this->form(), 'admin_username' => 'Intruder', 'admin_email' => 'intruder@example.test']);
        self::assertSame(422, $again->status);
        self::assertStringContainsString('already contains an Inferno Forum', $again->content);
        self::assertFileDoesNotExist($this->base . '/config/local.php');
        self::assertSame(['Owner'], $this->sqlite()->column('SELECT username FROM users'));
    }

    public function testNothingCanBeInstalledUntilTheServerIsReady(): void
    {
        $unready = function (): Application {
            $app = new Application($this->base);
            // Every directory the board must write to is missing.
            $app->container->instance(Requirements::class, new Requirements(new Paths($this->base . '/nowhere')));
            return $app;
        };
        $page = $this->request('GET', '/', app: $unready());
        self::assertStringContainsString('Fix the missing items above', $page->content);
        self::assertStringContainsString('requirement--missing', $page->content);
        self::assertStringNotContainsString('<form', $page->content);
        self::assertFileDoesNotExist($this->base . '/' . ServerToken::INSTALL);

        $this->request('POST', '/', ['token' => 'AAAA-BBBB-CCCC-DDDD', ...$this->form(withToken: false)], app: $unready());
        self::assertFileDoesNotExist($this->base . '/config/local.php');
    }

    public function testTheCommandLineInstallerTakesRelativePathsFromTheInstallation(): void
    {
        $stream = fopen('php://memory', 'w+');
        $previous = (string) getcwd();
        chdir(sys_get_temp_dir());
        try {
            $code = new Application($this->base)->container->get(InstallCommand::class)->run(new Input([
                '--db=sqlite', '--db-path=storage/board.sqlite', '--url=https://forum.example.test', '--title=From the shell',
                '--admin=Owner', '--email=owner@example.test', '--password=' . self::PASSWORD,
            ], false), new Output($stream));
        } finally {
            chdir($previous);
        }
        rewind($stream);
        self::assertSame(0, $code, (string) stream_get_contents($stream));
        self::assertFileExists($this->base . '/storage/board.sqlite');
        self::assertSame('storage/board.sqlite', (require $this->base . '/config/local.php')['database']['database']);
        self::assertSame(200, new Application($this->base)->handle(Request::create('GET', '/'))->status);
    }

    public function testTheCommandLineInstallerAsksForLanguageAndTimeZone(): void
    {
        $install = function (string ...$options): array {
            $stream = fopen('php://memory', 'w+');
            $code = new Application($this->base)->container->get(InstallCommand::class)->run(new Input([
                '--db=sqlite', '--db-path=storage/inferno.sqlite', '--url=https://forum.example.test', '--title=From the shell',
                '--admin=Owner', '--email=owner@example.test', '--password=' . self::PASSWORD, ...$options,
            ], false), new Output($stream));
            rewind($stream);
            return [$code, (string) stream_get_contents($stream)];
        };
        [$code, $output] = $install('--timezone=Mars/Olympus_Mons');
        self::assertSame(1, $code);
        self::assertStringContainsString('Unknown time zone', $output);
        [$code, $output] = $install('--language=tlh');
        self::assertSame(1, $code);
        self::assertStringContainsString('The language "tlh" is not installed. Available: de, en.', $output);
        self::assertFileDoesNotExist($this->base . '/config/local.php');

        [$code, $output] = $install('--language=de', '--timezone=Asia/Calcutta');
        self::assertSame(0, $code, $output);
        self::assertSame(['de', 'Asia/Kolkata'], self::languageAndZone($this->sqlite()));
    }

    public function testTheTokenCanBeShownOnTheCommandLine(): void
    {
        [$code, $printed] = $this->tokenCommand();
        self::assertSame(0, $code, $printed);
        self::assertStringContainsString('Install token: ' . $this->token(), $printed);
        self::assertSame('600', substr(sprintf('%o', fileperms($this->base . '/' . ServerToken::INSTALL)), -3));

        // The same token is asked for in the browser.
        $this->request('GET', '/');
        self::assertSame(200, $this->request('POST', '/', $this->form())->status);
        [$code, $printed] = $this->tokenCommand();
        self::assertSame(0, $code, $printed);
        self::assertStringContainsString('installed and up to date: no token is needed', $printed);
    }

    public function testTheContainersEnvironmentCanNameTheDatabaseKeyAndAddress(): void
    {
        $key = base64_encode(random_bytes(32));
        file_put_contents($this->base . '/storage/board.key', $key . "\n");
        putenv('INFERNO_DB_DRIVER=sqlite');
        putenv('INFERNO_DB_NAME=storage/from-env.sqlite');
        putenv('INFERNO_URL=https://env.example.test');
        putenv('INFERNO_KEY_FILE=' . $this->base . '/storage/board.key');

        $page = $this->request('GET', '/');
        self::assertStringContainsString('The container’s settings name the database: SQLite (a single file, nothing to set up), “storage/from-env.sqlite” (INFERNO_DB_DRIVER, INFERNO_DB_NAME).', $page->content);
        self::assertStringNotContainsString('name="db_driver"', $page->content);
        self::assertStringContainsString('value="https://env.example.test"', $page->content);

        $form = array_diff_key($this->form(), ['db_driver' => true, 'db_path' => true]);
        $done = $this->request('POST', '/', $form);
        self::assertSame(200, $done->status, strip_tags($done->content));
        self::assertStringContainsString('The board’s key comes from INFERNO_KEY', $done->content);
        self::assertStringNotContainsString('it contains the board’s key', $done->content);
        // The file holds only what the environment does not give.
        self::assertSame(['app' => ['env' => 'production']], require $this->base . '/config/local.php');
        self::assertFileExists($this->base . '/storage/from-env.sqlite');
        self::assertFileDoesNotExist($this->base . '/storage/inferno.sqlite');

        $board = new Application($this->base);
        self::assertSame([$key, 'https://env.example.test'], [$board->config->get('app.key'), $board->config->get('app.url')]);
        self::assertStringContainsString('My Test Community', $board->handle(Request::create('GET', '/'))->content);
    }

    /** Else the command would fill one database and the board look into another. */
    public function testTheCommandLineInstallerGoesByTheEnvironmentToo(): void
    {
        $install = function (string ...$options): array {
            $stream = fopen('php://memory', 'w+');
            $code = new Application($this->base)->container->get(InstallCommand::class)->run(new Input([
                '--title=From the shell', '--admin=Owner', '--email=owner@example.test', '--password=' . self::PASSWORD, ...$options,
            ], false), new Output($stream));
            rewind($stream);
            return [$code, (string) stream_get_contents($stream)];
        };
        file_put_contents($this->base . '/storage/board.key', base64_encode(random_bytes(32)));
        putenv('INFERNO_DB_DRIVER=sqlite');
        putenv('INFERNO_DB_NAME=storage/from-env.sqlite');
        putenv('INFERNO_URL=https://env.example.test');
        putenv('INFERNO_KEY_FILE=' . $this->base . '/storage/board.key');

        [$code, $output] = $install('--db=pgsql', '--db-host=elsewhere');
        self::assertSame(1, $code);
        self::assertStringContainsString('The environment settles this already (INFERNO_DB_DRIVER, INFERNO_DB_NAME). Leave out --db, --db-host, or unset the variables.', $output);
        [$code, $output] = $install('--url=https://other.example.test');
        self::assertSame(1, $code);
        self::assertStringContainsString('(INFERNO_URL). Leave out --url', $output);
        self::assertFileDoesNotExist($this->base . '/storage/from-env.sqlite');

        [$code, $output] = $install();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Database connection works (sqlite, named by INFERNO_DB_DRIVER, INFERNO_DB_NAME)', $output);
        self::assertStringContainsString('Open https://env.example.test and sign in as Owner.', $output);
        self::assertStringNotContainsString('it contains the app key', $output);
        self::assertSame(['app' => ['env' => 'production']], require $this->base . '/config/local.php');
        self::assertFileExists($this->base . '/storage/from-env.sqlite');
        self::assertFileDoesNotExist($this->base . '/storage/inferno.sqlite');
        self::assertStringContainsString('From the shell', new Application($this->base)->handle(Request::create('GET', '/'))->content);
    }

    public function testTheSettingsCanBeKeptWithTheBoardsData(): void
    {
        // As in the container image: config/ belongs to the image, the file to the data volume,
        // and the image runs the background tasks itself (deploy/docker/entrypoint.sh).
        putenv('INFERNO_LOCAL_CONFIG=storage/config/local.php');
        putenv('INFERNO_CRON=on');
        putenv('INFERNO_CRON_INTERVAL=120');
        $page = $this->request('GET', '/');
        self::assertStringContainsString('The web server can write to storage/config/', $page->content);
        self::assertStringNotContainsString('The web server can write to config/', $page->content);
        self::assertStringContainsString('PHP extension “zip” (members’ data downloads)', $page->content);

        $done = $this->request('POST', '/', $this->form());
        self::assertSame(200, $done->status, strip_tags($done->content));
        self::assertStringContainsString('The container runs the maintenance task (bin/inferno cron) every 2 minutes by itself: there is nothing to schedule.', $done->content);
        self::assertStringContainsString('Set up how the board sends e-mails in storage/config/local.php', $done->content);
        self::assertStringContainsString('Keep storage/config/local.php secret: it contains the board’s key.</li>', $done->content);
        self::assertStringNotContainsString('config/local.php</', $done->content);
        self::assertStringNotContainsString('no longer needs to write', $done->content, 'storage/ stays writable anyway.');
        self::assertFileDoesNotExist($this->base . '/config/local.php');
        $file = $this->base . '/storage/config/local.php';
        self::assertSame('https://forum.example.test', (require $file)['app']['url']);
        self::assertSame('640', substr(sprintf('%o', fileperms($file)), -3));

        $board = new Application($this->base);
        self::assertTrue($board->isInstalled());
        self::assertSame($file, $board->paths->localConfig);
        self::assertStringContainsString('My Test Community', $board->handle(Request::create('GET', '/'))->content);

        // Without the variable the board does not find its settings: the installer comes back, and refuses to overwrite.
        putenv('INFERNO_LOCAL_CONFIG');
        self::assertFalse(new Application($this->base)->isInstalled());
    }

    public function testBehindAReverseProxyTheInstallerSuggestsItsHttpsAddress(): void
    {
        $forwarded = ['Host' => 'forum.example.test', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.9'];
        // Nobody vouches for the header yet: the address is what the request says.
        self::assertStringContainsString('value="http://forum.example.test"', $this->request('GET', '/', headers: $forwarded)->content);

        // The container image is told its reverse proxy in the environment; the installer believes it at once.
        putenv('INFERNO_TRUSTED_PROXIES=127.0.0.1');
        self::assertStringContainsString('value="https://forum.example.test"', $this->request('GET', '/', headers: $forwarded)->content);
        self::assertStringContainsString('value="http://forum.example.test"', $this->request('GET', '/', headers: ['Host' => 'forum.example.test'])->content);
    }

    public function testTheCommandLineInstallerWritesWhereTheSettingsAreKept(): void
    {
        putenv('INFERNO_LOCAL_CONFIG=' . $this->base . '/storage/config/local.php');
        $stream = fopen('php://memory', 'w+');
        $code = new Application($this->base)->container->get(InstallCommand::class)->run(new Input([
            '--db=sqlite', '--url=https://forum.example.test', '--title=From the shell',
            '--admin=Owner', '--email=owner@example.test', '--password=' . self::PASSWORD,
        ], false), new Output($stream));
        rewind($stream);
        $printed = (string) stream_get_contents($stream);
        self::assertSame(0, $code, $printed);
        self::assertStringContainsString('Configuration written to storage/config/local.php', $printed);
        self::assertStringContainsString('Open https://forum.example.test and sign in as Owner.', $printed);
        self::assertStringNotContainsString('bin/inferno serve', $printed, 'A board in production has its own web server.');
        self::assertSame('640', substr(sprintf('%o', fileperms($this->base . '/storage/config/local.php')), -3));
        self::assertFileDoesNotExist($this->base . '/config/local.php');

        $again = fopen('php://memory', 'w+');
        self::assertSame(1, new Application($this->base)->container->get(InstallCommand::class)->run(new Input(['--db=sqlite'], false), new Output($again)));
        rewind($again);
        self::assertStringContainsString('storage/config/local.php already exists', (string) stream_get_contents($again));
    }

    /** The board in a directory of a website: found where it is, styled and linked from there. */
    public function testABoardInADirectoryIsFoundThere(): void
    {
        $server = ['SCRIPT_NAME' => '/forum/public/index.php'];
        $page = new Application($this->base)->handle(Request::create('GET', 'https://example.com/forum/', headers: ['Host' => 'example.com'], server: $server));
        self::assertStringContainsString('id="url" name="url" type="url" value="https://example.com/forum"', $page->content);
        self::assertStringContainsString('href="/forum/assets/css/app.css?v=', $page->content);
        self::assertStringNotContainsString('"/assets/', $page->content);

        $this->cookies = ['inferno_setup' => str_repeat('a', 32)];
        $done = new Application($this->base)->handle(Request::create('POST', 'https://example.com/forum/', [...$this->form(), 'url' => 'https://example.com/forum/index.php', '_token' => str_repeat('a', 32)], ['Host' => 'example.com'], $this->cookies, $server));
        self::assertSame(200, $done->status, strip_tags($done->content));
        self::assertStringContainsString('href="https://example.com/forum/login"', $done->content);
        self::assertSame('https://example.com/forum', (require $this->base . '/config/local.php')['app']['url'], 'Without what the address bar adds.');

        $home = new Application($this->base)->handle(Request::create('GET', 'https://example.com/forum', headers: ['Host' => 'example.com'], server: $server));
        self::assertSame(200, $home->status);
        self::assertStringContainsString('<a class="brand" href="/forum/"', $home->content);
        self::assertSame(0, preg_match('~(?:href|src|action)="/(?!forum/)~', $home->content));
    }

    /** With the whole board in the website, nothing goes on until its private files are safe. */
    public function testItStopsWhereAnyoneCouldFetchThePrivateFiles(): void
    {
        $visit = fn (int $port, string $method = 'GET', array $data = []): Response => new Application($this->base)->handle(Request::create(
            $method, 'https://example.com/', $data, ['Host' => 'example.com'], ['inferno_setup' => str_repeat('a', 32)],
            ['SCRIPT_NAME' => '/public/index.php', 'SERVER_ADDR' => '127.0.0.1', 'SERVER_PORT' => (string) $port],
        ));
        // A web server that hands out every file of the board, storage/ included.
        $server = new LocalWebServer($this->base);
        try {
            $page = $visit($server->port)->content;
            self::assertStringContainsString('Anyone can fetch the board’s private files from the web.', $page);
            self::assertStringContainsString('Fix the missing items above', $page);
            self::assertStringNotContainsString('name="token"', $page);
            self::assertFileDoesNotExist($this->base . '/' . ServerToken::INSTALL, 'There is no token to be found yet.');
            $visit($server->port, 'POST', [...$this->form(withToken: false), '_token' => str_repeat('a', 32)]);
            self::assertFileDoesNotExist($this->base . '/config/local.php');
        } finally {
            $server->stop();
        }

        // One that cannot be asked: the installer goes on, and says where to look.
        $page = $visit($server->port)->content;
        self::assertStringContainsString('The board cannot find out by itself whether its private files can be fetched', $page);
        self::assertStringContainsString('<a href="https://example.com/storage/install-token.txt"', $page);
        self::assertStringContainsString('name="token"', $page);
    }

    public function testEmailsCanBeSetUpRightAway(): void
    {
        $page = $this->request('GET', '/');
        self::assertStringContainsString('name="mail_transport" value="smtp"', $page->content);

        // Through PHP: only the sender is needed.
        $php = ['mail_transport' => 'php', 'mail_from' => 'not an address'];
        $refused = $this->request('POST', '/', [...$this->form(), ...$php]);
        self::assertSame(422, $refused->status);
        self::assertStringContainsString('id="mail_from-error"', $refused->content);

        // Through a mailbox: the board signs in there before it goes on, and shows what the server answers.
        $smtp = ['mail_transport' => 'smtp', 'mail_from' => 'noreply@forum.example.test', 'mail_host' => '127.0.0.1', 'mail_port' => '1', 'mail_encryption' => 'none', 'mail_user' => 'mailer', 'mail_password' => 'a-secret-of-mine'];
        $refused = $this->request('POST', '/', [...$this->form(), ...$smtp]);
        self::assertSame(422, $refused->status);
        self::assertStringContainsString('The mail server did not let the board in: SMTP connection to 127.0.0.1:1 failed', $refused->content);
        self::assertStringNotContainsString('a-secret-of-mine', $refused->content);
        self::assertStringContainsString('id="mail_host-error"', $this->request('POST', '/', [...$this->form(), ...$smtp, 'mail_host' => ' '])->content);
        self::assertFileDoesNotExist($this->base . '/config/local.php');

        [$port, $finish] = FakeSmtpServer::start();
        $done = $this->request('POST', '/', [...$this->form(), ...$smtp, 'mail_port' => (string) $port]);
        self::assertSame(200, $done->status, strip_tags($done->content));
        self::assertStringContainsString("QUIT\r\n", $finish());
        self::assertStringNotContainsString('Set up how the board sends e-mails', $done->content);
        self::assertSame([
            'transport' => 'smtp', 'from_address' => 'noreply@forum.example.test', 'from_name' => 'My Test Community',
            'smtp' => ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'username' => 'mailer', 'password' => 'a-secret-of-mine'],
        ], (require $this->base . '/config/local.php')['mail']);
        self::assertInstanceOf(SmtpTransport::class, new Application($this->base)->container->get(Transport::class));
    }

    public function testWithPhpsMailOnlyTheSenderIsAskedFor(): void
    {
        $this->request('GET', '/');
        self::assertSame(200, $this->request('POST', '/', [...$this->form(), 'mail_transport' => 'php', 'mail_from' => 'noreply@forum.example.test'])->status);
        self::assertSame(['transport' => 'php', 'from_address' => 'noreply@forum.example.test', 'from_name' => 'My Test Community'], (require $this->base . '/config/local.php')['mail']);
        self::assertInstanceOf(PhpMailTransport::class, new Application($this->base)->container->get(Transport::class));
    }

    /** The database chosen is the only one there is afterwards. */
    public function testNoOtherDatabaseIsLeftBehind(): void
    {
        $this->request('GET', '/');
        self::assertSame(200, $this->request('POST', '/', [...$this->form(), 'db_path' => 'storage/another.sqlite'])->status);
        self::assertFileExists($this->base . '/storage/another.sqlite');
        self::assertFileDoesNotExist($this->base . '/storage/inferno.sqlite');
    }

    public function testInstallsIntoAnEmptyServerDatabase(): void
    {
        $engine = TestDatabase::engine();
        if ($engine === 'sqlite') {
            self::markTestSkipped('Runs with INFERNO_TEST_DB=pgsql or INFERNO_TEST_DB=mysql.');
        }
        $credentials = TestDatabase::credentials();
        TestDatabase::dropAllTables(TestDatabase::connect());

        $this->request('GET', '/');
        $server = [
            'db_driver' => $engine,
            'db_host' => $credentials['host'],
            // Empty stands for the usual port of the engine.
            'db_port' => in_array($credentials['port'], [3306, 5432], true) ? '' : (string) $credentials['port'],
            'db_name' => $credentials['database'],
            'db_user' => $credentials['username'],
            'db_password' => $credentials['password'],
        ];
        $refused = $this->request('POST', '/', [...$this->form(), ...$server, 'db_password' => 'not-the-password']);
        self::assertSame(422, $refused->status);
        self::assertStringContainsString('The database could not be reached', $refused->content);
        self::assertStringNotContainsString('not-the-password', $refused->content);

        $done = $this->request('POST', '/', [...$this->form(), ...$server]);
        self::assertSame(200, $done->status, strip_tags($done->content));
        $config = require $this->base . '/config/local.php';
        self::assertSame([$engine, $credentials['port'], $engine === 'pgsql'], [$config['database']['driver'], $config['database']['port'], $config['database']['persistent']]);
        self::assertSame('Owner', TestDatabase::connect()->scalar('SELECT username FROM users WHERE id = 1'));
        self::assertStringContainsString('My Test Community', new Application($this->base)->handle(Request::create('GET', '/'))->content);
    }

    /**
     * @return array<string, string>
     */
    private function form(bool $withToken = true): array
    {
        return [
            ...($withToken ? ['token' => $this->token()] : []),
            'db_driver' => 'sqlite',
            'db_path' => 'storage/inferno.sqlite',
            'title' => 'My Test Community',
            'url' => 'https://forum.example.test/',
            'admin_username' => 'Owner',
            'admin_email' => 'owner@example.test',
            'admin_password' => self::PASSWORD,
            'admin_password_confirmation' => self::PASSWORD,
        ];
    }

    /**
     * @return list<mixed> the board's settings for both
     */
    private static function languageAndZone(Connection $db): array
    {
        return array_map(
            static fn (string $name): mixed => json_decode((string) $db->scalar('SELECT value FROM options WHERE name = ?', [$name])),
            ['default_locale', 'default_timezone'],
        );
    }

    private function token(): string
    {
        return trim((string) file_get_contents($this->base . '/' . ServerToken::INSTALL));
    }

    /**
     * @return array{int, string} the exit code and what the command printed
     */
    private function tokenCommand(): array
    {
        $stream = fopen('php://memory', 'w+');
        $code = new Application($this->base)->container->get(SetupTokenCommand::class)->run(new Input([], false), new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }

    private function sqlite(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->base . '/storage/inferno.sqlite']);
    }
}
