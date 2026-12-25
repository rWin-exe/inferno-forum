<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\I18n\Translator;
use Inferno\Kernel\Application;

/**
 * What template helpers and error messages ask for (translator, clock,
 * routes), for unit tests that need no board. The texts come from
 * resources/lang alone: no database is opened, not even one a developer
 * installed here, to look for texts administrators changed.
 */
final class UnitRuntime
{
    public static function boot(): void
    {
        $app = new Application(dirname(__DIR__, 2), ['app' => ['env' => 'testing', 'key' => base64_encode(str_repeat('k', 32))]]);
        $app->container->instance(Translator::class, new Translator($app->paths->resources('lang'), $app->paths->cache()));
    }
}
