<?php

/*
 * What the board cannot even say "something is missing" without: PHP 8.6, and
 * the extensions its pages are written with. Whatever else it needs is checked
 * by the installer (Inferno\Install\Requirements).
 *
 * Many hosting packages start with an older PHP and leave the choice to a menu.
 * So this file keeps to the syntax of PHP 7: there it explains itself, while any
 * other file of the board would end in a parse error and an empty page.
 */

$missing = [];
foreach (['intl', 'mbstring'] as $extension) {
    if (!extension_loaded($extension)) {
        $missing[] = $extension;
    }
}
if (PHP_VERSION_ID >= 80600 && $missing === []) {
    return;
}
$english = PHP_VERSION_ID >= 80600
    ? 'Inferno Forum needs the PHP ' . (count($missing) === 1 ? "extension {$missing[0]}, which is" : 'extensions intl and mbstring, which are') . ' not loaded here.'
    : 'Inferno Forum needs PHP 8.6 or newer. This is PHP ' . PHP_VERSION . '.';
if (PHP_SAPI === 'cli') {
    fwrite(STDERR, $english . PHP_EOL);
    exit(1);
}
$german = PHP_VERSION_ID >= 80600
    ? 'Inferno Forum braucht die PHP-' . (count($missing) === 1 ? "Erweiterung {$missing[0]}, die hier nicht geladen ist." : 'Erweiterungen intl und mbstring, die hier nicht geladen sind.')
    : 'Inferno Forum braucht PHP 8.6 oder neuer. Hier läuft PHP ' . PHP_VERSION . '.';
http_response_code(503);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Retry-After: 60');
echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
    '<meta name="robots" content="noindex"><title>Inferno Forum</title></head><body><main>',
    '<h1>', htmlspecialchars($english), '</h1>',
    '<p>Choose the PHP version and its extensions in your hosting provider’s control panel, then load this page again.</p>',
    '<div lang="de"><h2>', htmlspecialchars($german), '</h2>',
    '<p>Wähle die PHP-Version und ihre Erweiterungen im Kundenmenü deines Hosting-Anbieters und lade diese Seite dann neu.</p></div>',
    '</main></body></html>';
exit;
