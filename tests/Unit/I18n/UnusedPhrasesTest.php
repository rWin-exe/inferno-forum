<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\I18n;

use PHPUnit\Framework\TestCase;

/**
 * Every phrase of the English catalogue is used somewhere: in PHP, a template
 * or a script, either by its full key or through a key built from a quoted
 * prefix ('admin.perm_' . $name, "logs.{$action}", `forum.${key}`). A phrase
 * nobody uses would still have to be translated into every language.
 */
final class UnusedPhrasesTest extends TestCase
{
    public function testEveryPhraseIsUsed(): void
    {
        $root = dirname(__DIR__, 3);
        $corpus = '';
        foreach (['src', 'resources/views', 'resources/js', 'public/assets/js'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$dir}", \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && preg_match('/\.(php|html|js)$/', $file->getFilename()) === 1) {
                    $corpus .= (string) file_get_contents($file->getPathname()) . "\n";
                }
            }
        }

        // Quoted prefixes that a key is built from: followed by concatenation, or by an interpolation.
        preg_match_all('~[\'"]([a-z_]+\.[a-z0-9_.]*)[\'"]\s*\.~', $corpus, $concatenated);
        preg_match_all('~"([a-z_]+\.[a-z0-9_.]*)\{\$~', $corpus, $interpolated);
        preg_match_all('~`([a-z_]+\.[a-z0-9_.]*)\$\{~', $corpus, $template);
        $prefixes = array_values(array_unique([...$concatenated[1], ...$interpolated[1], ...$template[1]]));

        $unused = [];
        foreach (glob("{$root}/resources/lang/en/*.php") ?: [] as $file) {
            $group = basename($file, '.php');
            $phrases = require $file;
            self::assertIsArray($phrases);
            foreach (self::names($phrases) as $name) {
                $key = "{$group}.{$name}";
                if (str_contains($corpus, "'{$key}'") || str_contains($corpus, "\"{$key}\"")) {
                    continue;
                }
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        continue 2;
                    }
                }
                $unused[] = $key;
            }
        }
        self::assertSame([], $unused, 'Phrases no code, template or script uses; remove them from every language');
    }

    /**
     * Dotted names of a catalogue, nested groups included ("state.enabled").
     *
     * @param array<mixed> $phrases
     * @return list<string>
     */
    private static function names(array $phrases, string $prefix = ''): array
    {
        $names = [];
        foreach ($phrases as $name => $value) {
            $names = is_array($value) ? [...$names, ...self::names($value, "{$prefix}{$name}.")] : [...$names, "{$prefix}{$name}"];
        }
        return $names;
    }
}
