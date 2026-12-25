<?php

declare(strict_types=1);

namespace Inferno\View;

use DateTimeZone;
use Inferno\I18n\Translator;
use Inferno\Kernel\BoardAddress;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Container;
use Inferno\Routing\Router;

/**
 * Service locator backing the template helper functions. Templates call
 * short helpers (route(), t(), ago()) instead of threading services through
 * every partial; the runtime is (re)bound once per application boot.
 */
final class Runtime
{
    private static ?Container $container = null;
    private static ?Router $router = null;
    private static ?Translator $translator = null;
    private static ?Assets $assets = null;
    private static ?Clock $clock = null;
    private static DateTimeZone $timezone;
    private static ?BoardAddress $address = null;
    /** @var array<string, mixed> */
    private static array $oldInput = [];

    public static function boot(Container $container): void
    {
        self::$container = $container;
        self::$router = null;
        self::$translator = null;
        self::$assets = null;
        self::$clock = null;
        self::$timezone = new DateTimeZone('UTC');
        self::$oldInput = [];
        self::$address = null;
    }

    public static function container(): Container
    {
        return self::$container ?? throw new \LogicException('View runtime has not been booted.');
    }

    public static function router(): Router
    {
        return self::$router ??= self::container()->get(Router::class);
    }

    public static function translator(): Translator
    {
        return self::$translator ??= self::container()->get(Translator::class);
    }

    public static function assets(): Assets
    {
        return self::$assets ??= self::container()->get(Assets::class);
    }

    public static function clock(): Clock
    {
        return self::$clock ??= self::container()->get(Clock::class);
    }

    public static function timezone(): DateTimeZone
    {
        return self::$timezone ??= new DateTimeZone('UTC');
    }

    public static function setTimezone(string $timezone): void
    {
        try {
            self::$timezone = new DateTimeZone($timezone);
        } catch (\Exception) {
            self::$timezone = new DateTimeZone('UTC');
        }
    }

    /** Where the board is: what comes before the paths of routes and assets in full addresses, and its directory. */
    public static function address(): BoardAddress
    {
        return self::$address ??= self::container()->get(BoardAddress::class);
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function setOldInput(array $input): void
    {
        self::$oldInput = $input;
    }

    public static function oldInput(string $field): mixed
    {
        return self::$oldInput[$field] ?? null;
    }
}
