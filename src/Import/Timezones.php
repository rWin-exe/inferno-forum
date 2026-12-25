<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Support\TimeZones as Zones;

/**
 * Time zones for members of forums that stored only an offset from UTC in
 * hours (MyBB, phpBB 3.0, SMF 2.0). Each offset becomes the zone of the
 * place forums named for it in their lists ("+1:00 Berlin, Paris, …"),
 * so daylight saving time is handled from then on.
 */
final class Timezones
{
    private const array ZONES = [
        '-11' => 'Pacific/Pago_Pago', '-10' => 'Pacific/Honolulu', '-9.5' => 'Pacific/Marquesas', '-9' => 'America/Anchorage',
        '-8' => 'America/Los_Angeles', '-7' => 'America/Denver', '-6' => 'America/Chicago', '-5' => 'America/New_York',
        '-4.5' => 'America/Caracas', '-4' => 'America/Halifax', '-3.5' => 'America/St_Johns', '-3' => 'America/Sao_Paulo',
        '-2' => 'Atlantic/South_Georgia', '-1' => 'Atlantic/Azores', '0' => 'Europe/London', '1' => 'Europe/Berlin',
        '2' => 'Europe/Athens', '3' => 'Europe/Moscow', '3.5' => 'Asia/Tehran', '4' => 'Asia/Dubai', '4.5' => 'Asia/Kabul',
        '5' => 'Asia/Karachi', '5.5' => 'Asia/Kolkata', '5.75' => 'Asia/Kathmandu', '6' => 'Asia/Dhaka', '6.5' => 'Asia/Yangon',
        '7' => 'Asia/Bangkok', '8' => 'Asia/Shanghai', '8.5' => 'Asia/Pyongyang', '8.75' => 'Australia/Eucla', '9' => 'Asia/Tokyo',
        '9.5' => 'Australia/Adelaide', '10' => 'Australia/Sydney', '10.5' => 'Australia/Lord_Howe', '11' => 'Pacific/Noumea',
        '11.5' => 'Pacific/Norfolk', '12' => 'Pacific/Auckland', '12.75' => 'Pacific/Chatham', '13' => 'Pacific/Tongatapu',
        '14' => 'Pacific/Kiritimati',
    ];

    /** The zone for an offset in hours ("1", "-3.5", "+5.75") or a zone's name; '' for anything else, also an offset no one lives at. */
    public static function fromOffset(string $offset): string
    {
        $offset = trim($offset);
        if (!is_numeric($offset)) {
            return Zones::known($offset) ?? '';
        }
        $key = rtrim(rtrim(number_format((float) $offset, 2, '.', ''), '0'), '.');
        return self::ZONES[$key === '-0' ? '0' : $key] ?? '';
    }
}
