<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Appearance;

use Inferno\Appearance\AccentPalette;
use Inferno\Appearance\CssColor;
use Inferno\Appearance\Oklch;
use Inferno\Appearance\SurfacePalette;
use Inferno\Appearance\SurfaceTone;
use Inferno\Appearance\Theme;
use PHPUnit\Framework\TestCase;

/**
 * Whatever colour an administrator picks, every accent pairing stays readable,
 * and the colour is changed only where it has to be.
 */
final class AccentPaletteTest extends TestCase
{
    public function testTheColourMathMatchesKnownValues(): void
    {
        // sRGB red is oklch(0.628 0.2577 29.23) (CSS Color 4 examples).
        $red = new Oklch(0.62796, 0.25768, 29.2339)->linearSrgb();
        self::assertEqualsWithDelta([1.0, 0.0, 0.0], $red, 0.001);
        self::assertEqualsWithDelta(1.0, new Oklch(1, 0, 0)->luminance(), 0.0001);
        self::assertEqualsWithDelta(21.0, Oklch::contrast(new Oklch(1, 0, 0), new Oklch(0, 0, 0)), 0.001);
        self::assertFalse(new Oklch(0.565, 0.4, 140)->inSrgbGamut());
        self::assertTrue(new Oklch(0.565, 0.4, 140)->inGamut()->inSrgbGamut());
    }

    public function testTheBuiltInColoursPassTheSameChecks(): void
    {
        $palette = AccentPalette::builtIn();
        self::assertNull($palette->colour);
        self::assertGreaterThanOrEqual(AccentPalette::MIN_CONTRAST, $palette->minimumContrast());
        self::assertCount(6, $palette->checks);
    }

    public function testColoursTypedAsHexAreReadBackExactly(): void
    {
        for ($i = 0; $i < 4096; $i++) {
            $hex = sprintf('#%02x%02x%02x', ($i >> 8) * 17, (($i >> 4) & 15) * 17, ($i & 15) * 17);
            self::assertSame($hex, Oklch::fromHex($hex)->hex());
        }
        // sRGB red, as in the CSS Color 4 examples.
        $red = Oklch::fromHex('#ff0000');
        self::assertEqualsWithDelta([0.62796, 0.25768, 29.2339], [$red->lightness, $red->chroma, $red->hue], 0.001);

        self::assertSame('#2f6fdb', CssColor::hex('#2F6FDB'));
        self::assertSame('#aabbcc', CssColor::hex(' abc '));
        foreach (['', '#12345', '#ggg', 'red', 'rgb(0, 0, 0)', '#2f6fdb;}', "#2f6fdb\n#ffffff"] as $wrong) {
            self::assertNull(CssColor::hex($wrong), $wrong);
        }
    }

    public function testAnyColourGivesReadableColoursOnEveryBackgroundTone(): void
    {
        foreach (SurfaceTone::cases() as $tone) {
            for ($i = 0; $i < 4096; $i += 7) {
                $hex = sprintf('#%02x%02x%02x', ($i >> 8) * 17, (($i >> 4) & 15) * 17, ($i & 15) * 17);
                $palette = AccentPalette::forColour($hex, SurfacePalette::forTone($tone, Theme::surfaceHue($hex)));
                self::assertGreaterThanOrEqual(AccentPalette::MIN_CONTRAST, $palette->minimumContrast(), "{$hex} on {$tone->value}");
                foreach ($palette->colours as $name => $pair) {
                    self::assertTrue($pair['light']->inSrgbGamut() && $pair['dark']->inSrgbGamut(), "{$name} of {$hex}");
                }
            }
        }
    }

    public function testAChosenColourIsKeptWhereverTextOnItCanBeRead(): void
    {
        // Every ready-made colour fills light buttons exactly as offered.
        foreach (AccentPalette::PRESETS as $name => $hex) {
            $palette = AccentPalette::forColour($hex);
            self::assertSame($hex, $palette->colours['--accent']['light']->hex(), $name);
            self::assertSame($hex, $palette->colour);
            self::assertNotContains(['part' => 'buttons', 'theme' => 'light', 'colour' => $hex], $palette->notes);
        }
        // A blue keeps white text; a yellow keeps its colour and takes dark text instead of turning brown.
        $blue = AccentPalette::forColour('#2f6fdb');
        self::assertGreaterThan(0.9, $blue->colours['--on-accent']['light']->lightness);
        $yellow = AccentPalette::forColour('#ffd60a');
        self::assertSame('#ffd60a', $yellow->colours['--accent']['light']->hex());
        self::assertSame('#ffd60a', $yellow->colours['--accent']['dark']->hex());
        self::assertLessThan(0.3, $yellow->colours['--on-accent']['light']->lightness);
        // Yellow links on a white page cannot be read: they are darkened, and the report says so.
        $link = $yellow->colours['--accent-text']['light'];
        self::assertLessThan(0.6, $link->lightness);
        self::assertSame([['part' => 'links', 'theme' => 'light', 'colour' => $link->hex()]], $yellow->notes);
        // A dark navy would vanish on the dark page: lighter there, and said so.
        $navy = AccentPalette::forColour('#1a237e');
        self::assertSame('#1a237e', $navy->colours['--accent']['light']->hex());
        self::assertGreaterThan(0.6, $navy->colours['--accent']['dark']->lightness);
        self::assertContains('dark', array_column($navy->notes, 'theme'));
        // A grey keeps grey tints, and a tinted background stays with the ember's hue.
        $slate = AccentPalette::forColour('#808080');
        self::assertLessThan(0.001, $slate->colours['--accent-soft']['light']->chroma);
        self::assertSame(-1, Theme::surfaceHue('#808080'));
    }

    public function testTheStylesheetSetsEveryAccentToken(): void
    {
        $css = Theme::of('#0c7d72')->css();
        foreach (['--accent', '--accent-strong', '--accent-soft', '--accent-softer', '--accent-text', '--on-accent', '--accent-gradient', '--ring'] as $token) {
            self::assertMatchesRegularExpression('/^  ' . preg_quote($token, '/') . ': .+;$/m', $css);
        }
        self::assertStringContainsString('accent #0c7d72', $css);
        self::assertStringContainsString('--accent: light-dark(' . Oklch::fromHex('#0c7d72')->css() . ', oklch(', $css);
    }
}
