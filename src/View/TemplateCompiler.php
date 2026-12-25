<?php

declare(strict_types=1);

namespace Inferno\View;

/**
 * Compiles Inferno templates into plain PHP closures.
 *
 *   {{ expr }}        escaped output (Htmlable values pass through untouched)
 *   {!! expr !!}      raw output — only for trusted, already-safe markup
 *   @{{ ... }}        literal "{{ ... }}"
 *   {{-- note --}}    comment, removed at compile time
 *   @directive(args)  control flow, layouts and helpers (see DIRECTIVES)
 *
 * Unknown "@word" sequences (e-mail addresses, CSS at-rules, @mentions in
 * copy) are left untouched. Literal "<?" in template text is neutralised.
 */
final class TemplateCompiler
{
    /** Directives that take no arguments and map to fixed code. */
    private const array SIMPLE = [
        'else' => '<?php else: ?>',
        'endif' => '<?php endif; ?>',
        'endunless' => '<?php endif; ?>',
        'endisset' => '<?php endif; ?>',
        'endforeach' => '<?php endforeach; ?>',
        'endfor' => '<?php endfor; ?>',
        'endwhile' => '<?php endwhile; ?>',
        'endsection' => '<?php $__env->stopSection(); ?>',
        'endpush' => '<?php $__env->stopPush(); ?>',
        'endauth' => '<?php endif; ?>',
        'endguest' => '<?php endif; ?>',
        'endcan' => '<?php endif; ?>',
        'enderror' => '<?php endif; ?>',
        'csrf' => '<?php echo $__env->csrfField(); ?>',
        'nonce' => '<?php echo $__env->nonceAttribute(); ?>',
        'auth' => '<?php if (!$visitor->isGuest): ?>',
        'guest' => '<?php if ($visitor->isGuest): ?>',
    ];

    /** Directives that require an argument list. */
    private const array WITH_ARGS = [
        'if', 'elseif', 'unless', 'isset', 'foreach', 'forelse', 'for', 'while', 'extends', 'section',
        'yield', 'hasSection', 'push', 'stack', 'include', 't', 'json', 'class', 'checked', 'selected',
        'disabled', 'required', 'readonly', 'icon', 'can', 'error', 'use', 'endempty', 'hook',
    ];

    /** @var list<int> */
    private array $forelseStack = [];
    private int $forelseCounter = 0;
    /** @var list<string> */
    private array $uses = [];
    private string $name = '';

    /** Imported into every compiled template. */
    private const array DEFAULT_USES = ['Inferno\\Permission\\Permission', 'SortDirection'];

    public function compile(string $source, string $name = 'template'): string
    {
        $this->uses = self::DEFAULT_USES;
        $this->name = $name;

        $source = preg_replace('/\{\{--.*?--\}\}/s', '', $source) ?? $source;
        try {
            $body = $this->compileBody($source);
            if ($this->forelseStack !== []) {
                throw new TemplateException("Unclosed @forelse in {$name}.");
            }
        } finally {
            // Always leave the compiler clean for the next template, even after an error.
            $this->forelseStack = [];
            $this->forelseCounter = 0;
        }

        $uses = implode('', array_map(static fn (string $u): string => "use {$u};\n", array_unique($this->uses)));

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace Inferno\\View;\n\n{$uses}\n"
            . "/* Compiled from template: " . str_replace('*/', '', $name) . " */\n"
            . "return static function (\\Inferno\\View\\Engine \$__env, array \$__data): void {\n"
            . "\\extract(\$__data, \\EXTR_SKIP);\n"
            . "?>{$body}<?php\n};\n";
    }

    /** Argument-less terminators recognised even when glued to text ("hidden@endif"). */
    private const array TERMINATORS = [
        'else', 'endif', 'endunless', 'endisset', 'endforeach', 'endforelse', 'endfor', 'endwhile',
        'endauth', 'endguest', 'endcan', 'enderror', 'endsection', 'endpush', 'endempty',
    ];

    private function compileBody(string $source): string
    {
        $output = '';
        $length = strlen($source);
        $position = 0;
        $lastDirectiveEnd = -1;

        while ($position < $length) {
            if (preg_match('/@\{\{|\{!!|\{\{|@(\w+)/', $source, $m, PREG_OFFSET_CAPTURE, $position) !== 1) {
                $output .= $this->text(substr($source, $position));
                break;
            }

            $start = $m[0][1];
            $output .= $this->text(substr($source, $position, $start - $position));
            $token = $m[0][0];

            if ($token === '@{{') {
                $output .= '{{';
                $position = $start + 3;
                continue;
            }

            if ($token === '{!!' || $token === '{{') {
                $close = $token === '{!!' ? '!!}' : '}}';
                $end = strpos($source, $close, $start + strlen($token));
                if ($end === false) {
                    throw new TemplateException("Unclosed {$token} in {$this->name} at line {$this->line($source, $start)}.");
                }
                $expression = trim(substr($source, $start + strlen($token), $end - $start - strlen($token)));
                if ($expression === '') {
                    throw new TemplateException("Empty echo in {$this->name} at line {$this->line($source, $start)}.");
                }
                $function = $token === '{!!' ? 'raw' : 'e';
                $output .= "<?php echo \\Inferno\\View\\{$function}({$expression}); ?>";
                $position = $end + strlen($close);
                /* PHP swallows one newline after a closing tag; preserve the line break. */
                if (($source[$position] ?? '') === "\n") {
                    $output .= "\n";
                }
                continue;
            }

            // Directive
            $directive = $m[1][0] ?? throw new TemplateException("Unexpected token in {$this->name}.");
            $afterName = $start + 1 + strlen($directive);

            // "@x" right after a word character is normally text (e-mail addresses), unless it
            // directly continues a previous directive ("@else@icon"), is a terminator such as
            // "autofocus@endif" not followed by more of a word/domain, or is a known directive
            // followed by an argument list ("text@elseif (...)") -- addresses never are.
            $glued = $start > 0 && preg_match('/\w/', $source[$start - 1]) === 1;
            $known = isset(self::SIMPLE[$directive]) || in_array($directive, self::WITH_ARGS, true) || in_array($directive, ['empty', 'endforelse', 'endempty', 'break', 'continue', 'php'], true);
            if ($glued && $start !== $lastDirectiveEnd
                && !(in_array($directive, self::TERMINATORS, true) && preg_match('/[\w.]/', $source[$afterName] ?? ' ') !== 1)
                && !($known && preg_match('/\G[ \t]*\(/', $source, $unused, 0, $afterName) === 1)) {
                $output .= $this->text('@' . $directive);
                $position = $afterName;
                continue;
            }

            if ($directive === 'php') {
                $argument = $this->readArguments($source, $afterName);
                if ($argument !== null) {
                    $output .= "<?php {$argument[0]}; ?>";
                    $position = $argument[1];
                } else {
                    $end = strpos($source, '@endphp', $afterName);
                    if ($end === false) {
                        throw new TemplateException("Unclosed @php in {$this->name}.");
                    }
                    $output .= '<?php ' . substr($source, $afterName, $end - $afterName) . ' ?>';
                    $position = $end + strlen('@endphp');
                }
                continue;
            }

            if ($directive === 'verbatim') {
                $end = strpos($source, '@endverbatim', $afterName);
                if ($end === false) {
                    throw new TemplateException("Unclosed @verbatim in {$this->name}.");
                }
                $output .= $this->text(substr($source, $afterName, $end - $afterName));
                $position = $end + strlen('@endverbatim');
                continue;
            }

            $arguments = $this->readArguments($source, $afterName);
            $compiled = $this->compileDirective($directive, $arguments[0] ?? null, $source, $start);

            if ($compiled === null) {
                // Not a directive we know: emit verbatim.
                $output .= $this->text('@' . $directive);
                $position = $afterName;
                continue;
            }

            $output .= $compiled;
            $position = $arguments[1] ?? $afterName;
            $lastDirectiveEnd = $position;
        }

        return $output;
    }

    private function compileDirective(string $name, ?string $args, string $source, int $offset): ?string
    {
        if (isset(self::SIMPLE[$name])) {
            return self::SIMPLE[$name];
        }

        // Directives whose argument list is optional.
        switch ($name) {
            case 'empty':
                if ($args !== null) {
                    return "<?php if (empty({$args})): ?>";
                }
                $id = array_last($this->forelseStack)
                    ?? throw new TemplateException("@empty without @forelse in {$this->name} at line {$this->line($source, $offset)}.");
                return "<?php endforeach; if (\$__empty_{$id}): ?>";
            case 'endforelse':
                array_pop($this->forelseStack) ?? throw new TemplateException("@endforelse without @forelse in {$this->name}.");
                return '<?php endif; ?>';
            case 'endempty':
                return '<?php endif; ?>';
            case 'break':
                return $args === null ? '<?php break; ?>' : "<?php if ({$args}) break; ?>";
            case 'continue':
                return $args === null ? '<?php continue; ?>' : "<?php if ({$args}) continue; ?>";
        }

        if (!in_array($name, self::WITH_ARGS, true)) {
            return null;
        }
        if ($args === null) {
            throw new TemplateException("@{$name} requires arguments in {$this->name} at line {$this->line($source, $offset)}.");
        }

        return match ($name) {
            'if' => "<?php if ({$args}): ?>",
            'elseif' => "<?php elseif ({$args}): ?>",
            'unless' => "<?php if (!({$args})): ?>",
            'isset' => "<?php if (isset({$args})): ?>",
            'foreach' => "<?php foreach ({$args}): ?>",
            'forelse' => $this->openForelse($args),
            'for' => "<?php for ({$args}): ?>",
            'while' => "<?php while ({$args}): ?>",
            'extends' => "<?php \$__env->extend({$args}); ?>",
            'section' => count($this->splitArguments($args)) > 1
                ? "<?php \$__env->setSection({$args}); ?>"
                : "<?php \$__env->startSection({$args}); ?>",
            'yield' => "<?php echo \$__env->yieldSection({$args}); ?>",
            'hasSection' => "<?php if (\$__env->hasSection({$args})): ?>",
            'push' => "<?php \$__env->startPush({$args}); ?>",
            'stack' => "<?php echo \$__env->yieldStack({$args}); ?>",
            'hook' => "<?php echo \$__env->hook({$args}); ?>",
            'include' => "<?php echo \$__env->render({$args}); ?>",
            't' => "<?php echo \\Inferno\\View\\e(\\Inferno\\View\\t({$args})); ?>",
            'json' => "<?php echo \\Inferno\\View\\json({$args}); ?>",
            'class' => "<?php echo \\Inferno\\View\\class_attribute({$args}); ?>",
            'checked', 'selected', 'disabled', 'required', 'readonly' => "<?php if ({$args}) echo '{$name}'; ?>",
            'icon' => "<?php echo \\Inferno\\View\\icon({$args}); ?>",
            'can' => "<?php if (\$visitor->can({$args})): ?>",
            'error' => "<?php if (\$__env->hasError({$args})): \$message = \$__env->error({$args}); ?>",
            'use' => $this->addUse($args),
            default => null,
        };
    }

    private function openForelse(string $args): string
    {
        $id = ++$this->forelseCounter;
        $this->forelseStack[] = $id;
        return "<?php \$__empty_{$id} = true; foreach ({$args}): \$__empty_{$id} = false; ?>";
    }

    private function addUse(string $args): string
    {
        $class = trim($args, " \t'\"");
        if (preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*(\s+as\s+[A-Za-z_][A-Za-z0-9_]*)?$/', $class) !== 1) {
            throw new TemplateException("Invalid @use({$args}) in {$this->name}.");
        }
        $this->uses[] = ltrim($class, '\\');
        return '';
    }

    /**
     * Reads a parenthesised argument list starting at $offset (spaces allowed
     * before the opening parenthesis), honouring quoted strings.
     *
     * @return array{0: string, 1: int}|null [inner arguments, offset after ")"]
     */
    private function readArguments(string $source, int $offset): ?array
    {
        $length = strlen($source);
        $i = $offset;
        while ($i < $length && ($source[$i] === ' ' || $source[$i] === "\t")) {
            $i++;
        }
        if ($i >= $length || $source[$i] !== '(') {
            return null;
        }

        $depth = 0;
        $quote = null;
        for ($j = $i; $j < $length; $j++) {
            $char = $source[$j];
            if ($quote !== null) {
                if ($char === '\\') {
                    $j++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return [substr($source, $i + 1, $j - $i - 1), $j + 1];
                }
            }
        }

        throw new TemplateException("Unbalanced parentheses in {$this->name} at line {$this->line($source, $offset)}.");
    }

    /**
     * Splits a top-level comma separated argument list.
     *
     * @return list<string>
     */
    private function splitArguments(string $args): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $current = '';
        $length = strlen($args);
        for ($i = 0; $i < $length; $i++) {
            $char = $args[$i];
            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $args[++$i];
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if (trim($current) !== '') {
            $parts[] = trim($current);
        }
        return $parts;
    }

    /** Escapes literal PHP open tags that appear in template text. */
    private function text(string $text): string
    {
        return str_contains($text, '<?') ? str_replace('<?', "<?php echo '<?'; ?>", $text) : $text;
    }

    private function line(string $source, int $offset): int
    {
        return substr_count($source, "\n", 0, min($offset, strlen($source))) + 1;
    }
}
