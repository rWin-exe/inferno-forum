<?php

declare(strict_types=1);

namespace Inferno\Import;

/** The subjects of private messages, by which forums that keep no conversations tell which messages belong together. */
final class MessageSubject
{
    /** A subject in small letters, without the "RE:" and "Fw:" of replies and forwards. */
    public static function bare(string $subject): string
    {
        $subject = trim(html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        while (preg_match('/^(?:re|aw|fw|fwd|wg|sv|vs|antw)\s*(?:\[\d+\])?\s*:\s*/iu', $subject, $m) === 1) {
            $subject = substr($subject, strlen($m[0]));
        }
        return mb_strtolower(trim($subject));
    }
}
