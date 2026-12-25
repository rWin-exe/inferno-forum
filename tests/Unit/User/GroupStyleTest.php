<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\User;

use Inferno\Appearance\Oklch;
use Inferno\Appearance\SurfacePalette;
use Inferno\Appearance\SurfaceTone;
use Inferno\User\GroupStyle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Group colours: whichever one an administrator picks, names and staff
 * badges stay readable on every background, with every background tone,
 * in both themes; and the stylesheet draws exactly these colours.
 */
final class GroupStyleTest extends TestCase
{
    private const array BACKGROUNDS = ['--bg', '--bg-tint', '--surface', '--surface-raised', '--surface-sunken', '--surface-hover'];
    /** How much of the colour a staff badge lays over the background, as in app.css. */
    private const float BADGE_TINT = 0.14;

    public function testEveryColourReadsOnEveryBackgroundAsANameAndOnABadge(): void
    {
        $palettes = [];
        foreach (SurfaceTone::cases() as $tone) {
            for ($hue = -1; $hue < 360; $hue += 7) {
                $palettes["{$tone->value} {$hue}"] = SurfacePalette::forTone($tone, $hue);
            }
        }
        $checked = 0;
        foreach (GroupStyle::cases() as $style) {
            $colours = $style->colours();
            if ($colours === null) {
                continue;
            }
            foreach (['light', 'dark'] as $theme) {
                $colour = $colours[$theme];
                self::assertTrue($colour->inSrgbGamut(), "{$style->name} ({$theme}) is a colour every screen shows alike");
                foreach ($palettes as $label => $palette) {
                    foreach (self::BACKGROUNDS as $background) {
                        $behind = $palette->colours[$background][$theme];
                        self::assertGreaterThanOrEqual(4.5, Oklch::contrast($colour, $behind), "{$style->name} name on {$background}, {$label}, {$theme}");
                        self::assertGreaterThanOrEqual(4.5, self::badgeContrast($colour, $behind), "{$style->name} badge on {$background}, {$label}, {$theme}");
                        $checked++;
                    }
                }
            }
        }
        self::assertGreaterThan(2000, $checked);
        self::assertNull(GroupStyle::None->colours());
    }

    public function testTheStylesheetDrawsTheSameColours(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/app.css');
        foreach (GroupStyle::cases() as $style) {
            $colours = $style->colours();
            if ($colours === null) {
                continue;
            }
            $number = '(\d*\.?\d+)';
            $oklch = "oklch\\({$number} {$number} {$number}\\)";
            self::assertSame(1, preg_match("/--style-{$style->value}: light-dark\\({$oklch}, {$oklch}\\);/", $css, $m), "--style-{$style->value} is declared");
            foreach (['light' => 1, 'dark' => 4] as $theme => $at) {
                $declared = [(float) $m[$at], (float) $m[$at + 1], (float) $m[$at + 2]];
                $expected = [$colours[$theme]->lightness, $colours[$theme]->chroma, $colours[$theme]->hue];
                self::assertEqualsWithDelta($expected, $declared, 0.0001, "--style-{$style->value} ({$theme})");
            }
            self::assertStringContainsString(".username--{$style->value}, .staff-badge--{$style->value} { --group-colour: var(--style-{$style->value}); }", $css);
        }
        self::assertStringContainsString('color-mix(in oklch, var(--group-colour, var(--text-muted)) ' . (int) (self::BADGE_TINT * 100) . '%, transparent)', $css);
    }

    /** @return iterable<string, array{string, GroupStyle}> */
    public static function colors(): iterable
    {
        yield 'phpBB administrators' => ['#AA0000', GroupStyle::Admin];
        yield 'orange' => ['#ff8800', GroupStyle::Amber];
        yield 'gold' => ['gold', GroupStyle::Amber];
        yield 'phpBB global moderators' => ['#00AA00', GroupStyle::Green];
        yield 'named teal' => ['teal', GroupStyle::Teal];
        yield 'cerulean' => ['#0099cc', GroupStyle::Moderator];
        yield 'named navy' => ['navy', GroupStyle::Blue];
        yield 'rgb()' => ['rgb(138, 43, 226)', GroupStyle::Violet];
        yield 'hot pink' => ['#ff69b4', GroupStyle::Rose];
        yield 'grey' => ['#808080', GroupStyle::None];
        yield 'empty' => ['', GroupStyle::None];
        yield 'not a colour' => ['var(--accent)', GroupStyle::None];
    }

    #[DataProvider('colors')]
    public function testColoursOfOtherForumsBecomeTheClosestStyle(string $color, GroupStyle $style): void
    {
        self::assertSame($style, GroupStyle::fromColor($color));
    }

    /** Text on a badge: the colour over a light wash of itself, mixed into the background as browsers composite it. */
    private static function badgeContrast(Oklch $colour, Oklch $background): float
    {
        $text = self::encoded($colour);
        $behind = self::encoded($background);
        $badge = array_map(static fn (float $c, float $b): float => self::BADGE_TINT * $c + (1 - self::BADGE_TINT) * $b, $text, $behind);
        [$first, $second] = [self::luminance($text), self::luminance($badge)];
        return (max($first, $second) + 0.05) / (min($first, $second) + 0.05);
    }

    /** @return list<float> gamma-encoded sRGB channels */
    private static function encoded(Oklch $colour): array
    {
        return array_map(static function (float $c): float {
            $c = max(0.0, min(1.0, $c));
            return $c <= 0.0031308 ? 12.92 * $c : 1.055 * $c ** (1 / 2.4) - 0.055;
        }, $colour->linearSrgb());
    }

    /** @param list<float> $channels gamma-encoded sRGB */
    private static function luminance(array $channels): float
    {
        [$r, $g, $b] = array_map(static fn (float $c): float => $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $channels);
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
