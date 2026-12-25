<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Kernel\Config;
use Inferno\Security\Keyring;
use Inferno\Support\Value;

/**
 * What the environment settles before the installation (INFERNO_*, see
 * docs/CONTAINER.md). It wins over config/local.php for as long as it is set,
 * so neither installer asks for it or writes it there.
 */
final readonly class EnvironmentSettings
{
    public function __construct(private Config $config)
    {
    }

    /**
     * The INFERNO_* variables that are set and begin with this.
     *
     * @return list<string>
     */
    public function names(string $prefix): array
    {
        return array_values(array_filter(Config::environmentNames(getenv()), static fn (string $name): bool => str_starts_with($name, $prefix)));
    }

    /**
     * The database the environment names (INFERNO_DB_*), or null when the
     * installer has to ask for it.
     *
     * @return array<string, mixed>|null
     */
    public function database(): ?array
    {
        return $this->names('INFERNO_DB_') === [] ? null : Value::map($this->config->get('database'));
    }

    /** The board's address (INFERNO_URL), or null when the installer has to ask for it. */
    public function url(): ?string
    {
        return $this->names('INFERNO_URL') === [] ? null : Value::string($this->config->get('app.url'));
    }

    /** Whether the environment gives the board's key (INFERNO_KEY). */
    public function givesKey(): bool
    {
        return $this->names('INFERNO_KEY') !== [];
    }

    /**
     * The settings for config/local.php, with a new key: only what the
     * environment does not give.
     *
     * @param array<string, mixed> $database
     * @param array<string, mixed> $mail
     * @return array{app: array<string, string>, database?: array<string, mixed>, mail?: array<string, mixed>}
     */
    public function remaining(string $env, string $url, array $database, array $mail = []): array
    {
        $settings = ['app' => ['env' => $env]];
        if ($this->url() === null) {
            $settings['app']['url'] = $url;
        }
        if (!$this->givesKey()) {
            $settings['app']['key'] = Keyring::generate();
        }
        if ($this->database() === null) {
            $settings['database'] = $database;
        }
        return $mail === [] ? $settings : [...$settings, 'mail' => $mail];
    }
}
