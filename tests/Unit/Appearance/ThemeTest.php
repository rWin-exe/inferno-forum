<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Appearance;

use Inferno\Appearance\CornerStyle;
use Inferno\Appearance\Oklch;
use Inferno\Appearance\SurfacePalette;
use Inferno\Appearance\SurfaceTone;
use Inferno\Appearance\Theme;
use PHPUnit\Framework\TestCase;

/**
 * Background tones and corners: whatever an administrator combines, text
 * stays as readable as in the built-in look, and the stylesheet holds only
 * what differs from it.
 */
final class ThemeTest extends TestCase
{
    public function testTheBuiltInLookNeedsNoStylesheet(): void
    {
        self::assertSame('', Theme::builtIn()->css());
        self::assertSame([], SurfacePalette::forTone(SurfaceTone::Warm)->tokens());
        self::assertSame(['light' => '#faf8f5', 'dark' => '#1b1917'], SurfacePalette::browserColours(SurfaceTone::Warm, 200));
    }

    public function testEveryToneKeepsEveryPairingReadableWithColoursOfEveryHue(): void
    {
        foreach (SurfaceTone::cases() as $tone) {
            for ($hue = -1; $hue < 360; $hue += 7) {
                $theme = Theme::of($hue < 0 ? null : new Oklch(0.6, 0.15, $hue)->inGamut()->hex(), $tone);
                self::assertGreaterThanOrEqual(4.5, $theme->minimumContrast(), "{$tone->value}, hue {$hue}");
                foreach ($theme->surfaces->colours as $name => $pair) {
                    self::assertTrue($pair['light']->inSrgbGamut() && $pair['dark']->inSrgbGamut(), "{$tone->value} {$name}");
                }
            }
        }
    }

    public function testTextIsNoHarderToReadThanInTheBuiltInLook(): void
    {
        $builtIn = SurfacePalette::forTone(SurfaceTone::Warm);
        foreach ([SurfaceTone::Neutral, SurfaceTone::Cool, SurfaceTone::Tinted] as $tone) {
            foreach ([-1, 140, 300] as $hue) {
                $palette = SurfacePalette::forTone($tone, $hue);
                foreach (['--text', '--text-muted', '--text-subtle'] as $text) {
                    foreach (['--bg', '--bg-tint', '--surface', '--surface-raised', '--surface-sunken', '--surface-hover'] as $background) {
                        foreach (['light', 'dark'] as $theme) {
                            $before = Oklch::contrast($builtIn->colours[$text][$theme], $builtIn->colours[$background][$theme]);
                            $after = Oklch::contrast($palette->colours[$text][$theme], $palette->colours[$background][$theme]);
                            self::assertGreaterThanOrEqual(min(4.5, $before) - 0.001, $after, "{$tone->value} {$hue}: {$text} on {$background}, {$theme}");
                        }
                    }
                }
            }
        }
    }

    public function testTonesChangeOnlyTheGreysAndKeepTheirLightness(): void
    {
        $neutral = SurfacePalette::forTone(SurfaceTone::Neutral);
        self::assertSame(0.0, $neutral->colours['--bg']['light']->chroma);
        self::assertSame(['light' => '#f9f9f9', 'dark' => '#181818'], SurfacePalette::browserColours(SurfaceTone::Neutral));

        $tinted = SurfacePalette::forTone(SurfaceTone::Tinted, 200);
        self::assertEqualsWithDelta(200.0, $tinted->colours['--bg']['light']->hue, 0.001);
        self::assertEqualsWithDelta(SurfacePalette::BUILT_IN['--bg'][0][0], $tinted->colours['--bg']['light']->lightness, 0.0001);
        self::assertEqualsWithDelta(255.0, SurfacePalette::forTone(SurfaceTone::Cool, 30)->colours['--surface']['dark']->hue, 0.001);

        $css = Theme::of(null, SurfaceTone::Cool)->css();
        self::assertStringContainsString('--bg: light-dark(oklch(', $css);
        self::assertStringContainsString('--header-bg: light-dark(oklch(', $css);
        self::assertStringContainsString(' / 0.85)', $css);
        self::assertStringNotContainsString('--accent', $css, 'The built-in accent needs no tokens.');
        self::assertStringNotContainsString('--radius', $css);
    }

    public function testCornersWriteOnlyTheRadii(): void
    {
        $css = Theme::of(null, SurfaceTone::Warm, CornerStyle::Round)->css();
        self::assertStringContainsString('--radius-m: 15px;', $css);
        self::assertStringNotContainsString('--bg', $css);
        self::assertStringNotContainsString('--accent', $css);
        self::assertStringContainsString('--radius-m: ', Theme::of(null, SurfaceTone::Warm, CornerStyle::Sharp)->css());

        // Previews also need the built-in values, to go back to them.
        $tokens = Theme::builtIn()->tokens(all: true);
        self::assertSame('10px', $tokens['--radius-m']);
        self::assertArrayHasKey('--accent', $tokens);
        self::assertArrayHasKey('--surface', $tokens);
    }
}
