<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\I18n\Translator;

/**
 * Why a new thread or reply waits for approval, for the moderators who
 * decide on it. Stored with the post, for a thread with its first post, as
 * the reason and what goes with it ("filter:casino"). What the board held
 * because members reported it is told by the report instead.
 */
enum HoldReason: string
{
    /** Every new thread, or every new reply, waits in this forum. */
    case Forum = 'forum';
    /** One of the first posts of a new member. */
    case NewMember = 'new_member';
    /** A new member's post with many links to other sites; with how many. */
    case Links = 'links';
    /** A filtered word; with the word. */
    case Filter = 'filter';
    /** The member's posts wait because of their warnings. */
    case Warning = 'warning';
    /** An extension holds it; with what it says, if anything. */
    case Extension = 'extension';

    /** How it is stored, with what goes with it. */
    public function with(string|int $detail = ''): string
    {
        return $detail === '' ? $this->value : $this->value . ':' . mb_substr((string) $detail, 0, 100);
    }

    /** What a stored reason tells a moderator; null when none was kept. */
    public static function explain(string $stored, Translator $translator): ?string
    {
        [$code, $detail] = explode(':', $stored, 2) + [1 => ''];
        $reason = self::tryFrom($code);
        return match ($reason) {
            null => null,
            // What an extension says is for people already.
            self::Extension => $detail !== '' ? $detail : $translator->get('approvals.reason_extension'),
            default => $translator->get('approvals.reason_' . $reason->value, ['detail' => $detail]),
        };
    }
}
