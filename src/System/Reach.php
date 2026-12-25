<?php

declare(strict_types=1);

namespace Inferno\System;

/** Whether the board's private files can be fetched from the web (PrivateFiles). */
enum Reach
{
    case Hidden;
    case Exposed;
    /** The board could not ask its own web server. */
    case Unknown;
}
