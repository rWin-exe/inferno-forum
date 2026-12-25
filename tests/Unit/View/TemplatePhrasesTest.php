<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\View;

use FilesystemIterator;
use Inferno\View\SafeHtml;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionFunction;
use ReflectionNamedType;
use SplFileInfo;

/**
 * Markup that goes into a phrase (a time, a member's link) needs t_html():
 * t() and @t() return text, which the template escapes, so readers would see
 * the tags. A page shows that only when it has something to show, so all
 * templates are checked here, whether or not a test renders them.
 */
final class TemplatePhrasesTest extends TestCase
{
    public function testPhrasesWithMarkupInThemUseTheHtmlVariant(): void
    {
        $markup = implode('|', self::markupHelpers());
        $checked = 0;
        $wrong = [];
        $directory = dirname(__DIR__, 3) . '/resources/views';
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = (string) file_get_contents($file->getPathname());
            foreach (self::phraseCalls($source) as $offset => $arguments) {
                $checked++;
                if (preg_match("/(?<![\\w\$>:])(?:{$markup})\\(|new\\s+\\\\?(?:Inferno\\\\View\\\\)?SafeHtml\\b/", $arguments) === 1) {
                    $wrong[] = substr($file->getPathname(), strlen($directory) + 1) . ':' . (substr_count($source, "\n", 0, $offset) + 1);
                }
            }
        }
        self::assertGreaterThan(1000, $checked, 'The templates\' phrases were not found.');
        self::assertSame([], $wrong, 'Use {{ t_html(...) }} where markup goes into a phrase');
    }

    public function testTheCheckFindsMarkupInNestedArguments(): void
    {
        self::assertContains('ago', self::markupHelpers());
        self::assertContains('user_link', self::markupHelpers());
        self::assertNotContains('number', self::markupHelpers());
        self::assertSame(
            ["'a.b', ['time' => ago(max(1, \$t)), 'x' => ')']", "'c.d'"],
            array_values(self::phraseCalls("@t('a.b', ['time' => ago(max(1, \$t)), 'x' => ')']) {{ t_html('e.f', []) }} {{ t('c.d') }} \$this->t('no') count(1)")),
        );
    }

    /**
     * What stands in the parentheses of each t(...) and @t(...), by offset.
     *
     * @return array<int, string>
     */
    private static function phraseCalls(string $source): array
    {
        preg_match_all('/(?<![\w$>:])t\(((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|\((?1)\))*+)\)/s', $source, $matches, PREG_OFFSET_CAPTURE);
        $calls = [];
        foreach ($matches[1] as [$arguments, $offset]) {
            $calls[(int) $offset] = $arguments;
        }
        return $calls;
    }

    /**
     * The template helpers that return markup, apart from t_html() itself.
     *
     * @return list<string>
     */
    private static function markupHelpers(): array
    {
        $names = [];
        foreach (get_defined_functions()['user'] as $function) {
            $reflection = new ReflectionFunction($function);
            $type = $reflection->getReturnType();
            if ($reflection->getNamespaceName() === 'Inferno\View' && $type instanceof ReflectionNamedType && $type->getName() === SafeHtml::class && $reflection->getShortName() !== 't_html') {
                $names[] = $reflection->getShortName();
            }
        }
        return $names;
    }
}
