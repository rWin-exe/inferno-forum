<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\User\User;
use Inferno\Warning\Warning;

/**
 * One line of a member's case file. What it is about depends on its kind:
 * the member (joined), a MemberNote (note), a Warning (warning), or the row
 * of a moderation log entry (action), an entry of the administration log
 * (admin), a report about the member (reported), a report the member filed
 * (reporter) or a name change (rename).
 */
final readonly class CaseFileEntry
{
    /**
     * @param User|MemberNote|Warning|array<string, mixed> $subject
     */
    public function __construct(
        public string $kind,
        public int $id,
        public int $at,
        public User|MemberNote|Warning|array $subject,
    ) {
    }
}
