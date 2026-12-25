<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\System;

use Inferno\Http\Request;
use Inferno\Kernel\Paths;
use Inferno\System\PrivateFiles;
use Inferno\System\Reach;
use Inferno\Tests\Support\LocalWebServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The board asks its own web server whether it hands out private files. Two
 * play that part here: one that does, one that knows public/ only.
 */
final class PrivateFilesTest extends TestCase
{
    private static string $board = '';
    /** @var array<string, LocalWebServer> */
    private static array $servers = [];

    public static function setUpBeforeClass(): void
    {
        self::$board = sys_get_temp_dir() . '/inferno-test-reach-' . bin2hex(random_bytes(6));
        mkdir(self::$board . '/website/forum/storage/cache', 0o777, true);
        mkdir(self::$board . '/website/forum/public', 0o777, true);
        mkdir(self::$board . '/careful/forum', 0o777, true);
        foreach (['careless' => 'website', 'careful' => 'careful'] as $name => $directory) {
            self::$servers[$name] = new LocalWebServer(self::$board . '/' . $directory);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            $server->stop();
        }
        self::$servers = [];
        foreach (['website/forum/storage/cache', 'website/forum/storage', 'website/forum/public', 'website/forum', 'website', 'careful/forum', 'careful', ''] as $directory) {
            if (self::$board !== '' && is_dir(self::$board . '/' . $directory)) {
                rmdir(self::$board . '/' . $directory);
            }
        }
    }

    #[DataProvider('webServers')]
    public function testItFindsOutWhatTheWebServerHandsOut(string $server, Reach $reach): void
    {
        self::assertSame($reach, $this->check(['SERVER_PORT' => (string) self::$servers[$server]->port]));
        self::assertSame([], glob(self::$board . '/website/forum/storage/cache/*'), 'The file is gone again.');
    }

    /**
     * @return iterable<string, array{string, Reach}>
     */
    public static function webServers(): iterable
    {
        yield 'one that serves the whole board' => ['careless', Reach::Exposed];
        yield 'one that does not' => ['careful', Reach::Hidden];
    }

    /** Where public/ is the website, or a directory of it, there is nothing to ask. */
    public function testWithoutPublicInItsAddressTheRestHasNone(): void
    {
        $port = (string) self::$servers['careless']->port;
        self::assertSame(Reach::Hidden, $this->check(['SERVER_PORT' => $port, 'SCRIPT_NAME' => '/index.php']));
        self::assertSame(Reach::Hidden, $this->check(['SERVER_PORT' => $port, 'SCRIPT_NAME' => '/forum/index.php']));
        self::assertNull($this->files()->address($this->request(['SCRIPT_NAME' => '/forum/index.php']), 'storage/install-token.txt'));
        self::assertSame('https://example.com/forum/storage/install-token.txt', $this->files()->address($this->request([]), 'storage/install-token.txt'));
        self::assertSame('https://example.com/storage/install-token.txt', $this->files()->address($this->request(['SCRIPT_NAME' => '/public/index.php']), 'storage/install-token.txt'));
    }

    /** It never guesses: a web server that cannot be asked leaves the question open. */
    public function testWhatItCannotFindOutItSays(): void
    {
        $port = (string) self::$servers['careless']->port;
        self::assertSame(Reach::Unknown, $this->check(['SERVER_PORT' => $port, 'SERVER_ADDR' => '']));
        self::assertSame(Reach::Unknown, $this->check(['SERVER_PORT' => '']));
        // Nobody listens there, or somebody who speaks no HTTP.
        self::assertSame(Reach::Unknown, $this->check(['SERVER_PORT' => '1']));
        // A name no web server would have been asked for.
        self::assertSame(Reach::Unknown, $this->check(['SERVER_PORT' => $port], 'example.com/../elsewhere'));
    }

    /** @param array<string, string> $server */
    private function check(array $server, string $host = 'example.com'): Reach
    {
        return $this->files()->check($this->request($server, $host));
    }

    private function files(): PrivateFiles
    {
        return new PrivateFiles(new Paths(self::$board . '/website/forum'));
    }

    /** @param array<string, string> $server */
    private function request(array $server, string $host = 'example.com'): Request
    {
        return Request::create('GET', 'https://example.com/forum/', headers: ['Host' => $host], server: ['SCRIPT_NAME' => '/forum/public/index.php', 'SERVER_ADDR' => '127.0.0.1', 'SERVER_PORT' => '80', ...$server]);
    }
}
