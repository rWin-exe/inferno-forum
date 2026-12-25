<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

/** Reads numbers and dates as people and browsers write them. */
final class FieldInput
{
    /**
     * A number with a point before its decimal places and without zeros that
     * say nothing: "49.9" for "49,90". Null for anything else, and for one
     * with more than twelve digits before the point.
     */
    public static function number(string $text): ?string
    {
        $text = str_replace([' ', "\u{A0}", "\u{202F}"], '', $text);
        if (substr_count($text, ',') === 1 && !str_contains($text, '.')) {
            $text = str_replace(',', '.', $text);
        }
        if (preg_match('/^(-?)0*(\d{1,12})(?:\.(\d{1,12}))?$/D', $text, $m) !== 1) {
            return null;
        }
        $places = rtrim($m[3] ?? '', '0');
        $number = $m[2] . ($places === '' ? '' : '.' . $places);
        return $m[1] === '-' && $number !== '0' ? '-' . $number : $number;
    }

    /** How many decimal places a number from number() has. */
    public static function decimals(string $number): int
    {
        $point = strpos($number, '.');
        return $point === false ? 0 : strlen($number) - $point - 1;
    }

    /** A day as 2026-12-24, null when there is no such day. */
    public static function date(string $text): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null;
    }

    /** What a list is filtered by: the number itself, or a day as 20261224. */
    public static function comparable(FieldType $type, string $value): ?float
    {
        return match ($type) {
            FieldType::Number => (float) $value,
            FieldType::Date => (float) str_replace('-', '', $value),
            default => null,
        };
    }
}
