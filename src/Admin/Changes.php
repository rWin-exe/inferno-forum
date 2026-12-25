<?php

declare(strict_types=1);

namespace Inferno\Admin;

/**
 * What an administrator changed, for the admin log: the fields whose value
 * differs between two snapshots, with the value before and after.
 *
 * Values are compared whole, before anything is shortened, so a change past
 * the cut is still recorded. They are stored compactly: long text keeps the
 * stretch around its first difference, long lists the items removed and
 * added. Secrets (passwords, tokens, keys) and e-mail addresses are never
 * stored: such a change is recorded as a change, without either value.
 *
 * @phpstan-type LogValue bool|int|float|string|list<string>|null
 * @phpstan-type Change array{field: string, from: LogValue, to: LogValue, excerpt?: true}
 */
final class Changes
{
    private const int MAX_TEXT = 300;
    private const int MAX_ITEMS = 50;
    /** Characters kept before the first difference of a long text. */
    private const int CONTEXT = 40;
    private const string SECRET = '/secret|password|token|api_?key|private_?key|e_?mail/i';
    public const string HIDDEN = '••••';

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param list<string>|null $fields the fields to compare; every field of $after by default
     * @param list<string> $byItem list fields recorded as the items removed and added, however short
     * @return list<Change>
     */
    public static function between(array $before, array $after, ?array $fields = null, array $byItem = []): array
    {
        $changes = [];
        foreach ($fields ?? array_keys($after) as $field) {
            if (!array_key_exists($field, $after)) {
                continue;
            }
            $from = $before[$field] ?? null;
            $to = $after[$field];
            if (self::comparable($from) === self::comparable($to)) {
                continue;
            }
            if (preg_match(self::SECRET, $field) === 1) {
                $changes[] = ['field' => $field, 'from' => self::HIDDEN, 'to' => self::HIDDEN];
            } elseif (is_string($from) && is_string($to) && max(mb_strlen($from), mb_strlen($to)) > self::MAX_TEXT) {
                $changes[] = ['field' => $field, ...self::textExcerpt($from, $to)];
            } elseif (is_array($from) && is_array($to) && (in_array($field, $byItem, true) || count($from) > self::MAX_ITEMS || count($to) > self::MAX_ITEMS)) {
                $changes[] = ['field' => $field, ...self::listExcerpt($from, $to)];
            } else {
                $changes[] = ['field' => $field, 'from' => self::value($from), 'to' => self::value($to)];
            }
        }
        return $changes;
    }

    /**
     * Permission entries of one group (globally or in a forum): each
     * permission whose value changed, as "allow", "deny" or "never", and
     * "inherit" (in a forum) or "unset" (globally) for no entry.
     *
     * @param array<string, \Inferno\Permission\PermissionValue|null> $before
     * @param array<string, \Inferno\Permission\PermissionValue|null> $after
     * @return list<Change>
     */
    public static function permissions(array $before, array $after, bool $inForum = true): array
    {
        $unset = $inForum ? 'inherit' : 'unset';
        $name = static fn (?\Inferno\Permission\PermissionValue $v): string => $v === null ? $unset : strtolower($v->name);
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $permission) {
            $from = $name($before[$permission] ?? null);
            $to = $name($after[$permission] ?? null);
            if ($from !== $to) {
                $changes[] = ['field' => $permission, 'from' => $from, 'to' => $to];
            }
        }
        return $changes;
    }

    /**
     * A field that was set from nothing (something created) or one whose
     * values the caller already knows differ.
     *
     * @return Change
     */
    public static function one(string $field, mixed $from, mixed $to): array
    {
        return preg_match(self::SECRET, $field) === 1
            ? ['field' => $field, 'from' => self::HIDDEN, 'to' => self::HIDDEN]
            : ['field' => $field, 'from' => self::value($from), 'to' => self::value($to)];
    }

    /**
     * The value as stored: scalars as they are (long text cut), lists of
     * scalars as lists of strings, anything else as JSON text.
     *
     * @return LogValue
     */
    public static function value(mixed $value): bool|int|float|string|array|null
    {
        $items = is_array($value) ? self::scalarList($value) : null;
        return match (true) {
            $value === null, is_bool($value), is_int($value), is_float($value) => $value,
            is_string($value) => self::cut($value),
            $value instanceof \BackedEnum => self::cut((string) $value->value),
            $items !== null => self::items($items),
            default => self::cut((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)),
        };
    }

    /**
     * The array as a list of scalars and nulls, or null when it is not one.
     *
     * @param array<mixed> $value
     * @return list<scalar|null>|null
     */
    private static function scalarList(array $value): ?array
    {
        if (!array_is_list($value)) {
            return null;
        }
        $list = [];
        foreach ($value as $entry) {
            if ($entry !== null && !is_scalar($entry)) {
                return null;
            }
            $list[] = $entry;
        }
        return $list;
    }

    /**
     * @param list<scalar|null> $values
     * @return list<string>
     */
    private static function items(array $values): array
    {
        $items = array_map(static fn (mixed $v): string => self::cut(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v), array_slice($values, 0, self::MAX_ITEMS));
        if (count($values) > self::MAX_ITEMS) {
            $items[] = '…';
        }
        return $items;
    }

    private static function cut(string $text): string
    {
        return mb_strlen($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT - 1) . '…' : $text;
    }

    /** The full value, for comparing: what is stored may be cut. */
    private static function comparable(mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Long text: the stretch around the first difference, so the change is
     * visible even far into the text.
     *
     * @return array{from: string, to: string, excerpt?: true}
     */
    private static function textExcerpt(string $from, string $to): array
    {
        $a = mb_str_split($from);
        $b = mb_str_split($to);
        $i = 0;
        while ($i < count($a) && $i < count($b) && $a[$i] === $b[$i]) {
            $i++;
        }
        if ($i < self::MAX_TEXT - self::CONTEXT * 2) {
            return ['from' => self::cut($from), 'to' => self::cut($to)];
        }
        $start = $i - self::CONTEXT;
        $part = static function (string $text) use ($start): string {
            $piece = mb_substr($text, $start, self::MAX_TEXT - 2);
            return '…' . $piece . (mb_strlen($text) > $start + self::MAX_TEXT - 2 ? '…' : '');
        };
        return ['from' => $part($from), 'to' => $part($to), 'excerpt' => true];
    }

    /**
     * Long lists: what was removed and what was added, so nothing hides past
     * the cut.
     *
     * @param array<mixed> $from
     * @param array<mixed> $to
     * @return array{from: LogValue, to: LogValue, excerpt?: true}
     */
    private static function listExcerpt(array $from, array $to): array
    {
        $strings = static fn (array $values): array => array_values(array_unique(array_map(
            static fn (mixed $v): string => is_scalar($v) ? (string) $v : (string) json_encode($v),
            $values,
        )));
        [$before, $after] = [$strings($from), $strings($to)];
        $removed = array_values(array_diff($before, $after));
        $added = array_values(array_diff($after, $before));
        if ($removed === [] && $added === []) {
            // Only the order changed.
            return ['from' => self::value($before), 'to' => self::value($after)];
        }
        return ['from' => self::items($removed), 'to' => self::items($added), 'excerpt' => true];
    }
}
