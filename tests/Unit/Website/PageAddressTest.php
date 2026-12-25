<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Website;

use Inferno\Website\PageAddress;
use Inferno\Website\WebsitePages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageAddressTest extends TestCase
{
    /** @return iterable<string, array{string, string|null}> */
    public static function addresses(): iterable
    {
        yield 'as it is' => ['https://blog.example/2026/first-post', 'https://blog.example/2026/first-post'];
        yield 'the start page' => ['https://blog.example', 'https://blog.example/'];
        yield 'upper case and the usual port' => ['HTTPS://Blog.Example:443/Post', 'https://blog.example/Post'];
        yield 'another port' => ['http://blog.example:8080/post', 'http://blog.example:8080/post'];
        yield 'a place on the page' => ['https://blog.example/post#comments', 'https://blog.example/post'];
        yield 'followed readers' => ['https://blog.example/post?utm_source=news&utm_medium=mail&fbclid=abc&gclid=1', 'https://blog.example/post'];
        yield 'parameters the page needs' => ['https://blog.example/?p=12&utm_campaign=x&lang=de', 'https://blog.example/?p=12&lang=de'];
        yield 'an international name' => ['https://bücher.example/lesen', 'https://xn--bcher-kva.example/lesen'];
        yield 'dots in the path' => ['https://blog.example/a/../b', 'https://blog.example/b'];
        yield 'spaces around it' => ["  https://blog.example/post\n", 'https://blog.example/post'];
        yield 'no address' => ['first-post', null];
        yield 'nothing' => ['', null];
        yield 'another scheme' => ['javascript:alert(1)', null];
        yield 'a file' => ['file:///etc/passwd', null];
        yield 'with a name and password' => ['https://ember:secret@blog.example/post', null];
        yield 'far too long' => ['https://blog.example/' . str_repeat('a', 1000), null];
    }

    #[DataProvider('addresses')]
    public function testAPageHasOneAddress(string $given, ?string $address): void
    {
        self::assertSame($address, PageAddress::of($given));
        if ($address !== null) {
            self::assertSame($address, PageAddress::of($address));
        }
    }

    public function testTheWebsiteOfAPage(): void
    {
        self::assertSame('https://blog.example', PageAddress::origin('https://blog.example/post?p=1#x'));
        self::assertSame('http://blog.example:8080', PageAddress::origin('http://BLOG.example:8080/'));
        self::assertSame('https://blog.example', PageAddress::origin('https://blog.example:443'));
        self::assertNull(PageAddress::origin('blog.example'));
        self::assertNull(PageAddress::origin('ftp://blog.example/'));
        self::assertNull(PageAddress::origin('https://ember@blog.example/'));
    }

    public function testReadersKnowAWebsiteByItsName(): void
    {
        self::assertSame('blog.example', WebsitePages::host('https://www.blog.example/post?p=1'));
        self::assertSame('blog.example:8080', WebsitePages::host('http://blog.example:8080/'));
    }
}
