<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Links to media on a line of their own are marked with the site and the
 * media's id. Whether they get a player is decided when the message is shown
 * (MessageHtml), and the player is built in the browser after consent.
 */
final class EmbedTest extends FormatterTestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: int}>
     */
    public static function media(): iterable
    {
        yield 'youtube watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', 0];
        yield 'youtube with start' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=1m30s', 'youtube', 'dQw4w9WgXcQ', 90];
        yield 'youtu.be' => ['https://youtu.be/dQw4w9WgXcQ?t=42', 'youtube', 'dQw4w9WgXcQ', 42];
        yield 'youtube shorts' => ['https://youtube.com/shorts/dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', 0];
        yield 'mobile youtube' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', 0];
        yield 'vimeo' => ['https://vimeo.com/76979871', 'vimeo', '76979871', 0];
        yield 'vimeo at a moment' => ['https://vimeo.com/76979871#t=1m2s', 'vimeo', '76979871', 62];
        yield 'vimeo, unlisted' => ['https://vimeo.com/76979871/913062c8ff', 'vimeo', '76979871/913062c8ff', 0];
        yield 'vimeo, unlisted, at a moment' => ['https://vimeo.com/76979871/913062c8ff?share=copy#t=30s', 'vimeo', '76979871/913062c8ff', 30];
        yield 'vimeo player' => ['https://player.vimeo.com/video/76979871?h=913062c8ff', 'vimeo', '76979871/913062c8ff', 0];
        yield 'vimeo player with a broken key' => ['https://player.vimeo.com/video/76979871?h=%22%3E', 'vimeo', '76979871', 0];
        yield 'spotify track' => ['https://open.spotify.com/track/4uLU6hMCjMI75M1A2tKUQC', 'spotify', 'track/4uLU6hMCjMI75M1A2tKUQC', 0];
        yield 'twitch channel' => ['https://www.twitch.tv/Some_Streamer', 'twitch', 'channel/some_streamer', 0];
        yield 'twitch video' => ['https://www.twitch.tv/videos/40464143?t=1h2m3s', 'twitch', 'video/40464143', 3723];
        yield 'twitch clip' => ['https://clips.twitch.tv/IncredulousAbstemiousFennelImGlitch', 'twitch', 'clip/IncredulousAbstemiousFennelImGlitch', 0];
        yield 'twitch clip on its channel' => ['https://m.twitch.tv/some_streamer/clip/IncredulousAbstemiousFennelImGlitch-x_1?t=5', 'twitch', 'clip/IncredulousAbstemiousFennelImGlitch-x_1', 0];
        yield 'soundcloud track' => ['https://soundcloud.com/forss/flickermood', 'soundcloud', 'forss/flickermood', 0];
        yield 'soundcloud playlist' => ['https://soundcloud.com/forss/sets/soulhack?si=abc', 'soundcloud', 'forss/sets/soulhack', 0];
        yield 'peertube' => ['https://tube.example/w/9db9f3f1-9b54-44ed-9e91-461d262d2205?start=1m5s', 'peertube', 'tube.example/9db9f3f1-9b54-44ed-9e91-461d262d2205', 65];
        yield 'peertube with a short id' => ['https://tube.example/w/ktDGTRNCF9dyrUGy97V7gx', 'peertube', 'tube.example/ktDGTRNCF9dyrUGy97V7gx', 0];
        yield 'peertube, older address' => ['https://tube.example/videos/watch/9db9f3f1-9b54-44ed-9e91-461d262d2205', 'peertube', 'tube.example/9db9f3f1-9b54-44ed-9e91-461d262d2205', 0];
        yield 'spotify localised' => ['https://open.spotify.com/intl-de/album/1DFixLWuPkv3KT3TnV35m3', 'spotify', 'album/1DFixLWuPkv3KT3TnV35m3', 0];
    }

    #[DataProvider('media')]
    public function testStandaloneMediaLinksAreMarked(string $url, string $provider, string $id, int $start): void
    {
        $html = $this->html($url);
        $expected = '<p data-link-card data-embed="' . $provider . '" data-embed-id="' . $id . '"'
            . ($start > 0 ? ' data-embed-start="' . $start . '"' : '') . '><a href="';
        self::assertStringStartsWith($expected, $html);
        self::assertStringEndsWith('</a></p>', $html);
        $this->assertSafeHtml($html);
    }

    public function testMediaInQuotesAndSpoilersIsMarkedToo(): void
    {
        foreach (['[spoiler="Ending"]' => '[/spoiler]', '[quote="Bob"]' => '[/quote]'] as $open => $close) {
            $html = $this->html("{$open}\nhttps://youtu.be/dQw4w9WgXcQ\n{$close}");
            self::assertStringContainsString(' data-embed="youtube" data-embed-id="dQw4w9WgXcQ"><a href="', $html);
            $this->assertSafeHtml($html);
        }
    }

    public function testAnExplicitLinkKeepsItsText(): void
    {
        $html = $this->html('[Conference talk](https://youtu.be/dQw4w9WgXcQ)');
        // A player may take its place, a card may not: that would lose the text.
        self::assertStringStartsWith('<p data-embed="youtube" data-embed-id="dQw4w9WgXcQ"><a href="', $html);
        self::assertStringEndsWith('>Conference talk</a></p>', $html);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function notEmbedded(): iterable
    {
        yield 'inside a sentence' => ['Watch https://youtu.be/dQw4w9WgXcQ now'];
        yield 'two links' => ['https://youtu.be/dQw4w9WgXcQ https://youtu.be/dQw4w9WgXcQ'];
        yield 'plain http' => ['http://youtu.be/dQw4w9WgXcQ'];
        yield 'lookalike host' => ['https://youtube.com.example.org/watch?v=dQw4w9WgXcQ'];
        yield 'other host' => ['https://notyoutube.com/watch?v=dQw4w9WgXcQ'];
        yield 'id too long' => ['https://youtu.be/dQw4w9WgXcQx'];
        yield 'markup in id' => ['https://youtu.be/%22%3E%3Cscript%3E'];
        yield 'vimeo channel' => ['https://vimeo.com/channels/staffpicks'];
        yield 'vimeo page of a video' => ['https://vimeo.com/76979871/likes'];
        yield 'spotify artist' => ['https://open.spotify.com/artist/4uLU6hMCjMI75M1A2tKUQC'];
        yield 'twitch page' => ['https://www.twitch.tv/directory'];
        yield 'twitch category' => ['https://www.twitch.tv/directory/category/chess'];
        yield 'soundcloud member' => ['https://soundcloud.com/forss'];
        yield 'soundcloud likes' => ['https://soundcloud.com/forss/likes'];
        yield 'soundcloud page' => ['https://soundcloud.com/discover/sets'];
        yield 'peertube on a port' => ['https://tube.example:9000/w/ktDGTRNCF9dyrUGy97V7gx'];
        yield 'peertube on an address' => ['https://192.0.2.1/w/ktDGTRNCF9dyrUGy97V7gx'];
        yield 'peertube playlist' => ['https://tube.example/w/p/ktDGTRNCF9dyrUGy97V7gx'];
        yield 'list item' => ['- https://youtu.be/dQw4w9WgXcQ'];
        yield 'code' => ['`https://youtu.be/dQw4w9WgXcQ`'];
    }

    #[DataProvider('notEmbedded')]
    public function testOtherLinksStayLinks(string $source): void
    {
        $html = $this->html($source);
        self::assertStringNotContainsString('data-embed', $html);
        $this->assertSafeHtml($html);
    }

    public function testAMediaLinkOnALineOfAParagraphIsMarked(): void
    {
        $html = $this->html("Worth watching:\nhttps://youtu.be/dQw4w9WgXcQ\nEspecially the end.");
        self::assertStringContainsString("<p>Worth watching:</p>\n<p data-link-card data-embed=\"youtube\" data-embed-id=\"dQw4w9WgXcQ\">", $html);
        self::assertStringEndsWith("</p>\n<p>Especially the end.</p>", $html);
        $this->assertSafeHtml($html);
        // In a list a link stays with its text, but may become a player on a line of its own.
        self::assertStringNotContainsString('data-embed', $this->html("- Worth watching:\n  https://youtu.be/dQw4w9WgXcQ"));
    }

    public function testSignaturesAndTextOnlyPlacesNeverEmbed(): void
    {
        self::assertStringNotContainsString('data-embed', $this->html('https://youtu.be/dQw4w9WgXcQ', self::options(inline: true)));
        self::assertStringNotContainsString('data-embed', $this->html('https://youtu.be/dQw4w9WgXcQ', self::options(allowImages: false)));
    }

    public function testEmbedsCountAsLinks(): void
    {
        self::assertSame(1, $this->format('https://youtu.be/dQw4w9WgXcQ')->linkCount);
    }
}
