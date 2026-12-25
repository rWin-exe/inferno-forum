<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** A member of a forum of WoltLab's, by its own numbers. */
final readonly class WoltlabMember
{
    /** Whom they let see their profile, or write on it, as WoltLab numbers it; 3 is nobody. */
    public const int EVERYONE = 0;
    public const int MEMBERS = 1;
    public const int FOLLOWED = 2;

    /**
     * @param string $password as LegacyPasswords::woltlab() takes it
     * @param list<int> $groups
     * @param 'valid'|'email_pending'|'moderated' $state
     * @param list<string> $pictures where their avatar may lie, below the forum's directory
     * @param array{int, int, int}|null $birthday day, month, and year (0 for one they did not show)
     * @param array{string, int}|null $formerName the last one, and when they gave it up, as long as others saw it
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public string $password,
        public array $groups,
        public int $registeredAt,
        public int $lastSeenAt,
        public string $state,
        public string $language = '',
        public string $title = '',
        public array $pictures = [],
        public ?WoltlabText $signature = null,
        public ?WoltlabText $about = null,
        public string $location = '',
        public string $website = '',
        public string $timezone = '',
        public ?array $birthday = null,
        public ?array $formerName = null,
        /** Who sees their profile, and may write on it; see above. */
        public int $showsProfile = self::EVERYONE,
        public int $takesComments = self::MEMBERS,
        public bool $showsOnline = true,
        public bool $takesMessages = true,
    ) {
    }
}
