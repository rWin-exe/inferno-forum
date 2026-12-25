<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/FormatterTestCase.php';

/**
 * Adversarial input must never produce executable markup, dangerous URLs,
 * inline styles, ids, or HTML that a browser would restructure.
 */
final class XssTest extends FormatterTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function vectors(): iterable
    {
        $vectors = [
            // Raw HTML (OWASP cheat sheet classics)
            '<script>alert(1)</script>',
            '<SCRIPT SRC=http://xss.rocks/xss.js></SCRIPT>',
            '<img src=x onerror=alert(1)>',
            '<IMG SRC=JaVaScRiPt:alert(\'XSS\')>',
            '<img src="javascript:alert(\'XSS\')">',
            '<svg onload=alert(1)>',
            '<svg><script>alert(1)</script></svg>',
            '<iframe src="javascript:alert(1)"></iframe>',
            '<BODY ONLOAD=alert(\'XSS\')>',
            '<STYLE>@import\'http://evil.example/xss.css\';</STYLE>',
            '<div style="background-image: url(javascript:alert(1))">x</div>',
            '<META HTTP-EQUIV="refresh" CONTENT="0;url=javascript:alert(1);">',
            '<object data="javascript:alert(1)"></object>',
            '<embed src="data:text/html,<script>alert(1)</script>">',
            '<a href="javascript:alert(1)">x</a>',
            '<a href="&#106;avascript:alert(1)">x</a>',
            '<<script>alert(1)//<</script>',
            '<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>',
            '<noscript><p title="</noscript><img src=x onerror=alert(1)>">',
            '<details open ontoggle=alert(1)>',
            '<form action="javascript:alert(1)"><button>x</button></form>',
            '<base href="javascript:/a/">',
            '"><script>alert(1)</script>',
            '\'><img src=x onerror=alert(1)>',
            '</p><script>alert(1)</script><p>',
            '<!--<img src="--><img src=x onerror=alert(1)//">',
            '<![CDATA[<script>alert(1)</script>]]>',

            // Markdown link destinations
            '[x](javascript:alert(1))',
            '[x](JaVaScRiPt:alert(1))',
            "[x](java\tscript:alert(1))",
            "[x](java\nscript:alert(1))",
            '[x](&#106;avascript:alert(1))',
            '[x](&#x6A;avascript:alert(1))',
            '[x](javascript&colon;alert(1))',
            '[x](jav&#x09;ascript:alert(1))',
            '[x](&#0000106&#0000097&#0000118&#0000097&#0000115&#0000099&#0000114&#0000105&#0000112&#0000116&#0000058alert(1))',
            '[x]( javascript:alert(1))',
            "[x](\x01javascript:alert(1))",
            "[x](java\u{200B}script:alert(1))",
            '[x](javascript://%0aalert(1))',
            '[x](<javascript:alert(1)>)',
            '[x](vbscript:msgbox(1))',
            '[x](data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==)',
            '[x](file:///etc/passwd)',
            '[x](//evil.example)',
            '[x](/\\evil.example)',
            '[x](\\\\evil.example)',
            '[x](https://user:pass@evil.example)',
            '[x](https://example.com" onclick="alert(1))',
            '[x](https://example.com "title\" onmouseover=\"alert(1)")',
            '[x](https://example.com \'a\' onclick=alert(1))',
            '[x"><script>alert(1)</script>](https://example.com)',
            '[x](https://example.com/"><img src=x onerror=alert(1)>)',
            '*[x](javascript:alert(1))*',
            '[![x](https://i.example/x.png)](javascript:alert(1))',
            '[a](https://a.example)[b](javascript:alert(1))',
            '[[x](javascript:alert(1))](https://a.example)',

            // Images
            '![x](javascript:alert(1))',
            '![x](data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+)',
            '![x](data:image/png;base64,AAAA)',
            '![x" onerror="alert(1)](https://i.example/a.png)',
            '![x](https://i.example/a.png" onerror="alert(1))',
            '![x](//evil.example/a.png)',

            // Autolinks
            '<javascript:alert(1)>',
            '<https://example.com/"onmouseover="alert(1)>',
            'https://example.com/<script>alert(1)</script>',
            'www.example.com/"><img src=x onerror=alert(1)>',
            'http://example.com/?q="><script>alert(1)</script>',
            'https://example.com/`onclick=alert(1)`',

            // Forum blocks
            "[quote=\"x\\\" onclick=alert(1)\"]\ntext\n[/quote]",
            "[quote=\"<script>alert(1)</script>\" post=1]\nx\n[/quote]",
            "[quote=x\" onclick=\"alert(1) post=1]\nx\n[/quote]",
            "[quote=\"a\" post=1 onclick=alert(1)]\nx\n[/quote]",
            "[spoiler=\"<img src=x onerror=alert(1)>\"]\nx\n[/spoiler]",
            "[spoiler=</summary><script>alert(1)</script>]\nx\n[/spoiler]",
            "[quote]\n[quote]\n<script>alert(1)</script>",
            "[spoiler]\n<img src=x onerror=alert(1)>",
            "[attach=1\"><script>]",

            // Code, mentions, emoji
            "```\"><script>alert(1)</script>\nx\n```",
            "```javascript onload=alert(1)\nx\n```",
            '`<script>alert(1)</script>`',
            '@"<script>alert(1)</script>"',
            '@"bob" onclick="alert(1)"',
            ':<script>:',

            // Containers wrapping HTML
            '||<script>alert(1)</script>||',
            '> <script>alert(1)</script>',
            str_repeat('>', 30) . '<img src=x onerror=alert(1)>',
            '- <img src=x onerror=alert(1)>',
            "| <script> | b |\n|---|---|\n| <img onerror=alert(1)> | c |",
            "| a |\n|---|\n| [x](javascript:alert(1)) |",
            '# <svg onload=alert(1)>',
            '***<script>alert(1)</script>***',

            // Unicode tricks
            "[safe\u{202E}gnp.exe](https://a.example)",
            "\u{FEFF}<script>alert(1)</script>",
            "＜script＞alert(1)＜/script＞",
            "<scr\u{0000}ipt>alert(1)</script>",
        ];

        foreach ($vectors as $i => $vector) {
            yield sprintf('#%02d %s', $i + 1, mb_substr(preg_replace('/\s+/', ' ', $vector) ?? $vector, 0, 50)) => [$vector];
        }
    }

    #[DataProvider('vectors')]
    public function testVectorIsNeutralised(string $vector): void
    {
        foreach ([self::options(), self::options(inline: true), self::options(allowImages: false)] as $options) {
            $html = $this->html($vector, $options);
            $this->assertSafeHtml($html, $vector);
            self::assertDoesNotMatchRegularExpression('/<script/i', $html, $vector);
            self::assertStringNotContainsString('javascript:', strtolower(html_entity_decode(implode(' ', $this->urlAttributes($html)))), $vector);
        }
    }

    public function testVectorCountMeetsTheBar(): void
    {
        self::assertGreaterThanOrEqual(60, iterator_count(self::vectors()));
    }

    public function testRawHtmlIsShownAsText(): void
    {
        self::assertSame('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', $this->html('<script>alert(1)</script>'));
    }

    public function testEntityEncodedSchemeIsRejected(): void
    {
        self::assertSame('<p>x</p>', $this->html('[x](&#106;avascript:alert(1))'));
        self::assertSame('<p>x</p>', $this->html('[x](javascript&colon;alert(1))'));
    }

    /**
     * Dot segments must not resolve a relative link into a scheme-relative
     * "//host" link (which browsers send to another site).
     *
     * @return iterable<string, array{string}>
     */
    public static function dotSegmentLinks(): iterable
    {
        foreach (['/.//example.org/phish', '/..//example.org/x', '/%2e//example.org/x', '/x/..//example.org/x', '/.\\example.org/x',
            '&#47;&#46;/&sol;example.org/x', '/./%2e//example.org', '/a/../..//example.org'] as $target) {
            yield $target => [$target];
        }
    }

    #[DataProvider('dotSegmentLinks')]
    public function testDotSegmentsCannotProduceOffSiteLinks(string $target): void
    {
        foreach (["[looks internal]({$target})", "<{$target}>", "![img]({$target})"] as $source) {
            foreach ([self::options(), self::options(inline: true), self::options(allowImages: false)] as $options) {
                $html = $this->html($source, $options);
                self::assertStringNotContainsString('="//', $html, $source);
                foreach ($this->urlAttributes($html) as $url) {
                    // Whatever survives must be a path on this site, never "//host".
                    $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5);
                    self::assertMatchesRegularExpression('~^/(?![/\\\\])~', $url, "{$source} => {$html}");
                }
            }
        }
    }

    public function testOrdinaryRelativeLinksStayInternal(): void
    {
        self::assertSame('<p><a href="/threads/1/hello?page=2#post-3">x</a></p>', $this->html('[x](/threads/1/hello?page=2#post-3)'));
        self::assertSame('<p><a href="/members/2">x</a></p>', $this->html('[x](/forums/../members/2)'));
    }

    public function testTitleAttributeCannotBreakOut(): void
    {
        $html = $this->html('[x](https://example.com "a\" onmouseover=\"alert(1)")');
        self::assertSame('<p><a href="https://example.com/" rel="nofollow ugc noopener" title="a&quot; onmouseover=&quot;alert(1)">x</a></p>', $html);
    }

    public function testQuotesInsideUrlArePercentEncoded(): void
    {
        $html = $this->html('<https://example.com/"onmouseover="alert(1)>');
        self::assertStringContainsString('href="https://example.com/%22onmouseover=%22alert(1)"', $html);
    }

    public function testIdnHostIsRenderedAsPunycode(): void
    {
        // Cyrillic "а" in "аpple.com": the href exposes the homograph.
        $html = $this->html("[apple](https://\u{0430}pple.com)");
        self::assertStringContainsString('href="https://xn--pple-43d.com/"', $html);
    }

    public function testBidiOverridesAreStripped(): void
    {
        self::assertStringNotContainsString("\u{202E}", $this->html("[safe\u{202E}gnp.exe](https://a.example)"));
    }

    public function testCheckerRejectsUnsafeMarkup(): void
    {
        foreach ([
            '<p onclick="x">a</p>',
            '<a href="javascript:alert(1)">a</a>',
            '<img src="data:image/png;base64,AAAA" alt="">',
            '<p><div class="x">restructured</div></p>',
            '<p style="color:red">a</p>',
            '<iframe></iframe>',
            '<span id="clobber">a</span>',
        ] as $unsafe) {
            try {
                $this->assertSafeHtml($unsafe);
            } catch (AssertionFailedError) {
                continue;
            }
            self::fail("The safety checker accepted unsafe markup: {$unsafe}");
        }
    }

    /**
     * @return list<string>
     */
    private function urlAttributes(string $html): array
    {
        preg_match_all('/\s(?:href|src)="([^"]*)"/i', $html, $matches);
        return $matches[1];
    }
}
