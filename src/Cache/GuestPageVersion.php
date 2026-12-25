<?php

declare(strict_types=1);

namespace Inferno\Cache;

use Inferno\Kernel\Application;
use Inferno\Support\Value;

/**
 * The version of every page cached for guests (see GuestPageCache). Raising
 * it makes all of them stale at once: when settings change, and with every
 * action of administrators and moderators.
 */
final readonly class GuestPageVersion
{
    private const string KEY = 'guest_pages.version';

    public function __construct(private Cache $cache, private Application $app)
    {
    }

    public function current(): string
    {
        return Value::string($this->cache->get(self::KEY), '0');
    }

    /**
     * Raises the version now, and once more when the request is over: a guest
     * page rendered while the change was still being saved is not kept.
     */
    public function invalidate(): void
    {
        $this->bump();
        $this->app->defer($this->bump(...));
    }

    private function bump(): void
    {
        $this->cache->set(self::KEY, bin2hex(random_bytes(6)));
    }
}
