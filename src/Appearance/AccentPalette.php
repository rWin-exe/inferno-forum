<?php

declare(strict_types=1);

namespace Inferno\Appearance;

/**
 * The accent colours of both themes: the built-in ember, or one for any
 * colour an administrator picks. Every colour is brought into the sRGB gamut
 * and then darkened or lightened only as far as each pairing the interface
 * uses needs to reach at least 4.5:1 (WCAG 2.1 AA for text), so whatever is
 * chosen stays readable.
 */
final readonly class AccentPalette
{
    public const float MIN_CONTRAST = 4.5;

    /** Ready-made colours offered next to the built-in ember, by name. */
    public const array PRESETS = [
        'blue' => '#2f6fdb',
        'teal' => '#0c7d72',
        'green' => '#2b7d3f',
        'violet' => '#7048e8',
        'rose' => '#d0356b',
        'gold' => '#e8b40c',
        'slate' => '#4d5b6b',
    ];

    /** The hand-tuned ember colours of app.css: [lightness, chroma, hue] per theme. */
    private const array BUILT_IN = [
        '--accent' => [[0.565, 0.2, 38], [0.72, 0.17, 48]],
        '--accent-strong' => [[0.52, 0.19, 36], [0.79, 0.15, 52]],
        '--accent-soft' => [[0.958, 0.028, 52], [0.29, 0.058, 42]],
        '--accent-softer' => [[0.982, 0.013, 60], [0.235, 0.03, 45]],
        '--accent-text' => [[0.48, 0.17, 36], [0.82, 0.13, 55]],
        '--on-accent' => [[0.99, 0.004, 60], [0.2, 0.02, 45]],
    ];
    /**
     * A chosen colour fills buttons within these bounds of lightness: lighter
     * ones vanish on the light page, darker ones on the dark page.
     */
    private const float LIGHTEST_FILL = 0.9;
    private const float DARKEST_DARK_FILL = 0.62;
    /** How much lighter or darker a colour may become without counting as changed. */
    private const float TOUCH = 0.03;
    /** Below this chroma a colour counts as grey, and its tints stay grey. */
    private const float GREY = 0.02;

    /**
     * @param array<string, array{light: Oklch, dark: Oklch}> $colours
     * @param non-empty-list<array{check: string, theme: string, ratio: float}> $checks
     * @param list<array{part: string, theme: string, colour: string}> $notes where a chosen colour is used darker or lighter, and as what
     */
    private function __construct(
        /** The chosen colour ("#rrggbb"), or null for the built-in ones. */
        public ?string $colour,
        public array $colours,
        public array $checks,
        public array $notes = [],
    ) {
    }

    /**
     * The built-in ember colours, with their contrast computed the same way
     * (on the greys of the given tone; the built-in ones by default).
     */
    public static function builtIn(?SurfacePalette $surfaces = null): self
    {
        $colours = [];
        foreach (self::BUILT_IN as $name => [$light, $dark]) {
            $colours[$name] = ['light' => new Oklch(...$light), 'dark' => new Oklch(...$dark)];
        }
        return new self(null, $colours, self::checksFor($colours, $surfaces ?? SurfacePalette::forTone(SurfaceTone::Warm)));
    }

    /**
     * Colours for any colour ("#rrggbb"): buttons keep it as it is wherever
     * text on it can be readable, in white or in near black, whichever reads
     * better; links and accent text keep its hue and are darkened (light
     * theme) or lightened (dark theme) only as far as needed. What had to
     * change is listed in $notes.
     */
    public static function forColour(string $hex, ?SurfacePalette $surfaces = null): self
    {
        $chosen = Oklch::fromHex($hex);
        $surfaces ??= SurfacePalette::forTone(SurfaceTone::Warm);
        [$light, $lightNotes] = self::fromColour($chosen, 'light', $surfaces);
        [$dark, $darkNotes] = self::fromColour($chosen, 'dark', $surfaces);
        $colours = [];
        foreach (array_keys($light) as $name) {
            $colours[$name] = ['light' => $light[$name], 'dark' => $dark[$name]];
        }
        return new self(strtolower($hex), $colours, self::checksFor($colours, $surfaces), [...$lightNotes, ...$darkNotes]);
    }

    /** Whether a colour counts as grey (its hue then tints nothing). */
    public static function isGrey(string $hex): bool
    {
        return Oklch::fromHex($hex)->chroma < self::GREY;
    }

    /**
     * One theme's colours for a chosen colour, and what had to change.
     *
     * @return array{0: array{'--accent': Oklch, '--accent-strong': Oklch, '--accent-soft': Oklch, '--accent-softer': Oklch, '--accent-text': Oklch, '--on-accent': Oklch}, 1: list<array{part: string, theme: string, colour: string}>}
     */
    private static function fromColour(Oklch $chosen, string $theme, SurfacePalette $surfaces): array
    {
        $isLight = $theme === 'light';
        $hue = $chosen->hue;
        // Tints follow the colour's own strength, so a grey accent has grey tints.
        $tint = min(1.0, $chosen->chroma / 0.12);
        $soft = new Oklch($isLight ? 0.958 : 0.29, ($isLight ? 0.028 : 0.058) * $tint, $hue)->inGamut();
        $softer = new Oklch($isLight ? 0.982 : 0.235, ($isLight ? 0.013 : 0.03) * $tint, $hue)->inGamut();

        $fill = $chosen->withLightness($isLight ? min($chosen->lightness, self::LIGHTEST_FILL) : max($chosen->lightness, self::DARKEST_DARK_FILL))->inGamut();
        // White text when the fill needs at most a touch darker for it, as most chosen colours expect;
        // otherwise white or near black, whichever reads better. The fill moves away from it only if it must.
        $white = new Oklch(0.99, min(0.004, $chosen->chroma), $hue);
        $black = new Oklch(0.2, min(0.02, $chosen->chroma), $hue);
        $forWhite = self::until($fill, -0.005, static fn (Oklch $c): bool => Oklch::contrast($c, $white) >= self::MIN_CONTRAST);
        $onWhite = $fill->lightness - $forWhite->lightness <= self::TOUCH || Oklch::contrast($fill, $white) >= Oklch::contrast($fill, $black);
        $onAccent = $onWhite ? $white : $black;
        $away = $onWhite ? -0.005 : 0.005;
        $readsOnFill = static fn (Oklch $c): bool => Oklch::contrast($c, $onAccent) >= self::MIN_CONTRAST;
        $accent = self::until($fill, $away, $readsOnFill);
        $strong = self::until(new Oklch($accent->lightness, $accent->chroma * 0.95, $hue)->withLightness($accent->lightness + ($onWhite ? -0.045 : 0.07)), $away, $readsOnFill);
        $text = self::until($chosen, $isLight ? -0.005 : 0.005, self::readableOn([...$surfaces->backgrounds($theme), $soft, $softer]));

        $notes = [];
        foreach (['buttons' => $accent, 'links' => $text] as $part => $used) {
            if (self::differs($used, $chosen)) {
                $notes[] = ['part' => $part, 'theme' => $theme, 'colour' => $used->hex()];
            }
        }
        return [
            ['--accent' => $accent, '--accent-strong' => $strong, '--accent-soft' => $soft, '--accent-softer' => $softer, '--accent-text' => $text, '--on-accent' => $onAccent],
            $notes,
        ];
    }

    /**
     * The pairings the interface uses: button text on accent fills, accent
     * text on the page backgrounds, and accent text on tinted backgrounds.
     *
     * @param array<string, array{light: Oklch, dark: Oklch}> $colours
     * @return non-empty-list<array{check: string, theme: string, ratio: float}>
     */
    private static function checksFor(array $colours, SurfacePalette $surfaces): array
    {
        $checks = [];
        foreach (['light', 'dark'] as $theme) {
            $backgrounds = $surfaces->backgrounds($theme);
            $text = $colours['--accent-text'][$theme];
            $onAccent = $colours['--on-accent'][$theme];
            $checks[] = ['check' => 'button', 'theme' => $theme, 'ratio' => min(Oklch::contrast($colours['--accent'][$theme], $onAccent), Oklch::contrast($colours['--accent-strong'][$theme], $onAccent))];
            $checks[] = ['check' => 'text', 'theme' => $theme, 'ratio' => min(array_map(static fn (Oklch $b): float => Oklch::contrast($text, $b), $backgrounds))];
            $checks[] = ['check' => 'tinted', 'theme' => $theme, 'ratio' => min(Oklch::contrast($text, $colours['--accent-soft'][$theme]), Oklch::contrast($text, $colours['--accent-softer'][$theme]))];
        }
        return $checks;
    }

    /**
     * The custom properties that replace the built-in accent.
     *
     * @return array<string, string>
     */
    public function tokens(): array
    {
        $tokens = [];
        foreach ($this->colours as $name => $pair) {
            $tokens[$name] = 'light-dark(' . $pair['light']->css() . ', ' . $pair['dark']->css() . ')';
        }
        if ($this->colour !== null) {
            // From a little lighter to the colour itself, as the ember gradient runs.
            $fill = $this->colours['--accent']['light'];
            $tokens['--accent-gradient'] = 'linear-gradient(135deg, ' . new Oklch(min(0.92, $fill->lightness + 0.13), $fill->chroma, $fill->hue + 17)->inGamut()->css() . ', ' . $fill->css() . ')';
            // The flame on it in the colour of button text, which a light colour needs dark.
            $tokens['--on-accent-gradient'] = $this->colours['--on-accent']['light']->css();
        } else {
            $tokens['--accent-gradient'] = 'linear-gradient(135deg, ' . new Oklch(0.7, 0.19, 55)->inGamut()->css() . ', ' . new Oklch(0.58, 0.21, 30)->inGamut()->css() . ')';
            $tokens['--on-accent-gradient'] = 'oklch(0.99 0.01 60)';
        }
        $tokens['--ring'] = '0 0 0 3px light-dark(' . $this->colours['--accent']['light']->css(0.28) . ', ' . $this->colours['--accent']['dark']->css(0.35) . ')';
        return $tokens;
    }

    /** The lowest ratio of all checks. */
    public function minimumContrast(): float
    {
        return min(array_column($this->checks, 'ratio'));
    }

    /**
     * @param array<Oklch> $backgrounds
     * @return \Closure(Oklch): bool
     */
    private static function readableOn(array $backgrounds): \Closure
    {
        return static fn (Oklch $c): bool => array_all(
            $backgrounds,
            static fn (Oklch $background): bool => Oklch::contrast($c, $background) >= self::MIN_CONTRAST,
        );
    }

    /** Whether a colour in use looks different from the chosen one (not merely rounded). */
    private static function differs(Oklch $used, Oklch $chosen): bool
    {
        return abs($used->lightness - $chosen->lightness) > self::TOUCH || abs($used->chroma - $chosen->chroma) > self::TOUCH;
    }

    /**
     * Steps the lightness until the condition holds (the colour kept in gamut).
     *
     * @param \Closure(Oklch): bool $passes
     */
    private static function until(Oklch $colour, float $step, \Closure $passes): Oklch
    {
        $colour = $colour->inGamut();
        for ($i = 0; $i < 200 && !$passes($colour); $i++) {
            $colour = $colour->withLightness($colour->lightness + $step)->inGamut();
        }
        return $colour;
    }
}
