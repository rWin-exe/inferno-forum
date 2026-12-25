<?php

declare(strict_types=1);

namespace Inferno\Support;

use DateTimeZone;
use IntlTimeZone;

/**
 * The time zones people can choose, by their names in the time zone
 * database ("Europe/Berlin").
 */
final class TimeZones
{
    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return DateTimeZone::listIdentifiers();
    }

    /**
     * The zones with a readable label each, for a form.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $names = self::names();
        return array_combine($names, array_map(self::label(...), $names));
    }

    public static function label(string $zone): string
    {
        return str_replace('_', ' ', $zone);
    }

    /**
     * The zone that a browser, a form or another forum means by a name, or
     * null when there is none. Browsers may still say "Asia/Calcutta" or
     * "Europe/Kiev": such older names lead to the one in use today.
     */
    public static function known(string $name): ?string
    {
        $names = self::names();
        if (in_array($name, $names, true)) {
            return $name;
        }
        if (preg_match('~^[A-Za-z][A-Za-z0-9_+/-]{1,59}$~', $name) !== 1) {
            return null;
        }
        // False for a name nobody knows, and for a zone too new for the ICU library.
        $canonical = IntlTimeZone::getCanonicalID($name);
        return $canonical ? array_find($names, static fn (string $zone): bool => IntlTimeZone::getCanonicalID($zone) === $canonical) : null;
    }
}
