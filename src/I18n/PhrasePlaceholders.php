<?php

declare(strict_types=1);

namespace Inferno\I18n;

use Closure;

/**
 * The arguments an ICU message uses, such as {name} or {count, plural, …}.
 * The text inside plural and select branches is message text, not an
 * argument: in "{count, plural, one {a day} other {# days}}" only "count" is.
 */
final class PhrasePlaceholders
{
    private const array COMPLEX = ['plural', 'selectordinal', 'select'];

    /**
     * @return list<string> the argument names, each once, in the order they first appear
     */
    public static function names(string $pattern): array
    {
        $names = [];
        $position = 0;
        self::message($pattern, $position, false, $names);
        return array_values(array_unique($names));
    }

    /**
     * The message with its text rewritten: what stands between the
     * arguments, also inside plural and select branches. Quoted parts
     * ("'{'") and the "#" of a plural stay as they are.
     *
     * @param Closure(string): string $map
     */
    public static function mapText(string $pattern, Closure $map): string
    {
        $names = [];
        $position = 0;
        return self::message($pattern, $position, false, $names, $map);
    }

    /**
     * Reads message text up to the end, or up to the "}" that closes a branch.
     *
     * @param list<string> $names
     * @param Closure(string): string|null $map what to make of the text
     * @return string what was read, with the text rewritten (empty without $map)
     */
    private static function message(string $pattern, int &$position, bool $inBranch, array &$names, ?Closure $map = null): string
    {
        $length = strlen($pattern);
        $result = '';
        $text = $position;
        // Adds the text read since the last argument, up to $end.
        $flush = static function (int $end) use (&$result, &$text, $pattern, $map): void {
            if ($map !== null && $end > $text) {
                $result .= implode('#', array_map(static fn (string $part): string => $part === '' ? '' : $map($part), explode('#', substr($pattern, $text, $end - $text))));
            }
            $text = $end;
        };
        while ($position < $length) {
            $char = $pattern[$position];
            if ($char === "'" && $position + 1 < $length && in_array($pattern[$position + 1], ['{', '}', '#', "'"], true)) {
                // ICU quoting: '' is an apostrophe, '{…' is literal text up to the next apostrophe.
                if ($pattern[$position + 1] === "'") {
                    $position += 2;
                    continue;
                }
                $flush($position);
                $end = strpos($pattern, "'", $position + 1);
                $position = $end === false ? $length : $end + 1;
                $result .= substr($pattern, $text, $position - $text);
                $text = $position;
                continue;
            }
            if ($char === '{') {
                $flush($position);
                $position++;
                $result .= '{' . self::argument($pattern, $position, $names, $map);
                $text = $position;
                continue;
            }
            if ($char === '}' && $inBranch) {
                $flush($position);
                $position++;
                return $result . '}';
            }
            $position++;
        }
        $flush($length);
        return $result;
    }

    /**
     * Reads one argument after its "{", up to and including its "}".
     *
     * @param list<string> $names
     * @param Closure(string): string|null $map
     */
    private static function argument(string $pattern, int &$position, array &$names, ?Closure $map): string
    {
        $start = $position;
        $name = self::word($pattern, $position);
        if ($name !== '') {
            $names[] = $name;
        }
        self::spaces($pattern, $position);
        if (($pattern[$position] ?? '') !== ',') {
            // "{name}", or something malformed: move past what is left of it.
            self::skipTo($pattern, $position);
            return substr($pattern, $start, $position - $start);
        }
        $position++;
        $type = self::word($pattern, $position);
        self::spaces($pattern, $position);
        if (!in_array($type, self::COMPLEX, true)) {
            // number, date, time and their styles: no arguments inside.
            self::skipTo($pattern, $position);
            return substr($pattern, $start, $position - $start);
        }
        if (($pattern[$position] ?? '') === ',') {
            $position++;
        }
        $result = substr($pattern, $start, $position - $start);
        $length = strlen($pattern);
        while ($position < $length) {
            $char = $pattern[$position++];
            $result .= $char;
            if ($char === '}') {
                return $result;
            }
            if ($char === '{') {
                $result .= self::message($pattern, $position, true, $names, $map);
            }
            // Else a selector ("one", "=0", "other"), "offset:1" or the space between them.
        }
        return $result;
    }

    private static function word(string $pattern, int &$position): string
    {
        self::spaces($pattern, $position);
        $start = $position;
        while ($position < strlen($pattern) && (ctype_alnum($pattern[$position]) || $pattern[$position] === '_')) {
            $position++;
        }
        return substr($pattern, $start, $position - $start);
    }

    private static function spaces(string $pattern, int &$position): void
    {
        while ($position < strlen($pattern) && ctype_space($pattern[$position])) {
            $position++;
        }
    }

    /** Moves past the "}" that closes the current argument, minding nested braces. */
    private static function skipTo(string $pattern, int &$position): void
    {
        $depth = 0;
        $length = strlen($pattern);
        while ($position < $length) {
            $char = $pattern[$position++];
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                if ($depth === 0) {
                    return;
                }
                $depth--;
            }
        }
    }
}
