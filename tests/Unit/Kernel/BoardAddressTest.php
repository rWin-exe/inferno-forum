<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Kernel;

use Inferno\Http\Request;
use Inferno\Kernel\BoardAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Where the board is: at the top of a website or in a directory of one. */
final class BoardAddressTest extends TestCase
{
    #[DataProvider('settings')]
    public function testTheSettingSaysWhereItIs(string $url, string $origin, string $path): void
    {
        $address = BoardAddress::of($url);
        self::assertSame([$origin, $path, $origin . $path], [$address->origin, $address->path, $address->url()]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function settings(): iterable
    {
        yield 'a website of its own' => ['https://forum.example', 'https://forum.example', ''];
        yield 'with a slash at its end' => ['https://forum.example/', 'https://forum.example', ''];
        yield 'with a port' => ['http://127.0.0.1:8080', 'http://127.0.0.1:8080', ''];
        yield 'a directory' => ['https://example.com/forum', 'https://example.com', '/forum'];
        yield 'a directory with a slash at its end' => ['https://example.com/forum/', 'https://example.com', '/forum'];
        yield 'further down' => ['https://example.com/a/b', 'https://example.com', '/a/b'];
        yield 'not said' => ['', '', ''];
    }

    /** Before anybody has said it, the web server's name for the script tells. */
    #[DataProvider('requests')]
    public function testARequestTellsWhereTheBoardWasFound(string $target, string $script, string $path): void
    {
        $address = BoardAddress::found(Request::create('GET', 'https://example.com' . $target, server: ['SCRIPT_NAME' => $script]));
        self::assertSame(['https://example.com', $path], [$address->origin, $address->path]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function requests(): iterable
    {
        yield 'public/ is the website' => ['/threads/5', '/index.php', ''];
        yield 'the whole board is in the website, .htaccess adds public/' => ['/threads/5', '/public/index.php', ''];
        yield 'public/ is asked for by name' => ['/public/threads/5', '/public/index.php', '/public'];
        yield 'public/ is a directory of the website' => ['/forum/threads/5', '/forum/index.php', '/forum'];
        yield 'the whole board is in a directory' => ['/forum/threads/5', '/forum/public/index.php', '/forum'];
        yield 'that directory without a slash' => ['/forum', '/forum/public/index.php', '/forum'];
        yield 'further down' => ['/a/b/', '/a/b/public/index.php', '/a/b'];
        yield 'a proxy took the directory away' => ['/threads/5', '/index.php', ''];
        yield 'a directory that only begins alike' => ['/forum2/threads/5', '/forum/index.php', ''];
        yield 'the development server names the address asked for' => ['/a/b', '/a/b', ''];
        yield 'nothing is said' => ['/threads/5', '', ''];
    }

    public function testPathsOnTheBoardLeaveTheDirectoryOut(): void
    {
        $request = static fn (string $target): Request => Request::create('GET', 'https://example.com' . $target)->within('/forum');
        foreach (['/forum' => '/', '/forum/' => '/', '/forum/threads/5' => '/threads/5', '/forum2/x' => '/forum2/x', '/threads/5' => '/threads/5'] as $target => $path) {
            self::assertSame($path, $request($target)->path(), $target);
        }
        self::assertSame('/forum/threads/5?page=2', $request('/forum/threads/5?page=2')->target());
        // Behind a proxy that takes the directory away, readers still see it.
        self::assertSame('/forum/threads/5?page=2', $request('/threads/5?page=2')->target());
        self::assertSame('/threads/5?page=2', Request::create('GET', '/threads/5?page=2')->target());
    }

    public function testAPathInALinkMeansTheBoard(): void
    {
        $address = BoardAddress::of('https://example.com/forum');
        self::assertSame('/forum/pages/rules', $address->link('/pages/rules'));
        foreach (['https://example.com/shop', 'mailto:team@example.com', '//elsewhere.example/', '', '#top'] as $elsewhere) {
            self::assertSame($elsewhere, $address->link($elsewhere));
        }
        self::assertSame('/pages/rules', BoardAddress::of('https://forum.example')->link('/pages/rules'));
    }
}
