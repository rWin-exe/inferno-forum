<?php

declare(strict_types=1);

namespace Inferno\Support;

/**
 * A rough description of a browser from its user agent: enough for members
 * to recognise their own devices in their sign-in history and in sign-in
 * alerts. Parts that cannot be told are null.
 */
final class UserAgent
{
    /** Checked in order: many browsers also name the ones they are built on. */
    private const array BROWSERS = [
        '~\bEdg(?:e|A|iOS)?/~' => 'Edge',
        '~\bOPR/|\bOpera\b~' => 'Opera',
        '~\bSamsungBrowser/~' => 'Samsung Internet',
        '~\bVivaldi/~' => 'Vivaldi',
        '~\bYaBrowser/~' => 'Yandex Browser',
        '~\bFirefox/|\bFxiOS/~' => 'Firefox',
        '~\bChromium/~' => 'Chromium',
        '~\bChrome/|\bCriOS/~' => 'Chrome',
        '~\bVersion/[\d.]+.*\bSafari/~' => 'Safari',
    ];

    private const array SYSTEMS = [
        '~Windows~' => 'Windows',
        '~iPhone|iPod~' => 'iPhone',
        '~iPad~' => 'iPad',
        '~Android~' => 'Android',
        '~CrOS~' => 'ChromeOS',
        '~Mac OS X|Macintosh~' => 'macOS',
        '~Linux~' => 'Linux',
    ];

    /**
     * @return array{browser: ?string, system: ?string, mobile: bool}
     */
    public static function describe(string $agent): array
    {
        return [
            'browser' => self::find(self::BROWSERS, $agent),
            'system' => self::find(self::SYSTEMS, $agent),
            'mobile' => preg_match('~Mobile|Android|iPhone~', $agent) === 1,
        ];
    }

    /**
     * The name for the first pattern that matches.
     *
     * @param array<string, string> $patterns pattern => name
     */
    private static function find(array $patterns, string $agent): ?string
    {
        foreach ($patterns as $pattern => $name) {
            if (preg_match($pattern, $agent) === 1) {
                return $name;
            }
        }
        return null;
    }
}
