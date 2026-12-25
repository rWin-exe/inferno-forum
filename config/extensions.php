<?php

declare(strict_types=1);

/*
 * Extensions: see docs/EXTENSIONS.md. Override these in config/local.php.
 */
return [
    // Where extensions live, one directory each: <path>/<vendor>/<name>/. Relative to the installation directory.
    'path' => 'extensions',

    // Starts the board without any extension, to get back in after one broke it: set it to true,
    // turn the extension off or uninstall it in the Admin control panel, then set it back to false.
    'safe_mode' => false,
];
