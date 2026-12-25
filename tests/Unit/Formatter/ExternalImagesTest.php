<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\ExternalImages;
use Inferno\Formatter\FormatOptions;

/**
 * How images from other sites are rendered: straight from the site, through
 * the board's proxy, as a link that becomes the image after consent, or as
 * a plain link. Images on the board's own host always stay as they are.
 */
final class ExternalImagesTest extends FormatterTestCase
{
    private static function mode(ExternalImages $mode, bool $withProxy = true): FormatOptions
    {
        $base = self::options();
        return new FormatOptions(
            memberUrl: $base->memberUrl,
            postUrl: $base->postUrl,
            attachment: $base->attachment,
            siteHost: $base->siteHost,
            externalImages: $mode,
            imageProxy: $withProxy ? static fn (string $url): string => '/proxy/image?u=' . rawurlencode($url) . '&s=sig' : null,
        );
    }

    public function testDirectImagesLoadFromTheSiteWithoutReferrer(): void
    {
        $html = $this->html('![A cat](https://img.example/cat.png "Title")');
        self::assertSame('<p><img src="https://img.example/cat.png" alt="A cat" title="Title" loading="lazy" decoding="async" referrerpolicy="no-referrer"></p>', $html);
        $this->assertSafeHtml($html);
    }

    public function testProxiedImagesComeFromTheBoard(): void
    {
        $html = $this->html('![A cat](https://img.example/cat.png?size=2&x="y")', self::mode(ExternalImages::Proxy));
        self::assertSame('<p><img src="/proxy/image?u=https%3A%2F%2Fimg.example%2Fcat.png%3Fsize%3D2%26x%3D%2522y%2522&amp;s=sig" alt="A cat" loading="lazy" decoding="async"></p>', $html);
        $this->assertSafeHtml($html);
    }

    public function testImagesOnTheBoardStayAsTheyAre(): void
    {
        foreach ([ExternalImages::Proxy, ExternalImages::Consent, ExternalImages::Links] as $mode) {
            $html = $this->html('![Logo](https://forum.example/data/logo.png)', self::mode($mode));
            self::assertStringContainsString('<img src="https://forum.example/data/logo.png" alt="Logo"', $html, $mode->value);
        }
    }

    public function testWithoutAProxyImagesBecomeLinks(): void
    {
        $html = $this->html('![A cat](https://img.example/cat.png)', self::mode(ExternalImages::Proxy, withProxy: false));
        self::assertSame('<p><a href="https://img.example/cat.png" rel="nofollow ugc noopener">A cat</a></p>', $html);
    }

    public function testConsentKeepsALinkThatTheBrowserCanTurnIntoTheImage(): void
    {
        $html = $this->html('See ![A "cat"](https://img.example/cat.png "Hi") here', self::mode(ExternalImages::Consent));
        self::assertSame(
            '<p>See <span class="ext-image" data-image="https://img.example/cat.png" data-image-host="img.example" data-image-alt="A &quot;cat&quot;" title="Hi">'
            . '<a href="https://img.example/cat.png" rel="nofollow ugc noopener">A &quot;cat&quot;</a></span> here</p>',
            $html,
        );
        $this->assertSafeHtml($html);

        // Without a description the link shows the address.
        self::assertStringContainsString('>https://img.example/cat.png</a></span>', $this->html('![](https://img.example/cat.png)', self::mode(ExternalImages::Consent)));
    }

    public function testConsentInsideALinkAddsNoSecondLink(): void
    {
        $html = $this->html('[![Badge](https://img.example/badge.svg)](https://project.example)', self::mode(ExternalImages::Consent));
        self::assertSame(
            '<p><a href="https://project.example/" rel="nofollow ugc noopener"><span class="ext-image ext-image--linked" data-image="https://img.example/badge.svg" data-image-host="img.example" data-image-alt="Badge">Badge</span></a></p>',
            $html,
        );
        $this->assertSafeHtml($html);
    }

    public function testLinksModeShowsLinks(): void
    {
        self::assertSame(
            '<p><a href="https://img.example/cat.png" rel="nofollow ugc noopener" title="T">A cat</a></p>',
            $this->html('![A cat](https://img.example/cat.png "T")', self::mode(ExternalImages::Links)),
        );
        // Inside a link, only the description remains.
        self::assertSame(
            '<p><a href="https://project.example/" rel="nofollow ugc noopener">Badge</a></p>',
            $this->html('[![Badge](https://img.example/badge.svg)](https://project.example)', self::mode(ExternalImages::Links)),
        );
    }

    public function testEveryModeCountsTheImageForTheSpamChecks(): void
    {
        foreach (ExternalImages::cases() as $mode) {
            self::assertSame(1, $this->format('![x](https://img.example/x.png)', self::mode($mode))->linkCount, $mode->value);
        }
    }

    public function testUnsafeAddressesAreNeverImages(): void
    {
        foreach (ExternalImages::cases() as $mode) {
            foreach (['javascript:alert(1)', 'data:image/png;base64,AAAA', '//evil.example/x.png', 'https://user:pw@img.example/x.png'] as $url) {
                $html = $this->html('![x](' . $url . ')', self::mode($mode));
                self::assertStringNotContainsString('<img', $html, $mode->value . ' ' . $url);
                self::assertStringNotContainsString('data-image=', $html, $mode->value . ' ' . $url);
                $this->assertSafeHtml($html);
            }
        }
    }
}
