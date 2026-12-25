<?php

declare(strict_types=1);

namespace Inferno\Kernel;

enum Environment: string
{
    case Production = 'production';
    case Development = 'development';
    case Testing = 'testing';

    public function isProduction(): bool
    {
        return $this === self::Production;
    }

    /** Whether detailed diagnostics may be shown to the client. */
    public function exposesErrors(): bool
    {
        return $this !== self::Production;
    }
}
