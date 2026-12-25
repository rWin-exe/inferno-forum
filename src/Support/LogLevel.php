<?php

declare(strict_types=1);

namespace Inferno\Support;

enum LogLevel: int
{
    case Debug = 100;
    case Info = 200;
    case Notice = 250;
    case Warning = 300;
    case Error = 400;
    case Critical = 500;

    public static function fromName(string $name): self
    {
        return array_find(self::cases(), static fn (self $l): bool => strcasecmp($l->name, $name) === 0) ?? self::Debug;
    }
}
