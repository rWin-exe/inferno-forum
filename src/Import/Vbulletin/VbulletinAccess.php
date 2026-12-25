<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

use Inferno\Import\ForumAccess;

/**
 * Who may do what in vBulletin's forums. A group has its permissions for all
 * of them; a forum may give it others, which hold in the forums below, too,
 * until one of those does the same. A member may what one of their groups may.
 */
final readonly class VbulletinAccess
{
    /** Whether the forum's version tells reading a forum's threads apart from seeing it, and says whose posts wait. */
    private bool $tellsReading;
    private bool $tellsWaiting;

    /**
     * @param array<int, int> $groups group => its permissions in all forums
     * @param array<int, array<int, array{int, bool}>> $own forum => group => its permissions there, and whether what it writes there waits
     * @param array<int, VbulletinForum> $forums
     */
    public function __construct(private array $groups, private array $own, private array $forums)
    {
        $all = array_reduce(array_merge(...array_values($own)), static fn (int $bits, array $given): int => $bits | $given[0], array_reduce($groups, static fn (int $bits, int $given): int => $bits | $given, 0));
        $this->tellsReading = ($all & VbulletinBits::READ) !== 0;
        $this->tellsWaiting = ($all & VbulletinBits::FORUM_DECIDES) !== 0;
    }

    /**
     * @return array<int, ForumAccess> group => what it may
     */
    public function in(VbulletinForum $forum): array
    {
        $access = [];
        $hidden = $this->isHidden($forum);
        foreach ($this->groups as $group => $everywhere) {
            [$bits, $waits] = $this->given($forum, $group) ?? [$everywhere, false];
            $may = static fn (int $bit): bool => ($bits & $bit) !== 0;
            // Whom the board cannot ask for a password stays out.
            if ($hidden || $forum->hasPassword()) {
                $access[$group] = ForumAccess::none();
                continue;
            }
            $others = $may(VbulletinBits::OTHERS);
            $waits = $waits || ($this->tellsWaiting && !$may(VbulletinBits::FORUM_DECIDES));
            $access[$group] = new ForumAccess(
                view: $may(VbulletinBits::VIEW),
                read: $may(VbulletinBits::VIEW) && (!$this->tellsReading || $may(VbulletinBits::READ)),
                others: $others,
                start: $may(VbulletinBits::START),
                // Whoever sees only their own threads can only reply there, which is a permission of its own.
                reply: $may($others ? VbulletinBits::REPLY : VbulletinBits::REPLY_OWN),
                threadsHeld: $waits || $forum->is(VbulletinBits::HOLD_THREADS),
                repliesHeld: $waits || $forum->is(VbulletinBits::HOLD_REPLIES),
            );
        }
        return $access;
    }

    /** Whether a forum, or one it is in, was switched off or left out of the lists of forums. */
    public function isHidden(VbulletinForum $forum): bool
    {
        return array_any([$forum->id, ...$this->above($forum)], fn (int $at): bool => isset($this->forums[$at]) && (!$this->forums[$at]->is(VbulletinBits::ACTIVE) || !$this->forums[$at]->isListed));
    }

    /**
     * Groups that could reply in their own threads, but not in those of others they read.
     *
     * @return list<int>
     */
    public function onlyInTheirOwn(VbulletinForum $forum): array
    {
        return array_values(array_filter(array_keys($this->groups), function (int $group) use ($forum): bool {
            $bits = ($this->given($forum, $group) ?? [$this->groups[$group]])[0];
            return ($bits & VbulletinBits::VIEW) !== 0 && ($bits & VbulletinBits::OTHERS) !== 0 && ($bits & VbulletinBits::REPLY_OWN) !== 0 && ($bits & VbulletinBits::REPLY) === 0;
        }));
    }

    /**
     * What the forum itself, or the nearest one it is in, gives a group.
     *
     * @return array{int, bool}|null
     */
    private function given(VbulletinForum $forum, int $group): ?array
    {
        $nearest = array_find([$forum->id, ...$this->above($forum)], fn (int $at): bool => isset($this->own[$at][$group]));
        return $nearest === null ? null : $this->own[$nearest][$group];
    }

    /**
     * @return list<int> the forums it is in, from the nearest up
     */
    private function above(VbulletinForum $forum): array
    {
        $above = [];
        for ($at = $forum->parent; $at > 0 && !isset($above[$at]) && $at !== $forum->id; $at = $this->forums[$at]->parent ?? 0) {
            $above[$at] = $at;
        }
        return array_values($above);
    }
}
