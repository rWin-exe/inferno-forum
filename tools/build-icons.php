<?php

declare(strict_types=1);

/**
 * Builds public/assets/img/icons.svg from the Lucide icon set (ISC).
 *
 *   npm pack lucide-static && tar -xzf lucide-static-*.tgz
 *   php tools/build-icons.php package/icons
 *
 * Icons are referenced as <svg class="icon"><use href="icons.svg#name"/></svg>;
 * stroke styling comes from CSS (.icon), so symbols carry geometry only.
 */

$source = $argv[1] ?? exit("Usage: php tools/build-icons.php <lucide-static/icons directory>\n");

// sprite id => lucide icon name
$icons = [
    'home' => 'house', 'messages' => 'messages-square', 'message' => 'message-square', 'message-plus' => 'message-square-plus',
    'folder' => 'folder', 'folder-open' => 'folder-open', 'megaphone' => 'megaphone', 'hand' => 'hand', 'sparkles' => 'sparkles',
    'coffee' => 'coffee', 'life-buoy' => 'life-buoy', 'lightbulb' => 'lightbulb', 'search' => 'search', 'bell' => 'bell',
    'mail' => 'mail', 'user' => 'user', 'users' => 'users', 'settings' => 'settings', 'log-out' => 'log-out', 'log-in' => 'log-in',
    'shield' => 'shield', 'shield-check' => 'shield-check', 'sun' => 'sun', 'moon' => 'moon', 'monitor' => 'monitor',
    'menu' => 'menu', 'x' => 'x', 'chevron-down' => 'chevron-down', 'chevron-right' => 'chevron-right', 'chevron-left' => 'chevron-left',
    'chevron-up' => 'chevron-up', 'chevrons-right' => 'chevrons-right', 'arrow-right' => 'arrow-right', 'arrow-left' => 'arrow-left',
    'arrow-up' => 'arrow-up', 'arrow-down' => 'arrow-down', 'pin' => 'pin', 'lock' => 'lock', 'unlock' => 'lock-open', 'eye' => 'eye',
    'eye-off' => 'eye-off', 'reply' => 'reply', 'quote' => 'quote', 'edit' => 'pencil', 'trash' => 'trash-2', 'flag' => 'flag',
    'link' => 'link', 'share' => 'share-2', 'heart' => 'heart', 'smile-plus' => 'smile-plus', 'clock' => 'clock', 'calendar' => 'calendar',
    'check' => 'check', 'check-circle' => 'circle-check', 'alert-circle' => 'circle-alert', 'info' => 'info', 'bold' => 'bold',
    'italic' => 'italic', 'strike' => 'strikethrough', 'code' => 'code', 'code-block' => 'square-code', 'list' => 'list',
    'list-ordered' => 'list-ordered', 'image' => 'image', 'paperclip' => 'paperclip', 'heading' => 'heading', 'at-sign' => 'at-sign',
    'move' => 'folder-input', 'star' => 'star', 'flame' => 'flame', 'external-link' => 'external-link', 'more' => 'ellipsis',
    'more-vertical' => 'ellipsis-vertical', 'filter' => 'sliders-horizontal', 'sort' => 'arrow-down-up', 'trending-up' => 'trending-up',
    'activity' => 'activity', 'dashboard' => 'layout-dashboard', 'file' => 'file', 'download' => 'download', 'upload' => 'upload',
    'key' => 'key-round', 'smartphone' => 'smartphone', 'history' => 'history', 'globe' => 'globe', 'languages' => 'languages', 'map-pin' => 'map-pin',
    'award' => 'award', 'book' => 'book-open', 'plus' => 'plus', 'minus' => 'minus', 'refresh' => 'refresh-cw', 'send' => 'send',
    'inbox' => 'inbox', 'ban' => 'ban', 'archive' => 'archive', 'gavel' => 'gavel', 'list-checks' => 'list-checks',
    'database' => 'database', 'wrench' => 'wrench', 'palette' => 'palette', 'zap' => 'zap', 'copy' => 'copy',
    'check-check' => 'check-check', 'hash' => 'hash', 'layers' => 'layers', 'git-merge' => 'git-merge', 'thumbs-up' => 'thumbs-up',
    'shield-alert' => 'shield-alert', 'user-plus' => 'user-plus', 'user-x' => 'user-x', 'corner-down-right' => 'corner-down-right',
    'mail-check' => 'mail-check', 'trophy' => 'trophy', 'rss' => 'rss', 'badge-check' => 'badge-check', 'scroll' => 'scroll-text',
    'poll' => 'chart-bar', 'bookmark' => 'bookmark', 'bookmark-check' => 'bookmark-check', 'tag' => 'tag', 'question' => 'circle-help',
    'bell-plus' => 'bell-plus', 'bell-off' => 'bell-off', 'split' => 'split', 'square-check' => 'square-check',
    'puzzle' => 'puzzle',
];

$symbols = [];
foreach ($icons as $id => $name) {
    $file = rtrim($source, '/') . "/{$name}.svg";
    if (!is_file($file)) {
        fwrite(STDERR, "Missing icon {$name}\n");
        exit(1);
    }
    $document = Dom\XMLDocument::createFromFile($file);
    $root = $document->documentElement;
    $inner = '';
    foreach ($root->childNodes as $child) {
        if ($child instanceof Dom\Element) {
            $inner .= $document->saveXml($child);
        }
    }
    $inner = str_replace(' xmlns="http://www.w3.org/2000/svg"', '', preg_replace('/\s+/', ' ', $inner));
    $symbols[] = sprintf('<symbol id="%s" viewBox="%s">%s</symbol>', $id, $root->getAttribute('viewBox') ?: '0 0 24 24', $inner);
}

$target = dirname(__DIR__) . '/public/assets/img/icons.svg';
// Symbols that did not come from this list (some are drawn for the board) stay in the sprite.
preg_match_all('~<symbol id="([^"]+)".*?</symbol>~s', (string) file_get_contents($target), $existing, PREG_SET_ORDER);
foreach ($existing as [$symbol, $id]) {
    if (!isset($icons[$id])) {
        $symbols[] = $symbol;
    }
}

$sprite = "<svg xmlns=\"http://www.w3.org/2000/svg\">\n<!-- Icons: Lucide (https://lucide.dev), ISC License. -->\n"
    . implode("\n", $symbols) . "\n</svg>\n";
file_put_contents($target, $sprite);
printf("Wrote %d icons (%s bytes) to %s\n", count($symbols), number_format(strlen($sprite)), $target);
