<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

use Inferno\Import\ForumAccess;

/**
 * Who could do what in WoltLab's forums.
 *
 * A forum gives rights to groups, or takes them, one by one; where it says
 * nothing of a group, the nearest forum it is in decides. As soon as one of
 * the groups somebody is in has a word there, only those words count, and a
 * yes among them is enough: "no" for everybody keeps out administrators,
 * too. What groups may everywhere is asked only if there is none; a yes is
 * enough there as well, unless one of them says never.
 */
final readonly class WoltlabAccess
{
    /** @var array<int, array<string, array<int, bool>>> forum => right => group => what is said there, or above it */
    private array $said;
    /** @var array<string, true> rights the forum's version has a word for */
    private array $known;

    /**
     * @param array<int, WoltlabGroup> $groups
     * @param array<int, array<int, array<string, bool>>> $entries forum => group => right => whether it is given there, or taken
     * @param array<int, WoltlabForum> $forums
     */
    public function __construct(private array $groups, array $entries, private array $forums)
    {
        $said = [];
        foreach ($forums as $id => $forum) {
            $said[$id] = [];
            // What is nearest says it first.
            foreach ([$id, ...$this->above($forum)] as $at) {
                foreach ($entries[$at] ?? [] as $group => $rights) {
                    foreach ($rights as $right => $given) {
                        $said[$id][$right][$group] ??= $given;
                    }
                }
            }
        }
        $this->said = $said;
        $known = [];
        foreach ($groups as $group) {
            $known += array_map(static fn (): true => true, $group->rights);
        }
        $this->known = $known;
    }

    /**
     * What somebody in all of these groups may in a forum.
     *
     * @param list<int> $groups by their numbers there; those everybody is in, too
     */
    public function of(array $groups, WoltlabForum $forum): ForumAccess
    {
        // Nobody can be asked for a password here, or for the address the lists did not show.
        if ($this->isHidden($forum) || $this->isLocked($forum)) {
            return ForumAccess::none();
        }
        $may = fn (WoltlabRight $right): bool => $this->may($groups, $forum, $right);
        $isGuest = array_any($groups, fn (int $group): bool => ($this->groups[$group]->kind ?? 0) === WoltlabGroup::GUESTS);
        $enters = $may(WoltlabRight::View) && $may(WoltlabRight::Enter);
        $all = $may(WoltlabRight::Read);
        // Guests have no threads of their own.
        $reads = $enters && ($all || ($may(WoltlabRight::ReadOwn) && !$isGuest)) && !($forum->isPrivate && $isGuest);
        $others = $all && (!$forum->isPrivate || $may(WoltlabRight::ReadPrivate));
        return new ForumAccess(
            view: $may(WoltlabRight::View),
            read: $reads,
            others: $others,
            start: $enters && $may(WoltlabRight::Start),
            // Whoever sees only their own threads can only reply there, which is a right of its own.
            reply: $enters && ($may(WoltlabRight::Reply) || (!$others && $may(WoltlabRight::ReplyOwn))),
            threadsHeld: isset($this->known[WoltlabRight::StartFreely->value]) && !$may(WoltlabRight::StartFreely),
            repliesHeld: isset($this->known[WoltlabRight::ReplyFreely->value]) && !$may(WoltlabRight::ReplyFreely),
        );
    }

    /** Whether a forum, or one it is in, was left out of the list of forums. */
    public function isHidden(WoltlabForum $forum): bool
    {
        return array_any([$forum->id, ...$this->above($forum)], fn (int $at): bool => $this->forums[$at]->isHidden ?? false);
    }

    /** Whether a forum, or one it is in, is behind a password. */
    public function isLocked(WoltlabForum $forum): bool
    {
        return array_any([$forum->id, ...$this->above($forum)], fn (int $at): bool => $this->forums[$at]->isLocked ?? false);
    }

    /**
     * Whether somebody in these groups could reply in their own threads, but not in those of others they read.
     *
     * @param list<int> $groups
     */
    public function onlyInTheirOwn(array $groups, WoltlabForum $forum): bool
    {
        $access = $this->of($groups, $forum);
        return $access->read && $access->others && $access->reply !== true && $this->may($groups, $forum, WoltlabRight::ReplyOwn);
    }

    /**
     * @param list<int> $groups
     */
    private function may(array $groups, WoltlabForum $forum, WoltlabRight $right): bool
    {
        $said = array_intersect_key($this->said[$forum->id][$right->value] ?? [], array_flip($groups));
        if ($said !== []) {
            return in_array(true, $said, true);
        }
        $everywhere = array_map(fn (int $group): int => $this->groups[$group]->rights[$right->value] ?? 0, $groups);
        return in_array(1, $everywhere, true) && !in_array(-1, $everywhere, true);
    }

    /**
     * @return list<int> the forums it is in, from the nearest up
     */
    private function above(WoltlabForum $forum): array
    {
        $above = [];
        for ($at = $forum->parent; $at > 0 && !isset($above[$at]) && $at !== $forum->id; $at = $this->forums[$at]->parent ?? 0) {
            $above[$at] = $at;
        }
        return array_values($above);
    }
}
