<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\View;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pages run from right to left in Arabic or Hebrew. The stylesheets follow by
 * naming sides "start" and "end"; a "left" that slips in would stay behind.
 */
final class StylesheetTest extends TestCase
{
    /** Declarations that mean the physical side, whichever way the page runs. */
    private const array MEANT = [
        // Addresses run from left to right, and stand on the page's side.
        'input[type="password"]):dir(rtl) { direction: ltr; text-align: right; }',
        // Code runs from left to right; its language stands at the end of the first line.
        'content: attr(data-lang); position: absolute; top: 6px; right: 10px;',
        // What the writer of a table chose.
        '& .align-right { text-align: right; } & .align-left { text-align: left; }',
    ];
    private const string PHYSICAL = '/(?<![\w-])(?:(?:margin|padding|border|scroll-margin|scroll-padding)-(?:left|right)(?:-\w+)?|border-(?:top|bottom)-(?:left|right)-radius|left|right)\s*:|(?:text-align|float|clear)\s*:\s*(?:left|right)\b/';

    #[DataProvider('stylesheets')]
    public function testNamesSidesByTheDirectionOfTheText(string $file): void
    {
        $css = (string) file_get_contents($file);
        $css = (string) preg_replace_callback('~/\*.*?\*/~s', static fn (array $comment): string => str_repeat("\n", substr_count($comment[0], "\n")), str_replace(self::MEANT, '', $css));
        $found = [];
        foreach (explode("\n", $css) as $number => $line) {
            if (preg_match(self::PHYSICAL, $line, $match) === 1) {
                $found[] = basename($file) . ':' . ($number + 1) . ' ' . trim($match[0]);
            }
        }
        self::assertSame([], $found, 'Use margin-inline-start, inset-inline-end, text-align: start and so on (docs/TRANSLATING.md).');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stylesheets(): iterable
    {
        $root = dirname(__DIR__, 3);
        foreach ([...glob($root . '/public/assets/css/*.css') ?: [], ...glob($root . '/examples/extensions/*/*/public/css/*.css') ?: []] as $file) {
            yield basename($file) => [$file];
        }
    }

    public function testEveryExceptionIsStillNeeded(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/app.css');
        foreach (self::MEANT as $declaration) {
            self::assertStringContainsString($declaration, $css);
        }
    }
}
