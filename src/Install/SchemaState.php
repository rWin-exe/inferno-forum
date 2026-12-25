<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Cache\Cache;
use Inferno\Database\Migrator;
use Inferno\Kernel\Application;
use Time\Duration;

/**
 * Whether the database has every change the code needs. After new files of
 * the board are deployed, the database lags behind until its migrations run;
 * until then the board stays closed (see WebUpgrader).
 */
final readonly class SchemaState
{
    public function __construct(private Migrator $migrator, private Cache $cache)
    {
    }

    /**
     * Asked on every request, so a "yes" is remembered for a few minutes;
     * a "no" is not, so the end of an update is noticed at once.
     */
    public function isCurrent(): bool
    {
        $key = 'schema.current.' . Application::SCHEMA;
        if ($this->cache->get($key) === true) {
            return true;
        }
        $status = $this->migrator->status();
        $current = ($status[Application::SCHEMA] ?? false) && !in_array(false, $status, true);
        if ($current) {
            $this->cache->set($key, true, Duration::fromMinutes(5));
        }
        return $current;
    }

    /** Whether none of the board's tables were made here by this version or one before it, so that there is nothing to update. */
    public function isEmpty(): bool
    {
        return !in_array(true, $this->migrator->status(), true);
    }

    /**
     * @return list<string> names of the migrations still to apply, in order
     */
    public function pending(): array
    {
        return array_keys(array_filter($this->migrator->status(), static fn (bool $applied): bool => !$applied));
    }
}
