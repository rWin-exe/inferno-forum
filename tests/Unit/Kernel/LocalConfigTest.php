<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Kernel;

use Inferno\Kernel\Config;
use Inferno\Kernel\Paths;
use Inferno\Support\PhpFile;
use PHPUnit\Framework\TestCase;

/**
 * Where the installation's own settings are kept, and the few settings a
 * container takes from its environment: config/local.php is the default; the
 * container image keeps the file with the board's data, in a volume, and is
 * told about its reverse proxy through INFERNO_TRUSTED_PROXIES.
 */
final class LocalConfigTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-config-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/config', 0o777, true);
        PhpFile::write($this->directory . '/config/app.php', ['url' => 'http://localhost:8080', 'trusted_proxies' => [], 'name' => 'Inferno Forum']);
    }

    protected function tearDown(): void
    {
        foreach (['config/app.php', 'config/local.php', 'data/local.php'] as $file) {
            @unlink($this->directory . '/' . $file);
        }
        foreach (['config', 'data', ''] as $directory) {
            @rmdir($this->directory . '/' . $directory);
        }
    }

    public function testTheSettingsFileIsInConfigUnlessItIsMoved(): void
    {
        self::assertSame('/srv/inferno/config/local.php', new Paths('/srv/inferno/')->localConfig);
        self::assertSame('/srv/inferno/config/local.php', new Paths('/srv/inferno', '')->localConfig, 'An empty variable moves nothing.');
        self::assertSame('/srv/inferno/storage/config/local.php', new Paths('/srv/inferno', 'storage/config/local.php')->localConfig, 'Relative to the installation, like other paths.');
        self::assertSame('/data/local.php', new Paths('/srv/inferno', '/data/local.php')->localConfig);
    }

    public function testPathsAreShownFromTheInstallationWhenTheyAreInIt(): void
    {
        $paths = new Paths('/srv/inferno');
        self::assertSame('storage/config/local.php', $paths->relative('/srv/inferno/storage/config/local.php'));
        self::assertSame('/data/local.php', $paths->relative('/data/local.php'));
        self::assertSame('/srv/inferno-old/config/local.php', $paths->relative('/srv/inferno-old/config/local.php'), 'Only whole directory names count.');
    }

    public function testAMovedFileIsReadAndConfigLocalIsNot(): void
    {
        PhpFile::write($this->directory . '/config/local.php', ['app' => ['name' => 'Left behind in config/']]);
        mkdir($this->directory . '/data');
        PhpFile::write($this->directory . '/data/local.php', ['app' => ['name' => 'Moved']]);

        self::assertSame('Left behind in config/', Config::load($this->directory . '/config')->get('app.name'));
        $moved = Config::load($this->directory . '/config', local: $this->directory . '/data/local.php');
        self::assertSame(['Moved', 'http://localhost:8080'], [$moved->get('app.name'), $moved->get('app.url')]);
        self::assertSame('Inferno Forum', Config::load($this->directory . '/config', local: $this->directory . '/data/missing.php')->get('app.name'));
    }

    public function testTrustedProxiesComeFromTheEnvironment(): void
    {
        self::assertSame([], Config::fromEnvironment([]));
        self::assertSame([], Config::fromEnvironment(['INFERNO_TRUSTED_PROXIES' => '  ']));
        self::assertSame(
            ['app' => ['trusted_proxies' => ['10.0.0.5', '172.16.0.0/12', 'fd00::/8']]],
            Config::fromEnvironment(['INFERNO_TRUSTED_PROXIES' => ' 10.0.0.5, 172.16.0.0/12  fd00::/8,', 'PATH' => '/usr/bin']),
        );

        // Above the installation's file (which belongs to the installation, not to the place it runs), below explicit overrides.
        PhpFile::write($this->directory . '/config/local.php', ['app' => ['trusted_proxies' => ['192.0.2.1']]]);
        $environment = ['INFERNO_TRUSTED_PROXIES' => '172.16.0.0/12'];
        self::assertSame(['172.16.0.0/12'], Config::load($this->directory . '/config', environment: $environment)->get('app.trusted_proxies'));
        self::assertSame(['192.0.2.1'], Config::load($this->directory . '/config')->get('app.trusted_proxies'));
        self::assertSame(['198.51.100.7'], Config::load($this->directory . '/config', ['app' => ['trusted_proxies' => ['198.51.100.7']]], environment: $environment)->get('app.trusted_proxies'));
    }

    public function testTheContainerSaysThatItRunsTheBackgroundTasks(): void
    {
        self::assertSame(['cron' => ['container_interval' => 300]], Config::fromEnvironment(['INFERNO_CRON' => 'on']));
        self::assertSame(['cron' => ['container_interval' => 120]], Config::fromEnvironment(['INFERNO_CRON' => 'On', 'INFERNO_CRON_INTERVAL' => '0120']));
        foreach (['59', '-300', '5m', '', '9999999'] as $invalid) {
            // The entrypoint falls back to 300 seconds for these, and so does the board.
            self::assertSame(['cron' => ['container_interval' => 300]], Config::fromEnvironment(['INFERNO_CRON' => 'yes', 'INFERNO_CRON_INTERVAL' => $invalid]), $invalid);
        }
        foreach (['off', 'no', '0', 'false', ''] as $off) {
            self::assertSame([], Config::fromEnvironment(['INFERNO_CRON' => $off, 'INFERNO_CRON_INTERVAL' => '120']), $off);
        }
        self::assertSame([], Config::fromEnvironment(['INFERNO_CRON_INTERVAL' => '120']), 'Outside the container nothing is said.');
    }

    public function testSecretsAreWrittenWithTheirPermissionsFromTheStart(): void
    {
        $file = $this->directory . '/data/local.php';
        $previous = umask(0o000);
        try {
            PhpFile::write($file, ['app' => ['key' => 'secret']], 0o640);
        } finally {
            umask($previous);
        }
        self::assertSame('640', substr(sprintf('%o', fileperms($file)), -3));
        self::assertSame(['app' => ['key' => 'secret']], require $file);
        self::assertSame(['local.php'], array_values(array_diff(scandir($this->directory . '/data') ?: [], ['.', '..'])), 'No temporary file is left.');

        PhpFile::write($file, ['app' => ['key' => 'renewed']], 0o640);
        self::assertSame('640', substr(sprintf('%o', fileperms($file)), -3));
    }
}
