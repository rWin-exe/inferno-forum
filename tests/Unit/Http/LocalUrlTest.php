<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Http;

use Inferno\Http\LocalUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalUrlTest extends TestCase
{
    #[DataProvider('ownAddresses')]
    public function testPathsOnThisBoardAreFollowed(string $target): void
    {
        self::assertSame($target, LocalUrl::from($target, ''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ownAddresses(): iterable
    {
        yield 'the front page' => ['/'];
        yield 'a page' => ['/threads/5/hello-world'];
        yield 'with a query and a fragment' => ['/threads/5?page=2#post-9'];
        yield 'another address as a value' => ['/login?return=https://elsewhere.example/'];
        yield 'a second slash further on' => ['/a//b'];
    }

    #[DataProvider('foreignAddresses')]
    public function testAnythingElseIsNot(string $target): void
    {
        self::assertSame('', LocalUrl::from($target, ''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignAddresses(): iterable
    {
        yield 'nothing' => [''];
        yield 'another site' => ['https://elsewhere.example/'];
        yield 'another site without a scheme' => ['//elsewhere.example/'];
        yield 'with a backslash, which browsers read as a slash' => ['/\\elsewhere.example/'];
        yield 'with a tab, which browsers drop' => ["/\t/elsewhere.example/"];
        yield 'with a line break, which would start another header' => ["/threads\r\nLocation: https://elsewhere.example/"];
        yield 'with a null byte' => ["/threads\0"];
        yield 'a script' => ['javascript:alert(1)'];
        yield 'a relative path' => ['threads/5'];
    }

    /** A board in a directory of a website: what lies beside it is not the board's. */
    #[DataProvider('addressesBesideTheBoard')]
    public function testABoardInADirectoryKeepsToIt(string $target, bool $own): void
    {
        self::assertSame($own ? $target : '', LocalUrl::from($target, '/forum'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addressesBesideTheBoard(): iterable
    {
        yield 'the board itself' => ['/forum', true];
        yield 'its front page' => ['/forum/', true];
        yield 'with a query' => ['/forum?page=2', true];
        yield 'a page' => ['/forum/threads/5?page=2#post-9', true];
        yield 'dots in a query' => ['/forum/search?q=a/../b', true];
        yield 'the website around it' => ['/', false];
        yield 'another directory' => ['/shop/basket', false];
        yield 'a directory that begins alike' => ['/forum2/threads/5', false];
        yield 'two slashes below it, which are no path on the board' => ['/forum//elsewhere.example/', false];
        yield 'a way out of the directory' => ['/forum/../shop', false];
        yield 'the same, encoded' => ['/forum/%2E%2e/shop', false];
        yield 'the same at the end' => ['/forum/..', false];
        yield 'another site' => ['https://elsewhere.example/forum/', false];
        yield 'another site without a scheme' => ['//elsewhere.example/forum/', false];
    }
}
