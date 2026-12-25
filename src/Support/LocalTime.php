<?php

declare(strict_types=1);

namespace Inferno\Support;

use Inferno\View\Runtime;

/**
 * Times as a browser's date and time field (datetime-local) has them: in
 * the visitor's time zone, which the field itself does not carry.
 */
final class LocalTime
{
    /** A field's value as a timestamp, or null when it is no date and time. */
    public static function parse(string $value): ?int
    {
        $value = trim($value);
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
            $time = \DateTimeImmutable::createFromFormat('!' . $format, $value, Runtime::timezone());
            // A time a clock change skips, or 30 February, would come back as another time.
            if ($time !== false && $time->format($format) === $value) {
                return $time->getTimestamp();
            }
        }
        return null;
    }

    /** A timestamp as such a field's value. */
    public static function field(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(Runtime::timezone())->format('Y-m-d\TH:i');
    }
}
