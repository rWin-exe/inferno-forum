<?php

declare(strict_types=1);

namespace Inferno\Notice;

enum NoticeStyle: string
{
    case Info = 'info';
    case Success = 'success';
    case Warning = 'warning';
    case Danger = 'danger';

    public function icon(): string
    {
        return match ($this) {
            self::Info => 'info',
            self::Success => 'check-circle',
            self::Warning => 'alert-circle',
            self::Danger => 'shield-alert',
        };
    }
}
