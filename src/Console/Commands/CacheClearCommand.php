<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Cache\Cache;
use Inferno\Cache\CacheDirectory;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Override;

#[AsCommand(name: 'cache:clear', description: 'Delete compiled templates, routes, phrases and cached data')]
final class CacheClearCommand extends Command
{
    public function __construct(private readonly CacheDirectory $directory, private readonly Cache $cache)
    {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        // The data cache, wherever it is (Redis), then everything in storage/cache.
        $this->cache->clear();
        $count = $this->directory->clear();
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }
        $output->success("Cache cleared ({$count} entries).");
        return self::SUCCESS;
    }
}
