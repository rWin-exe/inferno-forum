<?php

declare(strict_types=1);

namespace Inferno\Extension;

use Inferno\Kernel\Application;
use Inferno\Support\Value;
use Inferno\View\Hooks;
use JsonException;

/**
 * An extension's extension.json, checked: who it is, which version, where its
 * code lives, what it needs, and which template hooks it fills with views of
 * its own. It lives in extensions/<vendor>/<name>/, and its id is that path.
 */
final readonly class Manifest
{
    public const string FILE = 'extension.json';

    /** "vendor/name": lower-case letters, digits and hyphens, as the directories are named. */
    public const string ID_PATTERN = '[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?\/[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?';

    /**
     * @param array<string, string> $requires "inferno", "php" or another extension's id => version constraint
     * @param array<string, string> $hooks template hook => the extension's view that fills it
     */
    private function __construct(
        public string $id,
        public string $name,
        public string $description,
        public string $version,
        public string $author,
        public string $url,
        public string $namespace,
        public string $class,
        public array $requires,
        public array $hooks,
        public string $directory,
    ) {
    }

    public static function isValidId(string $id): bool
    {
        return preg_match('/^' . self::ID_PATTERN . '$/', $id) === 1;
    }

    /**
     * @throws InvalidManifest
     */
    public static function load(string $directory, string $id): self
    {
        $file = $directory . '/' . self::FILE;
        if (!is_file($file)) {
            throw new InvalidManifest($id, ['Its files are missing (no extension.json).'], missing: true);
        }
        try {
            $data = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidManifest($id, ["extension.json is not valid JSON ({$e->getMessage()})."]);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidManifest($id, ['extension.json must hold an object.']);
        }
        $data = Value::map($data);

        $problems = [];
        $text = static function (string $key, int $max, bool $required = false) use ($data, &$problems): string {
            $value = $data[$key] ?? null;
            if ($value === null || $value === '') {
                if ($required) {
                    $problems[] = "\"{$key}\" is missing.";
                }
                return '';
            }
            if (!is_string($value) || trim($value) !== $value || mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $problems[] = "\"{$key}\" must be text of at most {$max} characters, without line breaks or spaces around it.";
                return '';
            }
            return $value;
        };

        if (($data['id'] ?? null) !== $id) {
            $problems[] = "\"id\" must be \"{$id}\", as its directory is named.";
        }
        $name = $text('name', 80, required: true);
        $description = $text('description', 300);
        $version = $text('version', 40, required: true);
        if ($version !== '' && preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/', $version) !== 1) {
            $problems[] = '"version" must be a version such as "1.0.0".';
        }
        $author = $text('author', 80);
        $url = $text('url', 255);
        if ($url !== '' && (preg_match('~^https?://[^\s/$.?#][^\s]*$~i', $url) !== 1 || filter_var($url, FILTER_VALIDATE_URL) === false)) {
            $problems[] = '"url" must be a web address (https://…).';
        }

        $namespace = $text('namespace', 120);
        if ($namespace !== '' && preg_match('/^[A-Z][A-Za-z0-9_]*(?:\\\\[A-Z][A-Za-z0-9_]*)*\\\\$/', $namespace) !== 1) {
            $problems[] = '"namespace" must be a PHP namespace ending in a backslash, such as "Acme\\\\Hello\\\\".';
        } elseif (str_starts_with($namespace, 'Inferno\\')) {
            $problems[] = '"namespace" must not be the board\'s own (Inferno\\).';
        }
        $class = $text('class', 200);
        if ($class !== '' && ($namespace === '' || !str_starts_with($class, $namespace) || preg_match('/^[A-Za-z0-9_\\\\]+$/', $class) !== 1)) {
            $problems[] = '"class" must be a class in the extension\'s namespace.';
        }
        if ($namespace === '' && is_dir($directory . '/src')) {
            $problems[] = '"namespace" is needed for the code in src/.';
        }

        $requires = [];
        foreach (self::map($data, 'requires', $problems) as $what => $constraint) {
            if ($what !== 'inferno' && $what !== 'php' && !self::isValidId($what)) {
                $problems[] = "\"requires\" names \"{$what}\": only \"inferno\", \"php\" and other extensions (vendor/name) can be required.";
            } elseif ($what === $id) {
                $problems[] = '"requires" names the extension itself.';
            } elseif (!VersionConstraint::isValid($constraint)) {
                $problems[] = "\"requires\" has \"{$constraint}\" for \"{$what}\", which is not a version constraint such as \">=1.0\" or \"^1.2\".";
            } else {
                $requires[$what] = $constraint;
            }
        }

        $hooks = [];
        foreach (self::map($data, 'hooks', $problems) as $hook => $view) {
            if (!in_array($hook, Hooks::NAMES, true)) {
                $problems[] = "\"hooks\" names \"{$hook}\", which the board does not have.";
            } elseif (preg_match('~^[a-z0-9_][a-z0-9_/-]*$~i', $view) !== 1 || str_contains($view, '//')) {
                $problems[] = "\"hooks\" gives \"{$view}\" for \"{$hook}\": name a view in views/ without \".html\".";
            } elseif (!is_file($directory . '/views/' . $view . '.html')) {
                $problems[] = "\"hooks\" gives \"{$view}\" for \"{$hook}\", but views/{$view}.html does not exist.";
            } else {
                $hooks[$hook] = $view;
            }
        }

        if ($problems !== []) {
            throw new InvalidManifest($id, $problems);
        }
        return new self($id, $name, $description, $version, $author, $url, $namespace, $class, $requires, $hooks, $directory);
    }

    /**
     * Why this board cannot run the extension (its own or PHP's version), or
     * null. Other extensions it needs are checked by those who know which
     * are installed.
     */
    public function incompatibility(): ?ExtensionProblem
    {
        foreach (['inferno' => ['Inferno Forum', Application::VERSION], 'php' => ['PHP', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION]] as $what => [$label, $version]) {
            if (isset($this->requires[$what]) && !VersionConstraint::satisfies($version, $this->requires[$what])) {
                return new ExtensionProblem('needs', ['what' => $label, 'constraint' => $this->requires[$what], 'actual' => $version]);
            }
        }
        return null;
    }

    /**
     * @return array<string, string> the other extensions it needs => version constraint
     */
    public function requiredExtensions(): array
    {
        return array_filter($this->requires, static fn (string $what): bool => $what !== 'inferno' && $what !== 'php', ARRAY_FILTER_USE_KEY);
    }

    public function path(string $relative = ''): string
    {
        return $relative === '' ? $this->directory : $this->directory . '/' . ltrim($relative, '/');
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $problems
     * @return array<string, string>
     */
    private static function map(array $data, string $key, array &$problems): array
    {
        $value = $data[$key] ?? [];
        if ($value === []) {
            return [];
        }
        if (!is_array($value) || array_is_list($value)) {
            $problems[] = "\"{$key}\" must be an object of texts.";
            return [];
        }
        $map = [];
        foreach ($value as $name => $text) {
            if (!is_string($text)) {
                $problems[] = "\"{$key}\" must be an object of texts.";
                return [];
            }
            $map[(string) $name] = $text;
        }
        return $map;
    }
}
