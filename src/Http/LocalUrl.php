<?php

declare(strict_types=1);

namespace Inferno\Http;

/**
 * Addresses to go back to that a client supplied (a form field, a query
 * parameter, a referrer): only paths on this board are followed, so that no
 * link to the board can send someone elsewhere.
 */
final class LocalUrl
{
    /** Longer addresses are not carried along in a session or a link. */
    public const int MAX_LENGTH = 500;

    /**
     * The address when it is a path on this board, otherwise ''.
     *
     * @param string $directory the directory of the website the board is in
     *        ('' at its top); what lies outside of it is not the board's
     */
    public static function from(string $target, string $directory): string
    {
        if ($directory !== '' && !str_starts_with($target, $directory)) {
            return '';
        }
        $below = substr($target, strlen($directory));
        // The board itself, without a slash at its end.
        if ($directory !== '' && preg_match('~^(?:[?#]|$)~', $below) === 1) {
            $below = '/' . $below;
        }
        // Browsers strip tabs and newlines from URLs, so "/\t/evil" would become "//evil".
        if (preg_match('~^/(?![/\\\\])~', $below) !== 1 || strpbrk($target, "\r\n\t\0") !== false) {
            return '';
        }
        // They also resolve "/forum/../shop" before they ask for it.
        $leaves = $directory !== '' && preg_match('~/(?:\.|%2e){2}(?:/|$)~i', substr($below, 0, strcspn($below, '?#'))) === 1;
        return $leaves ? '' : $target;
    }
}
