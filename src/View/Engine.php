<?php

declare(strict_types=1);

namespace Inferno\View;

use Closure;
use Inferno\Support\Files;
use Inferno\Support\PhpFile;
use Inferno\Support\Value;
use Throwable;

/**
 * Renders compiled templates with layout inheritance, sections, stacks and
 * partials. Compiled closures are loaded once per process; in production the
 * compiled files live in OPcache and no freshness checks are performed.
 */
final class Engine
{
    /** @var array<string, mixed> */
    private array $shared = [];
    /** @var array<string, Closure(self, array<string, mixed>): void> */
    private array $loaded = [];
    /** @var array<string, string> */
    private array $sections = [];
    /** @var list<string> */
    private array $sectionStack = [];
    /** @var array<string, list<string>> */
    private array $stacks = [];
    /** @var list<string> */
    private array $pushStack = [];
    /** @var array<int, string> render depth => parent layout */
    private array $parents = [];
    private int $depth = 0;
    /** @var array<string, string> */
    private array $errors = [];
    private string $csrfToken = '';
    private string $nonce = '';
    /** @var array<string, array{0: string, 1: string}>|null extension id => [views directory, version] */
    private ?array $extensionViewDirectories = null;

    /**
     * @param Closure(): array<string, array{0: string, 1: string}>|null $extensionViews the views of the extensions
     *        that run (id => [directory, version]), asked for the first time one is rendered
     * @param Closure(Throwable, string, string): void|null $hookFailed told when an extension fails in a template hook
     *        (the error, the extension, the hook); without it the error is thrown
     */
    public function __construct(
        private readonly string $viewsPath,
        private readonly string $cachePath,
        private readonly bool $checkFreshness = true,
        private readonly TemplateCompiler $compiler = new TemplateCompiler(),
        private readonly ?Hooks $hooks = null,
        private readonly ?Closure $extensionViews = null,
        private readonly ?Closure $hookFailed = null,
    ) {
    }

    public function share(string $key, mixed $value): void
    {
        $this->shared[$key] = $value;
    }

    public function shared(string $key, mixed $default = null): mixed
    {
        return $this->shared[$key] ?? $default;
    }

    public function setCsrfToken(string $token): void
    {
        $this->csrfToken = $token;
    }

    public function csrfToken(): string
    {
        return $this->csrfToken;
    }

    public function setNonce(string $nonce): void
    {
        $this->nonce = $nonce;
    }

    public function nonce(): string
    {
        return $this->nonce;
    }

    /**
     * @param array<string, string> $errors
     */
    public function setErrors(array $errors): void
    {
        $this->errors = $errors;
    }

    public function exists(string $name): bool
    {
        try {
            return is_file($this->sourcePath($name));
        } catch (TemplateException) {
            return false;
        }
    }

    /**
     * What extensions put in a template hook: `@hook('post.author', ['post' => $post])`.
     * An extension that fails there is left out of the page (and logged), so
     * the page still works.
     *
     * @param array<string, mixed> $data
     */
    public function hook(string $name, array $data = []): string
    {
        $handlers = $this->hooks?->handlers($name) ?? [];
        $output = '';
        foreach ($handlers as ['owner' => $owner, 'handler' => $handler, 'data' => $provider]) {
            $sections = count($this->sectionStack);
            $pushes = count($this->pushStack);
            try {
                if ($handler instanceof Closure) {
                    $output .= e($handler([...$this->shared, ...$data]));
                } else {
                    $output .= $this->render($handler, $provider !== null ? [...$data, ...$this->provide($provider, $data)] : $data);
                }
            } catch (Throwable $e) {
                // render() closed its output buffers; sections or pushes it opened are dropped too.
                array_splice($this->sectionStack, $sections);
                array_splice($this->pushStack, $pushes);
                if ($this->hookFailed === null) {
                    throw $e;
                }
                ($this->hookFailed)($e, $owner, $name);
            }
        }
        return $output;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $name, array $data = []): string
    {
        if ($this->depth === 0) {
            $this->sections = [];
            $this->sectionStack = [];
            $this->stacks = [];
            $this->pushStack = [];
            $this->parents = [];
        }

        $this->depth++;
        $bufferLevel = ob_get_level();
        try {
            $variables = $data === [] ? $this->shared : [...$this->shared, ...$data];
            $output = $this->evaluate($name, $variables);

            // A template that called @extends hands its sections to the parent.
            while (isset($this->parents[$this->depth])) {
                $parent = $this->parents[$this->depth];
                unset($this->parents[$this->depth]);
                $output = $this->evaluate($parent, $variables);
            }
            return $output;
        } catch (Throwable $e) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            unset($this->parents[$this->depth]);
            throw $e;
        } finally {
            $this->depth--;
        }
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function evaluate(string $name, array $variables): string
    {
        $template = $this->loaded[$name] ??= $this->load($name);
        ob_start();
        $template($this, $variables);
        return (string) ob_get_clean();
    }

    public function extend(string $layout): void
    {
        $this->parents[$this->depth] = $layout;
    }

    public function startSection(string $name): void
    {
        $this->sectionStack[] = $name;
        ob_start();
    }

    public function stopSection(): void
    {
        $name = array_pop($this->sectionStack) ?? throw new TemplateException('@endsection without matching @section.');
        $content = (string) ob_get_clean();
        // The most derived template renders first, so the first definition wins.
        $this->sections[$name] ??= $content;
    }

    public function setSection(string $name, mixed $content): void
    {
        $this->sections[$name] ??= e($content);
    }

    public function hasSection(string $name): bool
    {
        return isset($this->sections[$name]) && trim($this->sections[$name]) !== '';
    }

    public function yieldSection(string $name, mixed $default = ''): string
    {
        return $this->sections[$name] ?? e($default);
    }

    public function startPush(string $stack): void
    {
        $this->pushStack[] = $stack;
        ob_start();
    }

    public function stopPush(): void
    {
        $stack = array_pop($this->pushStack) ?? throw new TemplateException('@endpush without matching @push.');
        $this->stacks[$stack][] = (string) ob_get_clean();
    }

    public function yieldStack(string $stack): string
    {
        return implode('', $this->stacks[$stack] ?? []);
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="_token" value="' . e($this->csrfToken) . '">';
    }

    public function nonceAttribute(): string
    {
        return 'nonce="' . e($this->nonce) . '"';
    }

    public function hasError(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    public function error(string $field): string
    {
        return $this->errors[$field] ?? '';
    }

    /**
     * Compiles every template ahead of time (deployment step).
     *
     * @return int number of templates compiled
     */
    /**
     * What a hook's data provider adds for its view.
     *
     * @param Closure|array{0: class-string, 1: string} $provider
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function provide(Closure|array $provider, array $data): array
    {
        $callable = $provider instanceof Closure ? $provider : [Runtime::container()->get($provider[0]), $provider[1]];
        if (!is_callable($callable)) {
            throw new TemplateException('A template hook\'s data provider cannot be called.');
        }
        $variables = $callable([...$this->shared, ...$data]);
        return is_array($variables) ? Value::map($variables) : throw new TemplateException('A template hook\'s data provider must return an array.');
    }

    public function warm(): int
    {
        $count = 0;
        $directories = ['' => $this->viewsPath];
        foreach ($this->extensionViewDirectories() as $id => [$directory]) {
            $directories[$id . '::'] = $directory;
        }
        foreach ($directories as $prefix => $directory) {
            foreach (Files::below($directory) as $file) {
                if ($file->getExtension() !== 'html') {
                    continue;
                }
                $name = $prefix . str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($directory) + 1, -5));
                PhpFile::writeRaw($this->compiledPath($name), $this->compile($name));
                $count++;
            }
        }
        return $count;
    }

    /**
     * @return Closure(self, array<string, mixed>): void
     */
    private function load(string $name): Closure
    {
        $compiled = $this->compiledPath($name);
        // ">=": modification times have one-second resolution, so a template changed in the
        // same second it was compiled must count as stale (production skips this check).
        if (!is_file($compiled) || ($this->checkFreshness && (filemtime($this->sourcePath($name)) ?: 0) >= (filemtime($compiled) ?: 0))) {
            $code = $this->compile($name);
            if (!PhpFile::cacheRaw($compiled, $code)) {
                // The file there may be of an older template, so this page runs what would be in it now.
                $closure = eval(substr($code, strlen('<?php')));
            }
        }

        $closure ??= PhpFile::load($compiled);
        if (!$closure instanceof Closure) {
            throw new TemplateException("Compiled template {$name} is corrupt.");
        }
        return $closure;
    }

    private function compile(string $name): string
    {
        $source = $this->sourcePath($name);
        if (!is_file($source)) {
            throw new TemplateException("Template not found: {$name}");
        }
        return $this->compiler->compile((string) file_get_contents($source), $name);
    }

    /**
     * The board's views by name ("thread/view"); an extension's with its id
     * in front ("acme/hello::badge", from its views/ directory).
     */
    private function sourcePath(string $name): string
    {
        [$directory, $view] = $this->locate($name);
        return $directory . '/' . $view . '.html';
    }

    /**
     * An extension's compiled views carry its version in their names, so a
     * new version never runs with the old one's.
     */
    private function compiledPath(string $name): string
    {
        if (!str_contains($name, '::')) {
            return $this->cachePath . '/' . str_replace('/', '.', $this->locate($name)[1]) . '.php';
        }
        [$id, $view] = explode('::', $name, 2);
        [, $version] = $this->extensionViewDirectories()[$id] ?? throw new TemplateException("Template not found: {$name}");
        return $this->cachePath . '/ext.' . str_replace('/', '.', $id) . '.' . $version . '~' . str_replace('/', '.', $this->locate($name)[1]) . '.php';
    }

    /**
     * @return array{0: string, 1: string} the directory and the view's name in it
     */
    private function locate(string $name): array
    {
        $directory = $this->viewsPath;
        $view = $name;
        if (str_contains($name, '::')) {
            [$id, $view] = explode('::', $name, 2);
            // Only extensions that run have views; the id is a key here, never part of a path.
            $directory = ($this->extensionViewDirectories()[$id] ?? throw new TemplateException("Template not found: {$name}"))[0];
        }
        if (preg_match('~^[a-z0-9_][a-z0-9_/-]*$~i', $view) !== 1 || str_contains($view, '//')) {
            throw new TemplateException("Invalid template name: {$name}");
        }
        return [$directory, $view];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    private function extensionViewDirectories(): array
    {
        return $this->extensionViewDirectories ??= $this->extensionViews !== null ? ($this->extensionViews)() : [];
    }
}
