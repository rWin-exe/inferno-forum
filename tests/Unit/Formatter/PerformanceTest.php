<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Tests\Support\CpuTime;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/FormatterTestCase.php';

/**
 * Pathological inputs (~200 KB) must format in linear-ish time. Most take a
 * few hundredths of a second, those with 50,000 links or 100,000 lines
 * around 0.6 s; what grows with the square of the length takes minutes.
 */
final class PerformanceTest extends FormatterTestCase
{
    private const float BUDGET_SECONDS = 1.0;

    /**
     * @return iterable<string, array{\Closure(): string}>
     */
    public static function inputs(): iterable
    {
        yield '50k asterisks' => [static fn (): string => str_repeat('*', 50_000)];
        yield 'alternating *a' => [static fn (): string => str_repeat('*a ', 66_000)];
        yield 'deep emphasis nesting' => [static fn (): string => str_repeat('*a ', 33_000) . str_repeat(' a*', 33_000)];
        yield 'underscores in words' => [static fn (): string => str_repeat('a_', 100_000)];
        yield '10k nested [' => [static fn (): string => str_repeat('[', 10_000) . 'x' . str_repeat(']', 10_000)];
        yield '10k unclosed [' => [static fn (): string => str_repeat('[', 200_000)];
        yield 'image openers' => [static fn (): string => str_repeat('![', 100_000)];
        yield 'link tails' => [static fn (): string => str_repeat('[a](', 50_000)];
        yield 'open parens in destination' => [static fn (): string => '[x](' . str_repeat('(', 200_000)];
        yield 'brackets and parens' => [static fn (): string => str_repeat('[]()', 50_000)];
        yield '5k blockquote lines' => [static fn (): string => str_repeat("> > > > > > > > text\n", 5_000)];
        yield 'deep blockquote line' => [static fn (): string => str_repeat('>', 200_000)];
        yield 'backtick runs of many lengths' => [static fn (): string => implode(' ', array_map(static fn (int $i): string => str_repeat('`', $i % 60 + 1), range(1, 6_000)))];
        yield 'single backticks with long runs' => [static fn (): string => str_repeat('` ', 50_000) . implode(' ', array_map(static fn (int $i): string => str_repeat('`', $i + 2), range(1, 300)))];
        yield 'unmatched pipes' => [static fn (): string => str_repeat('||a ', 50_000)];
        yield 'unmatched tildes' => [static fn (): string => str_repeat('~~a ', 50_000)];
        yield '10k unclosed quote tags' => [static fn (): string => str_repeat("[quote]\n", 10_000)];
        yield '10k nested quote pairs' => [static fn (): string => str_repeat("[quote]\n", 10_000) . 'x' . str_repeat("\n[/quote]", 10_000)];
        yield 'spoiler soup' => [static fn (): string => str_repeat("[spoiler=a]\n[/quote]\n", 10_000)];
        yield 'deep list indentation' => [static fn (): string => implode("\n", array_map(static fn (int $i): string => str_repeat(' ', min($i, 60)) . '- item', range(0, 8_000)))];
        yield 'many list items' => [static fn (): string => str_repeat("- item\n  - nested\n", 10_000)];
        yield 'huge table' => [static fn (): string => "| a | b | c |\n|---|---|---|\n" . str_repeat("| 1 | **2** | `3` |\n", 8_000)];
        yield 'distinct mentions' => [static fn (): string => implode(' ', array_map(static fn (int $i): string => '@user' . $i, range(1, 25_000)))];
        yield 'many autolinks' => [static fn (): string => str_repeat('https://example.com/a_(b) ', 8_000)];
        yield 'url with trailing dots' => [static fn (): string => 'https://a.example/' . str_repeat('.', 200_000)];
        yield 'url with trailing parens' => [static fn (): string => 'https://a.example/' . str_repeat(')', 200_000)];
        yield 'colons' => [static fn (): string => str_repeat(':a', 100_000)];
        yield 'backslashes' => [static fn (): string => str_repeat('\\', 200_000)];
        yield 'long word' => [static fn (): string => str_repeat('a', 200_000)];
        yield 'many short lines' => [static fn (): string => str_repeat("a\n", 100_000)];
        yield 'fence soup' => [static fn (): string => str_repeat("```\n~~~\n", 20_000)];
        yield 'heading soup' => [static fn (): string => str_repeat("# a # b #\n", 20_000)];
        yield 'angle autolinks' => [static fn (): string => str_repeat('<https://a.example/x> <', 8_000)];
        yield 'attach tags' => [static fn (): string => str_repeat('[attach=5]', 20_000)];
        yield 'unclosed angle brackets' => [static fn (): string => str_repeat('<', 200_000)];
        yield 'unclosed angle autolinks' => [static fn (): string => str_repeat('<http', 40_000)];
        yield 'unclosed attach tags' => [static fn (): string => str_repeat('[attach=', 25_000)];
    }

    /**
     * @param \Closure(): string $input
     */
    #[DataProvider('inputs')]
    public function testFormatsWithinBudget(\Closure $input): void
    {
        $source = $input();
        // Others at work on the same machine make a run slower, never faster: the fastest of a few counts.
        $elapsed = INF;
        for ($attempt = 0; $attempt < 3 && $elapsed >= self::BUDGET_SECONDS; $attempt++) {
            $started = CpuTime::used();
            $result = $this->format($source);
            $elapsed = min($elapsed, CpuTime::used() - $started);
        }

        self::assertLessThan(self::BUDGET_SECONDS, $elapsed, sprintf('Took %.3f s for %d bytes', $elapsed, strlen($source)));
        self::assertNotSame('', $result->html);
    }

    public function testDeepNestingProducesBoundedMarkup(): void
    {
        $html = $this->html(str_repeat('*a ', 2_000) . str_repeat(' a*', 2_000));
        self::assertLessThanOrEqual(32, substr_count($html, '<em>'));
        $this->assertSafeHtml(substr_count($html, '<em>') > 0 ? $html : '<p></p>');
    }
}
