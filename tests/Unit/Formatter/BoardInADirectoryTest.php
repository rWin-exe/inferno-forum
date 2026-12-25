<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\FormatOptions;
use Inferno\Formatter\Formatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Links in posts on a board at https://example.com/forum. */
final class BoardInADirectoryTest extends TestCase
{
    #[DataProvider('links')]
    public function testAPathMeansTheBoard(string $written, string $href): void
    {
        $html = new Formatter()->format("[here]({$written})", new FormatOptions(siteHost: 'example.com', directory: '/forum'))->html;
        self::assertStringContainsString('<a href="' . $href . '"', $html);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function links(): iterable
    {
        yield 'a page of the board' => ['/pages/rules#top', '/forum/pages/rules#top'];
        yield 'its front page' => ['/', '/forum/'];
        yield 'the board in full' => ['https://example.com/forum/threads/5', 'https://example.com/forum/threads/5'];
        yield 'the website around it' => ['https://example.com/shop', 'https://example.com/shop'];
        yield 'an address' => ['mailto:team@example.com', 'mailto:team@example.com'];
    }
}
