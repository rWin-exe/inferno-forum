<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use Inferno\Support\Value;
use InvalidArgumentException;

/**
 * Read-only, dot-notation access to the merged configuration tree.
 */
final class Config
{
    /**
     * Settings a container can be given instead of config/local.php, and
     * which then win over it. Each name also works with "_FILE" appended,
     * naming a file that holds the value (a Docker or Kubernetes secret).
     * See docs/CONTAINER.md for the whole list.
     *
     * [config key, type]: string, int, bool or secret (a string kept out of
     * error messages).
     */
    public const array ENVIRONMENT = [
        'INFERNO_URL' => ['app.url', 'string'],
        'INFERNO_KEY' => ['app.key', 'secret'],
        'INFERNO_DB_DRIVER' => ['database.driver', 'string'],
        'INFERNO_DB_HOST' => ['database.host', 'string'],
        'INFERNO_DB_PORT' => ['database.port', 'int'],
        'INFERNO_DB_NAME' => ['database.database', 'string'],
        'INFERNO_DB_USER' => ['database.username', 'string'],
        'INFERNO_DB_PASSWORD' => ['database.password', 'secret'],
        'INFERNO_DB_PERSISTENT' => ['database.persistent', 'bool'],
        'INFERNO_MAIL_TRANSPORT' => ['mail.transport', 'string'],
        'INFERNO_MAIL_FROM' => ['mail.from_address', 'string'],
        'INFERNO_MAIL_FROM_NAME' => ['mail.from_name', 'string'],
        'INFERNO_SMTP_HOST' => ['mail.smtp.host', 'string'],
        'INFERNO_SMTP_PORT' => ['mail.smtp.port', 'int'],
        'INFERNO_SMTP_ENCRYPTION' => ['mail.smtp.encryption', 'string'],
        'INFERNO_SMTP_USER' => ['mail.smtp.username', 'string'],
        'INFERNO_SMTP_PASSWORD' => ['mail.smtp.password', 'secret'],
        'INFERNO_MAIL_RETURN_ADDRESS' => ['mail.returned.address', 'string'],
        'INFERNO_MAIL_RETURN_PLUS_TAGS' => ['mail.returned.plus_tags', 'bool'],
        'INFERNO_POP3_HOST' => ['mail.returned.pop3.host', 'string'],
        'INFERNO_POP3_PORT' => ['mail.returned.pop3.port', 'int'],
        'INFERNO_POP3_ENCRYPTION' => ['mail.returned.pop3.encryption', 'string'],
        'INFERNO_POP3_USER' => ['mail.returned.pop3.username', 'string'],
        'INFERNO_POP3_PASSWORD' => ['mail.returned.pop3.password', 'secret'],
        'INFERNO_CACHE_DRIVER' => ['cache.driver', 'string'],
        'INFERNO_REDIS_HOST' => ['cache.redis.host', 'string'],
        'INFERNO_REDIS_PORT' => ['cache.redis.port', 'int'],
        'INFERNO_REDIS_DATABASE' => ['cache.redis.database', 'int'],
        'INFERNO_REDIS_USER' => ['cache.redis.username', 'string'],
        'INFERNO_REDIS_PASSWORD' => ['cache.redis.password', 'secret'],
        'INFERNO_REDIS_TLS' => ['cache.redis.tls', 'bool'],
        'INFERNO_STORAGE_DRIVER' => ['storage.driver', 'string'],
        'INFERNO_S3_ENDPOINT' => ['storage.s3.endpoint', 'string'],
        'INFERNO_S3_REGION' => ['storage.s3.region', 'string'],
        'INFERNO_S3_BUCKET' => ['storage.s3.bucket', 'string'],
        'INFERNO_S3_PREFIX' => ['storage.s3.prefix', 'string'],
        'INFERNO_S3_PATH_STYLE' => ['storage.s3.path_style', 'bool'],
        'INFERNO_S3_KEY' => ['storage.s3.key', 'string'],
        'INFERNO_S3_SECRET' => ['storage.s3.secret', 'secret'],
    ];

    /** @var array<string, mixed> */
    private array $flat = [];

    /**
     * @param array<string, mixed> $items
     */
    public function __construct(private readonly array $items)
    {
    }

    /**
     * Loads every config/*.php file (each returning an array keyed by its file
     * name) and deep-merges config/local.php on top for installation specifics.
     *
     * @param array<string, mixed> $overrides
     * @param ?string $local the installation's settings when they are kept somewhere
     *        else than config/local.php (which is then not read)
     * @param array<string, string> $environment the process environment, for the few
     *        settings that belong to where the board runs (see fromEnvironment())
     */
    public static function load(string $directory, array $overrides = [], ?string $local = null, array $environment = []): self
    {
        $items = [];
        foreach (glob($directory . '/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            if ($name === 'local') {
                continue;
            }
            $items[$name] = require $file;
        }

        $local ??= $directory . '/local.php';
        if (is_file($local)) {
            $settings = require $local;
            if (!is_array($settings)) {
                throw new ConfigurationException("{$local} must return an array.");
            }
            $items = self::merge($items, $settings);
        }

        return new self(Value::map(self::merge(self::merge($items, self::fromEnvironment($environment)), $overrides)));
    }

    /**
     * Settings that depend on where the board runs rather than on the
     * installation, so that a container can be given them: INFERNO_TRUSTED_PROXIES
     * lists the reverse proxies (addresses or ranges, separated by commas or spaces)
     * whose forwarded client address and scheme are believed. INFERNO_CRON says
     * that the container image runs bin/inferno cron itself, every
     * INFERNO_CRON_INTERVAL seconds (see deploy/docker/entrypoint.sh), so the
     * board tells its administrators that instead of asking for a cron job.
     * And everything in ENVIRONMENT.
     *
     * @param array<string, string> $environment
     * @return array<string, mixed>
     * @throws ConfigurationException for a value that is not what its setting takes, naming the variable
     */
    public static function fromEnvironment(array $environment): array
    {
        $items = [];
        $proxies = preg_split('/[\s,]+/', trim($environment['INFERNO_TRUSTED_PROXIES'] ?? ''), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        if ($proxies !== []) {
            $items['app'] = ['trusted_proxies' => $proxies];
        }
        if (in_array(strtolower(trim($environment['INFERNO_CRON'] ?? '')), ['on', '1', 'true', 'yes'], true)) {
            $interval = trim($environment['INFERNO_CRON_INTERVAL'] ?? '');
            $items['cron'] = ['container_interval' => ctype_digit($interval) && (int) $interval >= 60 && strlen($interval) <= 6 ? (int) $interval : 300];
        }
        foreach (self::ENVIRONMENT as $name => [$key, $type]) {
            $raw = self::environmentValue($environment, $name);
            if ($raw === null) {
                continue;
            }
            $value = match ($type) {
                'int' => ctype_digit(trim($raw)) && strlen(trim($raw)) <= 9 ? (int) trim($raw) : throw new ConfigurationException("{$name} must be a whole number."),
                'bool' => match (strtolower(trim($raw))) {
                    'on', '1', 'true', 'yes' => true,
                    'off', '0', 'false', 'no' => false,
                    default => throw new ConfigurationException("{$name} must be on or off."),
                },
                // Secrets are taken as given: a password may begin or end with a space.
                'secret' => $raw,
                default => trim($raw),
            };
            $items = self::merge($items, self::nest(explode('.', $key), $value));
        }
        return Value::map($items);
    }

    /**
     * Which of the variables in ENVIRONMENT are set, by name (with "_FILE"
     * where the value came from a file), for the installer and the status page.
     *
     * @param array<string, string> $environment
     * @return list<string>
     */
    public static function environmentNames(array $environment): array
    {
        $names = [];
        foreach (array_keys(self::ENVIRONMENT) as $name) {
            if (($environment[$name] ?? '') !== '') {
                $names[] = $name;
            } elseif (($environment[$name . '_FILE'] ?? '') !== '') {
                $names[] = $name . '_FILE';
            }
        }
        return $names;
    }

    /**
     * A variable's value, from NAME or from the file NAME_FILE names; null
     * when neither is set (an empty variable counts as not set).
     *
     * @param array<string, string> $environment
     */
    private static function environmentValue(array $environment, string $name): ?string
    {
        $direct = $environment[$name] ?? '';
        $file = trim($environment[$name . '_FILE'] ?? '');
        if ($direct !== '' && $file !== '') {
            throw new ConfigurationException("Set {$name} or {$name}_FILE, not both.");
        }
        if ($file === '') {
            return $direct !== '' ? $direct : null;
        }
        $contents = is_file($file) && is_readable($file) ? file_get_contents($file, length: 65_536) : false;
        if ($contents === false) {
            throw new ConfigurationException("{$name}_FILE names {$file}, which cannot be read.");
        }
        // Secret files usually end with a line break that is not part of the value.
        return rtrim($contents, "\r\n");
    }

    /**
     * @param list<string> $path
     * @return array<string, mixed>
     */
    private static function nest(array $path, mixed $value): array
    {
        foreach (array_reverse($path) as $segment) {
            $value = [$segment => $value];
        }
        return Value::map($value);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->flat)) {
            return $this->flat[$key];
        }

        $value = $this->items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $this->flat[$key] = $value;
    }

    public function string(string $key, ?string $default = null): string
    {
        $value = $this->get($key, $default);
        if (!is_string($value)) {
            throw new InvalidArgumentException("Config '{$key}' must be a string.");
        }
        return $value;
    }

    public function int(string $key, ?int $default = null): int
    {
        $value = $this->get($key, $default);
        if (!is_int($value)) {
            throw new InvalidArgumentException("Config '{$key}' must be an integer.");
        }
        return $value;
    }

    public function bool(string $key, ?bool $default = null): bool
    {
        $value = $this->get($key, $default);
        if (!is_bool($value)) {
            throw new InvalidArgumentException("Config '{$key}' must be a boolean.");
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $default
     * @return array<array-key, mixed>
     */
    public function array(string $key, array $default = []): array
    {
        $value = $this->get($key, $default);
        if (!is_array($value)) {
            throw new InvalidArgumentException("Config '{$key}' must be an array.");
        }
        return $value;
    }

    /**
     * A section of settings, such as "database", with its named entries.
     *
     * @return array<string, mixed>
     */
    public function map(string $key): array
    {
        return Value::map($this->array($key));
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * Recursive merge where associative arrays merge and lists are replaced.
     *
     * @param array<array-key, mixed> $base
     * @param array<array-key, mixed> $override
     * @return array<array-key, mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value)) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }
}
