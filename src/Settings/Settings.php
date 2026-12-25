<?php

declare(strict_types=1);

namespace Inferno\Settings;

use Inferno\Cache\Cache;
use Inferno\Cache\GuestPageVersion;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Support\Value;
use Time\Duration;

/**
 * Board settings with typed accessors. All options are loaded in one query
 * and cached (OPcache-backed file cache) until changed.
 */
final class Settings
{
    private const string CACHE_KEY = 'settings';

    /** @var array<string, string|int|bool>|null */
    private ?array $values = null;

    public function __construct(
        private readonly Connection $db,
        private readonly Cache $cache,
        private readonly Clock $clock,
        private readonly GuestPageVersion $guestPages,
    ) {
    }

    public function get(Setting $setting): string|int|bool
    {
        $this->values ??= $this->load();
        return $this->values[$setting->value] ?? $setting->default();
    }

    public function string(Setting $setting): string
    {
        return (string) $this->get($setting);
    }

    public function int(Setting $setting): int
    {
        $value = (int) $this->get($setting);
        $range = $setting->range();
        return $range === null ? $value : clamp($value, $range[0], $range[1]);
    }

    public function bool(Setting $setting): bool
    {
        return (bool) $this->get($setting);
    }

    /**
     * @return list<string>
     */
    public function lines(Setting $setting): array
    {
        return self::splitLines($this->string($setting));
    }

    /**
     * @param array<string, string|int|bool> $values setting value => new value
     */
    public function save(array $values): void
    {
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($values, $now): void {
            foreach ($values as $name => $value) {
                $setting = Setting::from($name);
                $db->upsert('options', [
                    'name' => $setting->value,
                    'value' => json_encode(self::coerce($setting, $value), JSON_THROW_ON_ERROR),
                    'updated_at' => $now,
                ], ['name']);
            }
        });
        $this->cache->delete(self::CACHE_KEY);
        $this->values = null;
        $this->guestPages->invalidate();
    }

    public static function coerce(Setting $setting, mixed $value): string|int|bool
    {
        return match ($setting->type()) {
            SettingType::Boolean => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            SettingType::Integer => ($range = $setting->range()) !== null ? clamp(Value::int($value), $range[0], $range[1]) : Value::int($value),
            SettingType::String => mb_trim(Value::string($value)),
            SettingType::Choices => implode("\n", array_intersect($setting->choices() ?? [], self::splitLines(Value::string($value)))),
            // Line breaks as "\n", whatever the browser sent, so saving the
            // same text again is not a change.
            SettingType::Text => $setting->isList()
                ? implode("\n", self::splitLines(Value::string($value)))
                : mb_trim(str_replace(["\r\n", "\r"], "\n", Value::string($value))),
        };
    }

    /**
     * @return list<string>
     */
    private static function splitLines(string $text): array
    {
        $lines = preg_split('/[\r\n]+/', $text) ?: [];
        return array_values(array_filter(array_map(trim(...), $lines), static fn (string $l): bool => $l !== ''));
    }

    /**
     * @return array<string, string|int|bool>
     */
    private function load(): array
    {
        // Bounded lifetime: with one cache per web server, a change made on one server
        // reaches the others within a minute (it is cleared at once where it was made).
        return $this->cache->remember(self::CACHE_KEY, Duration::fromSeconds(60), function (): array {
            $values = [];
            foreach ($this->db->select('SELECT name, value FROM options') as $row) {
                $setting = Setting::tryFrom((string) $row['name']);
                if ($setting !== null) {
                    // As saved; coerced again in case the setting's type or range changed since.
                    $values[$setting->value] = self::coerce($setting, json_decode((string) $row['value'], true));
                }
            }
            return $values;
        });
    }
}
