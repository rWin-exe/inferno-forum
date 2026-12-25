<?php

declare(strict_types=1);

namespace Inferno\Security;

use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Administrator-defined filters: words and phrases that hold back or
 * reject messages, and e-mail domains that cannot register.
 *
 * Words match case-insensitively as whole words; "*" matches any further
 * letters ("crypto*" also matches "cryptocurrency"). Domains match the
 * domain itself and, written as "*.example.com", any of its subdomains.
 */
final class ContentFilter
{
    private ?string $pattern = null;

    public function __construct(private readonly Settings $settings)
    {
    }

    /** The first filtered word or phrase found in any of the texts, or null. */
    public function match(string ...$texts): ?string
    {
        $pattern = $this->pattern();
        if ($pattern === '') {
            return null;
        }
        foreach ($texts as $text) {
            if (preg_match($pattern, $text, $m) === 1) {
                return $m[0];
            }
        }
        return null;
    }

    public function rejects(): bool
    {
        return $this->settings->string(Setting::FilteredWordsAction) === 'reject';
    }

    public function isEmailBlocked(string $email): bool
    {
        $domain = strtolower(trim((string) substr(strrchr($email, '@') ?: '', 1)));
        if ($domain === '') {
            return false;
        }
        foreach ($this->settings->lines(Setting::BlockedEmailDomains) as $entry) {
            $entry = strtolower(trim($entry));
            if ($entry === '') {
                continue;
            }
            if (str_starts_with($entry, '*.')) {
                $base = substr($entry, 2);
                if ($domain === $base || str_ends_with($domain, '.' . $base)) {
                    return true;
                }
            } elseif ($domain === ltrim($entry, '@')) {
                return true;
            }
        }
        return false;
    }

    private function pattern(): string
    {
        if ($this->pattern === null) {
            $alternatives = [];
            foreach ($this->settings->lines(Setting::FilteredWords) as $entry) {
                $entry = trim($entry);
                if ($entry === '') {
                    continue;
                }
                $alternatives[] = implode('\p{L}*', array_map(static fn (string $part): string => preg_quote($part, '/'), explode('*', $entry)));
            }
            $this->pattern = $alternatives === [] ? '' : '/(?<![\p{L}\p{N}])(?:' . implode('|', $alternatives) . ')(?![\p{L}\p{N}])/iu';
        }
        return $this->pattern;
    }
}
