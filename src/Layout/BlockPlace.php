<?php

declare(strict_types=1);

namespace Inferno\Layout;

/** Where blocks stand on the page with the forum list. */
enum BlockPlace: string
{
    case Top = 'index_top';
    case Bottom = 'index_bottom';
    case Sidebar = 'index_sidebar';
}
