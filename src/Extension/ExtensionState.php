<?php

declare(strict_types=1);

namespace Inferno\Extension;

/** Where an extension stands, as the Admin control panel and `bin/inferno extension list` show it. */
enum ExtensionState: string
{
    /** In the extensions directory, not installed, and can be. */
    case Available = 'available';
    /** Installed and turned on. */
    case Enabled = 'enabled';
    /** Installed and turned off. */
    case Disabled = 'disabled';
    /** Installed, but its files are another version: its update has to run. */
    case UpdatePending = 'update';
    /** Not installed, and cannot be: it needs another version of the board, PHP or another extension. */
    case Incompatible = 'incompatible';
    /** Its extension.json is broken. */
    case Invalid = 'invalid';
    /** Installed, but its files are gone. */
    case Missing = 'missing';
}
