<?php

declare(strict_types=1);

namespace Inferno\I18n;

use Closure;
use Inferno\Support\PhpFile;
use Inferno\Support\Value;
use MessageFormatter;

/**
 * Phrase lookup with ICU MessageFormat (plurals, select, number/date args).
 *
 * Phrases live in resources/lang/{locale}/{group}.php as nested arrays and
 * are addressed as "group.key.subkey". Extensions bring their own in
 * lang/{locale}/{group}.php, addressed with their id in front
 * ("acme/hello::group.key"), so they never replace the board's. Texts the
 * board's administrators changed are laid over both. The flattened
 * catalogue is cached as a PHP file so production lookups are a single hash
 * access. Developers can add two made-up languages (PseudoLocale).
 */
final class Translator
{
    /** @var array<string, array<string, string>> flattened catalogues by locale */
    private array $catalogues = [];
    /** @var array<string, MessageFormatter|false> keyed by "locale|key" */
    private array $formatters = [];
    /** @var list<string>|null */
    private ?array $available = null;
    /** @var array{0: string, 1: array<string, string>}|null */
    private ?array $extensionLanguages = null;
    /** @var array<string, array<string, string>> catalogues without the overrides, by locale */
    private array $defaults = [];
    private OverrideSource|false|null $overrideSource = null;
    /** @var array<string, list<string>> keyed by "locale|key": arguments that choose a branch, whose value must stay as it is */
    private array $selectors = [];

    /**
     * @param Closure(): array{0: string, 1: array<string, string>}|null $extensions the extensions that run:
     *        a key naming them and their versions (for the cache file), and id => lang directory
     * @param Closure(): ?OverrideSource|null $overrides the texts administrators changed (none before installation)
     */
    public function __construct(
        private readonly string $langPath,
        private readonly string $cachePath,
        private string $locale = 'en',
        private readonly string $fallbackLocale = 'en',
        private readonly bool $checkFreshness = true,
        private readonly ?Closure $extensions = null,
        private readonly ?Closure $overrides = null,
        private readonly bool $pseudoLocales = false,
    ) {
    }

    public function locale(): string
    {
        return $this->locale;
    }

    /**
     * Switches the language for subsequent lookups. Unknown or malformed
     * codes are ignored, so a stale preference can never point outside the
     * language directory. Catalogues stay loaded, which keeps switching back
     * and forth (e-mails in each recipient's language) cheap.
     */
    public function setLocale(string $locale): void
    {
        if ($locale !== $this->locale && in_array($locale, $this->availableLocales(), true)) {
            $this->locale = $locale;
        }
    }

    /**
     * Installed languages: the directories in resources/lang, and the
     * made-up ones where they are switched on.
     *
     * @return list<string>
     */
    public function availableLocales(): array
    {
        if ($this->available === null) {
            $dirs = glob($this->langPath . '/*', GLOB_ONLYDIR) ?: [];
            $this->available = array_values(array_filter(
                array_map(basename(...), $dirs),
                static fn (string $code): bool => preg_match('/^[a-z]{2,3}(?:[_-][A-Za-z0-9]{2,8})*$/', $code) === 1,
            ));
            if ($this->pseudoLocales) {
                $this->available = [...$this->available, ...PseudoLocale::all()];
            }
        }
        return $this->available;
    }

    public function has(string $key): bool
    {
        return isset($this->catalogue()[$key]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function get(string $key, array $arguments = []): string
    {
        $pattern = $this->catalogue()[$key] ?? null;
        if ($pattern === null) {
            return $key;
        }
        if ($arguments === [] || !str_contains($pattern, '{')) {
            return $pattern;
        }

        $cacheKey = $this->locale . '|' . $key;
        if (!array_key_exists($cacheKey, $this->formatters)) {
            try {
                $this->formatters[$cacheKey] = new MessageFormatter($this->locale, $pattern);
            } catch (\IntlException) {
                $this->formatters[$cacheKey] = false; // invalid pattern: show it verbatim
            }
        }
        $formatter = $this->formatters[$cacheKey];
        if ($formatter === false) {
            return $pattern;
        }

        $arguments = array_map(
            static fn (mixed $v): mixed => $v instanceof \Stringable ? (string) $v : ($v instanceof \BackedEnum ? $v->value : $v),
            $arguments,
        );
        $result = $formatter->format($this->isolated($arguments, $cacheKey, $pattern));
        return $result === false ? $pattern : $result;
    }

    /**
     * Names and titles that run against the sentence, each as a unit of its
     * own (Language::isolate).
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function isolated(array $arguments, string $cacheKey, string $pattern): array
    {
        foreach ($arguments as $name => $value) {
            if (!is_string($value) || $value === '') {
                continue;
            }
            $isolated = Language::isolate($this->locale, $value);
            if ($isolated !== $value) {
                $this->selectors[$cacheKey] ??= preg_match_all('/\{\s*(\w+)\s*,\s*select\s*,/', $pattern, $matches) > 0 ? $matches[1] : [];
                if (!in_array($name, $this->selectors[$cacheKey], true)) {
                    $arguments[$name] = $isolated;
                }
            }
        }
        return $arguments;
    }

    /**
     * Whether a pattern can be read and filled in. Reading alone does not
     * tell: "{n, plural, one {a day} other {{n} days}}" is well-formed, but
     * uses n as a number and as text, which only shows when it is filled in.
     */
    public static function accepts(string $locale, string $pattern): bool
    {
        try {
            // 2 is a number, a date and a text.
            return new MessageFormatter($locale, $pattern)->format(array_fill_keys(PhrasePlaceholders::names($pattern), 2)) !== false;
        } catch (\IntlException) {
            return false;
        }
    }

    /**
     * Entire catalogue for a key prefix (used to ship phrases to JavaScript).
     *
     * @return array<string, string>
     */
    public function group(string $prefix): array
    {
        $prefix = rtrim($prefix, '.') . '.';
        return array_filter($this->catalogue(), static fn (string $k): bool => str_starts_with($k, $prefix), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The shipped phrases of a language, without what administrators changed.
     *
     * @return array<string, string>
     */
    public function defaults(string $locale): array
    {
        return $this->defaults[$locale] ??= $this->loadDefaults($locale);
    }

    /**
     * @return array<string, string>
     */
    private function catalogue(): array
    {
        return $this->catalogues[$this->locale] ??= $this->loadCatalogue($this->locale);
    }

    /**
     * The shipped phrases with the administrators' texts laid over them, in
     * a cache file of their own for each version of those texts.
     *
     * @return array<string, string>
     */
    private function loadCatalogue(string $locale): array
    {
        $source = $this->overrideSource ??= ($this->overrides !== null ? ($this->overrides)() : null) ?? false;
        $version = $source === false ? '' : $source->version();
        if ($source === false || preg_match('/^[a-z0-9]{1,32}$/', $version) !== 1) {
            return $this->defaults($locale);
        }
        [$key] = $this->extensionLanguages ??= $this->extensions !== null ? ($this->extensions)() : ['', []];
        $base = $this->cachePath . "/lang.{$locale}" . ($key !== '' ? ".{$key}" : '');
        $cacheFile = "{$base}.ov-{$version}.php";
        $defaults = $this->defaults($locale);
        // While developing, a newer build of the shipped phrases makes this one stale too.
        if (is_file($cacheFile) && (!$this->checkFreshness || (filemtime($cacheFile) ?: 0) >= (@filemtime("{$base}.php") ?: 0))) {
            $cached = PhpFile::load($cacheFile);
            if (self::isCatalogue($cached)) {
                return $cached;
            }
        }
        // Only phrases that exist: a text for a phrase an update removed stays unused.
        $catalogue = [...$defaults, ...array_intersect_key($source->phrases($locale), $defaults)];
        foreach (glob("{$base}.ov-*.php") ?: [] as $old) {
            @unlink($old);
        }
        PhpFile::cache($cacheFile, $catalogue);
        return $catalogue;
    }

    /**
     * The locale's phrases on top of the fallback language's, so a phrase
     * missing from a translation still shows up (in the fallback language).
     *
     * @return array<string, string>
     */
    private function loadDefaults(string $locale): array
    {
        [$key, $extensions] = $this->extensionLanguages ??= $this->extensions !== null ? ($this->extensions)() : ['', []];
        $cacheFile = $this->cachePath . "/lang.{$locale}" . ($key !== '' ? ".{$key}" : '') . '.php';
        $directories = ['' => $this->langPath];
        foreach ($extensions as $id => $directory) {
            $directories[$id . '::'] = $directory;
        }
        $sources = [];
        foreach ($directories as $directory) {
            $sources[] = $directory . '/' . $this->fallbackLocale;
            $sources[] = $directory . '/' . $locale;
        }
        if (is_file($cacheFile) && (!$this->checkFreshness || !$this->isStale($cacheFile, array_unique($sources)))) {
            $cached = PhpFile::load($cacheFile);
            if (self::isCatalogue($cached)) {
                return $cached;
            }
        }

        $catalogue = [];
        foreach ($directories as $prefix => $directory) {
            if ($locale !== $this->fallbackLocale) {
                $catalogue = [...$catalogue, ...$this->loadLocale($directory, $this->fallbackLocale, $prefix)];
            }
            $catalogue = [...$catalogue, ...$this->loadLocale($directory, $locale, $prefix)];
        }
        if (PseudoLocale::is($locale)) {
            $catalogue = array_map(static fn (string $pattern): string => PseudoLocale::phrase($locale, $pattern), $catalogue);
        }
        PhpFile::cache($cacheFile, $catalogue);
        return $catalogue;
    }

    /**
     * Whether a file from the cache holds a catalogue. This class wrote it,
     * and one phrase speaks for the thousands: looking at each of them would
     * take longer than all the phrases of a page.
     *
     * @phpstan-assert-if-true array<string, string> $data
     */
    private static function isCatalogue(mixed $data): bool
    {
        return is_array($data) && is_string(array_key_first($data)) && is_string(array_first($data));
    }

    /**
     * @return array<string, string>
     */
    private function loadLocale(string $directory, string $locale, string $prefix = ''): array
    {
        $flat = [];
        foreach (glob($directory . '/' . $locale . '/*.php') ?: [] as $file) {
            $phrases = require $file;
            if (is_array($phrases)) {
                $this->flatten($phrases, $prefix . basename($file, '.php'), $flat);
            }
        }
        return $flat;
    }

    /**
     * @param array<array-key, mixed> $phrases
     * @param array<string, string> $flat
     */
    private function flatten(array $phrases, string $prefix, array &$flat): void
    {
        foreach ($phrases as $key => $value) {
            $full = $prefix . '.' . $key;
            if (is_array($value)) {
                $this->flatten($value, $full, $flat);
            } else {
                $flat[$full] = Value::string($value);
            }
        }
    }

    /**
     * @param array<string> $sourceDirs
     */
    private function isStale(string $cacheFile, array $sourceDirs): bool
    {
        $cachedAt = filemtime($cacheFile) ?: 0;
        return array_any(
            $sourceDirs,
            // ">=" because modification times have one-second resolution.
            static fn (string $dir): bool => array_any(glob($dir . '/*.php') ?: [], static fn (string $f): bool => (filemtime($f) ?: 0) >= $cachedAt),
        );
    }
}
