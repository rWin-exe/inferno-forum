<?php

declare(strict_types=1);

namespace Inferno\Appearance;

/**
 * The greys of both themes for one background tone: page, cards, borders
 * and text. Lightness follows the built-in palette and only chroma and hue
 * change, so the look shifts while contrast stays. Text colours are then
 * nudged where needed, so no pairing reads worse than in the built-in look
 * and every pairing that reaches 4.5:1 there still does.
 */
final readonly class SurfacePalette
{
    /** The built-in neutrals of app.css: [lightness, chroma, hue] per theme. */
    public const array BUILT_IN = [
        '--bg' => [[0.982, 0.004, 80], [0.165, 0.006, 60]],
        '--bg-tint' => [[0.965, 0.009, 65], [0.19, 0.012, 50]],
        '--surface' => [[1.0, 0.0, 0.0], [0.207, 0.007, 60]],
        '--surface-raised' => [[1.0, 0.0, 0.0], [0.24, 0.008, 60]],
        '--surface-sunken' => [[0.968, 0.005, 80], [0.185, 0.006, 60]],
        '--surface-hover' => [[0.975, 0.006, 70], [0.235, 0.008, 60]],
        '--border' => [[0.912, 0.007, 75], [0.3, 0.009, 60]],
        '--border-strong' => [[0.84, 0.009, 75], [0.39, 0.01, 60]],
        '--text' => [[0.235, 0.013, 55], [0.935, 0.006, 75]],
        '--text-muted' => [[0.47, 0.013, 55], [0.735, 0.01, 70]],
        '--text-subtle' => [[0.55, 0.011, 60], [0.62, 0.01, 70]],
        // The sticky header, drawn at 85 % opacity over the page.
        '--header-bg' => [[1.0, 0.0, 0.0], [0.18, 0.007, 60]],
    ];
    private const array TEXT = ['--text', '--text-muted', '--text-subtle'];
    private const array BACKGROUNDS = ['--bg', '--bg-tint', '--surface', '--surface-raised', '--surface-sunken', '--surface-hover'];
    /** Hue of the built-in accent, for a tinted tone without an accent of its own. */
    private const float EMBER_HUE = 45.0;

    /**
     * @param array<string, array{light: Oklch, dark: Oklch}> $colours
     * @param non-empty-list<array{check: string, theme: string, ratio: float}> $checks
     */
    private function __construct(
        public SurfaceTone $tone,
        public array $colours,
        public array $checks,
    ) {
    }

    /** @param int $accentHue -1 for the built-in accent */
    public static function forTone(SurfaceTone $tone, int $accentHue = -1): self
    {
        $hue = $accentHue < 0 ? self::EMBER_HUE : (float) ((($accentHue % 360) + 360) % 360);
        /** @var array<string, array{light: Oklch, dark: Oklch}> $colours */
        $colours = [];
        foreach (self::BUILT_IN as $name => [$light, $dark]) {
            $colours[$name] = ['light' => self::shift($tone, $hue, new Oklch(...$light)), 'dark' => self::shift($tone, $hue, new Oklch(...$dark))];
        }
        if ($tone !== SurfaceTone::Warm) {
            foreach (self::TEXT as $name) {
                $colours[$name] = [
                    'light' => self::readable($name, 'light', 0, $colours),
                    'dark' => self::readable($name, 'dark', 1, $colours),
                ];
            }
        }
        return new self($tone, $colours, self::checksFor($colours));
    }

    /**
     * The backgrounds accent text has to stand out on, as the accent
     * palette checks them: surface, page and sunken (and raised in the dark).
     *
     * @return non-empty-array<string, Oklch>
     */
    public function backgrounds(string $theme): array
    {
        $backgrounds = [
            'surface' => $this->colours['--surface'][$theme],
            'page' => $this->colours['--bg'][$theme],
            'sunken' => $this->colours['--surface-sunken'][$theme],
        ];
        if ($theme === 'dark') {
            $backgrounds['raised'] = $this->colours['--surface-raised'][$theme];
        }
        return $backgrounds;
    }

    /**
     * The custom properties that replace the built-in greys: none for the
     * built-in tone, unless $all asks for every one (previews).
     *
     * @return array<string, string>
     */
    public function tokens(bool $all = false): array
    {
        if ($this->tone === SurfaceTone::Warm && !$all) {
            return [];
        }
        $tokens = [];
        foreach ($this->colours as $name => $pair) {
            $tokens[$name] = $name === '--header-bg'
                ? 'light-dark(' . $pair['light']->css(0.85) . ', ' . $pair['dark']->css(0.85) . ')'
                : 'light-dark(' . $pair['light']->css() . ', ' . $pair['dark']->css() . ')';
        }
        return $tokens;
    }

    /**
     * The colours browsers paint their own interface in (theme-color, the
     * app manifest): the page in the light theme, the header in the dark
     * one. Cheap enough for every page: no text colours are worked out.
     *
     * @return array{light: string, dark: string}
     */
    public static function browserColours(SurfaceTone $tone, int $accentHue = -1): array
    {
        if ($tone === SurfaceTone::Warm) {
            return ['light' => '#faf8f5', 'dark' => '#1b1917'];
        }
        $hue = $accentHue < 0 ? self::EMBER_HUE : (float) ((($accentHue % 360) + 360) % 360);
        return [
            'light' => self::shift($tone, $hue, new Oklch(...self::BUILT_IN['--bg'][0]))->hex(),
            'dark' => self::shift($tone, $hue, new Oklch(...self::BUILT_IN['--surface'][1]))->hex(),
        ];
    }

    private static function shift(SurfaceTone $tone, float $hue, Oklch $colour): Oklch
    {
        return match ($tone) {
            SurfaceTone::Warm => $colour,
            SurfaceTone::Neutral => new Oklch($colour->lightness, 0.0, 0.0),
            SurfaceTone::Cool => new Oklch($colour->lightness, min(0.024, $colour->chroma * 1.7), 255.0)->inGamut(),
            SurfaceTone::Tinted => new Oklch($colour->lightness, min(0.03, $colour->chroma * 2.5), $hue)->inGamut(),
        };
    }

    /**
     * A text colour stepped away from the backgrounds until every pairing is
     * at least as readable as in the built-in look (4.5:1 where that was met).
     *
     * @param array<string, array{light: Oklch, dark: Oklch}> $colours
     */
    private static function readable(string $name, string $theme, int $index, array $colours): Oklch
    {
        $targets = [];
        foreach (self::BACKGROUNDS as $background) {
            $builtIn = Oklch::contrast(new Oklch(...self::BUILT_IN[$name][$index]), new Oklch(...self::BUILT_IN[$background][$index]));
            $targets[$background] = min(AccentPalette::MIN_CONTRAST, $builtIn);
        }
        $passes = static function (Oklch $text) use ($targets, $colours, $theme): bool {
            foreach ($targets as $background => $target) {
                if (Oklch::contrast($text, $colours[$background][$theme]) < $target) {
                    return false;
                }
            }
            return true;
        };
        $colour = $colours[$name][$theme];
        $step = $theme === 'light' ? -0.005 : 0.005;
        for ($i = 0; $i < 100 && !$passes($colour); $i++) {
            $colour = new Oklch($colour->lightness + $step, $colour->chroma, $colour->hue)->inGamut();
        }
        return $colour;
    }

    /**
     * Muted text (meta lines, hints) on the page, cards and sunken areas.
     *
     * @param array<string, array{light: Oklch, dark: Oklch}> $colours
     * @return non-empty-list<array{check: string, theme: string, ratio: float}>
     */
    private static function checksFor(array $colours): array
    {
        $checks = [];
        foreach (['light', 'dark'] as $theme) {
            $muted = $colours['--text-muted'][$theme];
            $checks[] = ['check' => 'muted', 'theme' => $theme, 'ratio' => min(array_map(
                static fn (string $background): float => Oklch::contrast($muted, $colours[$background][$theme]),
                ['--bg', '--surface', '--surface-sunken'],
            ))];
        }
        return $checks;
    }
}
