<?php

declare(strict_types=1);

namespace Inferno\Group;

/**
 * Who sees a group and how members get into it. Administrators can always
 * put members in and take them out; leaders act only in groups that have a
 * page (all but internal ones).
 */
enum GroupAccess: string
{
    /** Only administrators see it and decide who is in it. */
    case Internal = 'internal';
    /** Its members see it and each other; its leaders invite. */
    case Private = 'private';
    /** Everyone sees it; its leaders invite. */
    case Invite = 'invite';
    /** Everyone sees it; its leaders decide about requests. */
    case Request = 'request';
    /** Everyone sees it, and every member may join at once. */
    case Open = 'open';

    /** On the groups page, on profiles and in the list of its members. */
    public function isPublic(): bool
    {
        return in_array($this, [self::Invite, self::Request, self::Open], true);
    }

    /**
     * @return list<string>
     */
    public static function publicValues(): array
    {
        return array_values(array_map(static fn (self $access): string => $access->value, array_filter(self::cases(), static fn (self $access): bool => $access->isPublic())));
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $access): string => $access->value, self::cases());
    }

    public function icon(): string
    {
        return match ($this) {
            self::Internal => 'shield',
            self::Private => 'eye-off',
            self::Invite => 'mail',
            self::Request => 'user-check',
            self::Open => 'users',
        };
    }
}
