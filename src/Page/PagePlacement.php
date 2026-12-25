<?php

declare(strict_types=1);

namespace Inferno\Page;

/** Where a page is linked from: the footer, the main menu, or nowhere (only by its address). */
enum PagePlacement: string
{
    case Footer = 'footer';
    case Navigation = 'navigation';
    case None = 'none';
}
