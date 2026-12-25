<?php

declare(strict_types=1);

namespace Inferno\Layout;

use Inferno\Page\PagePlacement;

/** The menus whose links administrators choose. */
enum MenuPlace: string
{
    case Main = 'main';
    case Footer = 'footer';

    /** Where a page of the board's own has to be to stand in this menu. */
    public function pages(): PagePlacement
    {
        return match ($this) {
            self::Main => PagePlacement::Navigation,
            self::Footer => PagePlacement::Footer,
        };
    }
}
