<?php

declare(strict_types=1);

namespace Inferno\System;

enum CheckState: string
{
    case Ok = 'ok';
    case Info = 'info';
    case Warning = 'warning';
    case Problem = 'problem';
}
