<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Kernel;

use Inferno\Kernel\Config;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * A container is configured through INFERNO_* variables, each also as
 * NAME_FILE naming a file that holds the value (a Docker or Kubernetes
 * secret).
 */
final class EnvironmentConfigTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-env-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testVariablesBecomeSettingsOfTheirType(): void
    {
        $items = Config::fromEnvironment([
            'INFERNO_URL' => ' https://forum.example.test ',
            'INFERNO_DB_DRIVER' => 'pgsql',
            'INFERNO_DB_HOST' => 'db',
            'INFERNO_DB_PORT' => '5433',
            'INFERNO_DB_PASSWORD' => ' spaces count ',
            'INFERNO_DB_PERSISTENT' => 'on',
            'INFERNO_REDIS_TLS' => 'no',
            'INFERNO_S3_PATH_STYLE' => 'false',
            'INFERNO_SMTP_HOST' => '',
            'UNRELATED' => 'x',
        ]);
        self::assertSame('https://forum.example.test', $items['app']['url'] ?? null);
        self::assertSame(['driver' => 'pgsql', 'host' => 'db', 'port' => 5433, 'password' => ' spaces count ', 'persistent' => true], $items['database'] ?? null);
        self::assertFalse($items['cache']['redis']['tls'] ?? null);
        self::assertFalse($items['storage']['s3']['path_style'] ?? null);
        self::assertArrayNotHasKey('mail', $items, 'An empty variable counts as not set.');

        // They win over the settings file, and leave the rest of it alone.
        file_put_contents($this->directory . '/local.php', "<?php return ['database' => ['driver' => 'sqlite', 'database' => 'x.sqlite'], 'app' => ['url' => 'http://old.test', 'key' => 'k']];");
        $config = Config::load($this->directory, local: $this->directory . '/local.php', environment: ['INFERNO_DB_DRIVER' => 'mysql', 'INFERNO_URL' => 'https://new.test']);
        self::assertSame(['mysql', 'x.sqlite', 'https://new.test', 'k'], [$config->get('database.driver'), $config->get('database.database'), $config->get('app.url'), $config->get('app.key')]);
    }

    public function testSecretsCanComeFromFiles(): void
    {
        file_put_contents($this->directory . '/password', "s3cret value\n");
        $items = Config::fromEnvironment(['INFERNO_DB_PASSWORD_FILE' => $this->directory . '/password']);
        self::assertSame('s3cret value', $items['database']['password'] ?? null, 'Without the line break at the end.');
        self::assertSame(['INFERNO_DB_PASSWORD_FILE'], Config::environmentNames(['INFERNO_DB_PASSWORD_FILE' => $this->directory . '/password']));
    }

    public function testMistakesNameTheVariableButNeverTheValue(): void
    {
        file_put_contents($this->directory . '/password', 'from-file');
        foreach ([
            [['INFERNO_DB_PORT' => '54x'], 'INFERNO_DB_PORT must be a whole number.'],
            [['INFERNO_REDIS_TLS' => 'maybe'], 'INFERNO_REDIS_TLS must be on or off.'],
            [['INFERNO_DB_PASSWORD' => 'typed', 'INFERNO_DB_PASSWORD_FILE' => $this->directory . '/password'], 'Set INFERNO_DB_PASSWORD or INFERNO_DB_PASSWORD_FILE, not both.'],
            [['INFERNO_DB_PASSWORD_FILE' => $this->directory . '/missing'], 'INFERNO_DB_PASSWORD_FILE names ' . $this->directory . '/missing, which cannot be read.'],
        ] as [$environment, $message]) {
            try {
                Config::fromEnvironment($environment);
                self::fail('Accepted: ' . json_encode($environment));
            } catch (InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
                self::assertStringNotContainsString('typed', $e->getMessage());
            }
        }
    }

    public function testEveryVariableNamesASettingThatExists(): void
    {
        $defaults = Config::load(dirname(__DIR__, 3) . '/config', local: '/nonexistent/local.php');
        foreach (Config::ENVIRONMENT as $name => [$key, $type]) {
            self::assertMatchesRegularExpression('/^INFERNO_[A-Z0-9_]+$/', $name);
            self::assertTrue($defaults->get($key, 'missing') !== 'missing', "{$name}: {$key} is no setting of config/*.php");
            self::assertContains($type, ['string', 'int', 'bool', 'secret']);
        }
    }
}
