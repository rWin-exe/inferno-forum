<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Kernel\BoardAddress;
use Inferno\Routing\Router;
use Inferno\Security\Keyring;

/**
 * The address that runs the background tasks, for hosting packages whose
 * scheduler opens addresses instead of running commands. It ends in a key
 * derived from the board's own, so that only who knows it can make the board
 * work; without the key there is nothing there.
 */
final readonly class CronAddress
{
    public function __construct(
        private Keyring $keyring,
        private Router $router,
        private BoardAddress $address,
    ) {
    }

    public function url(): string
    {
        return $this->address->origin . $this->router->url('cron', ['key' => $this->key()]);
    }

    public function matches(string $key): bool
    {
        return hash_equals($this->key(), $key);
    }

    private function key(): string
    {
        return bin2hex(substr($this->keyring->mac('cron', 'address'), 0, 16));
    }
}
