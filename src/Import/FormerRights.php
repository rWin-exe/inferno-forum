<?php

declare(strict_types=1);

namespace Inferno\Import;

use Closure;
use Inferno\User\SystemGroup;

/**
 * Keeps an import from giving anybody more than they had.
 *
 * Everybody with an account is a registered member here. Somebody the old
 * forum had only in groups that could do less than its registered members
 * would so get rights they never had. A group of theirs refuses them those
 * for good (Never), whatever else they are in: the one that takes them from
 * the fewest who had them by another group. Never holds in the forums below,
 * too, which is said of those where the group could do more.
 *
 * Here somebody may what any of their groups may. Where that was not so,
 * because one group took from its members what others gave them, whoever
 * reads the old forum says what those in some groups could do.
 */
final class FormerRights
{
    /** @var array<int, array<string, true>> group here => the forums it refuses something in for good */
    public private(set) array $refused = [];
    /** @var array<int, array<string, true>> those where some of its members could do more, by another group */
    public private(set) array $lost = [];
    /** @var array<int, array<string, true>> forums below one of those, where its members could do more */
    public private(set) array $lostBelow = [];
    /** @var array<int, array<string, true>> forums where a few of its members could do less than the most, who decide */
    public private(set) array $open = [];
    /** @var array<int, array<string, true>> forums where what its members wrote waited for approval, but not what other members did */
    public private(set) array $waited = [];

    /** @var array<int, array<int, ForumAccess>> forum => group here => what it may */
    private array $access;
    /** @var list<array{list<int>, int, (Closure(int): ForumAccess)|null}> the groups members were in, how many were in just these, and what they could do in a forum */
    private readonly array $members;
    /** @var array<int, list<int>> forum => for each of $members, the rights they had there, as bits */
    private array $had = [];

    /**
     * @param array<int, array<int, ForumAccess>> $access forum => group here => what it may; one that gave
     *        members rights there and is no group here has a number below zero
     * @param array<int, array{name: string, parent: int, threads: bool}> $forums the forum each is in, and
     *        whether it holds threads (categories and links do not)
     * @param iterable<array{0: list<int>, 1: int, 2?: Closure(int): ForumAccess}> $members the groups members were
     *        in, the registered ones only if they were, how many were in just these, and what they could do in
     *        a forum, if that was not what any of the groups could
     */
    public function __construct(array $access, private readonly array $forums, iterable $members)
    {
        $this->access = $access;
        $list = [];
        foreach ($members as $of) {
            $list[] = [array_values(array_diff($of[0], [SystemGroup::Guest->value])), $of[1], in_array(SystemGroup::Administrator->value, $of[0], true) ? null : $of[2] ?? null];
        }
        $this->members = $list;
        foreach ($access as $forum => $groups) {
            $this->had[$forum] = array_map(static fn (array $of): int => self::bits($of[2] !== null ? $of[2]($forum) : self::together($of[0], $groups)), $list);
        }
    }

    /**
     * @return array<int, array<int, ForumAccess>> what each group may, without those that are none here
     */
    public function keep(): array
    {
        $below = $this->below();
        foreach ($this->access as $forum => $groups) {
            $everybody = $groups[SystemGroup::Registered->value] ?? ForumAccess::none();
            foreach (ForumRight::cases() as $right) {
                if ($right === ForumRight::View || ($this->forums[$forum]['threads'] ?? true)) {
                    $this->refuseInstead($forum, $right, $below[$forum] ?? [], $everybody->may($right));
                }
            }
            $this->findHeld($forum, $everybody);
        }
        return array_map(static fn (array $groups): array => array_filter($groups, static fn (int $group): bool => $group > 0, ARRAY_FILTER_USE_KEY), $this->access);
    }

    /**
     * Has a group refuse a right in a forum that its members had not, and would get here: as registered
     * members, or by another group.
     *
     * @param list<int> $below the forums below it
     */
    private function refuseInstead(int $forum, ForumRight $right, array $below, bool $isEverybodys): void
    {
        $having = $this->countByGroup($forum, $right);
        $lacking = [];
        foreach ($this->members as $index => [$groups, $count]) {
            $groups = array_values(array_filter($groups, static fn (int $group): bool => $group > 0 && $group !== SystemGroup::Registered->value));
            if ($groups !== [] && ($this->had[$forum][$index] & $right->value) === 0 && ($isEverybodys || (self::bits(self::together($groups, $this->access[$forum])) & $right->value) !== 0)) {
                usort($groups, static fn (int $a, int $b): int => ($having[$a] ?? 0) <=> ($having[$b] ?? 0));
                $lacking[$groups[0]] = ($lacking[$groups[0]] ?? 0) + $count;
            }
        }
        $name = $this->nameOf($forum);
        foreach ($lacking as $group => $count) {
            if ($count < ($having[$group] ?? 0)) {
                $this->open[$group][$name] = true;
                continue;
            }
            $this->access[$forum][$group] = ($this->access[$forum][$group] ?? ForumAccess::none())->refusing($right);
            $this->refused[$group][$name] = true;
            if (($having[$group] ?? 0) > 0) {
                $this->lost[$group][$name] = true;
            }
            // Whoever does not see a forum sees none below it here, refused or not.
            foreach ($right === ForumRight::View ? [] : $below as $one) {
                if (($this->countByGroup($one, $right)[$group] ?? 0) > 0) {
                    $this->lostBelow[$group][$this->nameOf($one)] = true;
                }
            }
        }
    }

    /**
     * How many of each group's members had a right in a forum, by whichever of their groups.
     *
     * @return array<int, int>
     */
    private function countByGroup(int $forum, ForumRight $right): array
    {
        $having = [];
        foreach ($this->members as $index => [$groups, $count]) {
            foreach ((($this->had[$forum] ?? [])[$index] ?? 0) & $right->value ? $groups : [] as $group) {
                $having[$group] = ($having[$group] ?? 0) + $count;
            }
        }
        return $having;
    }

    private function findHeld(int $forum, ForumAccess $everybody): void
    {
        foreach ([ForumRight::Start, ForumRight::Reply] as $right) {
            if (!$everybody->may($right) || $everybody->holds($right)) {
                continue;
            }
            foreach ($this->members as $index => [$groups]) {
                $group = array_find($groups, static fn (int $group): bool => $group > 0);
                if ($group !== null && ($this->had[$forum][$index] & $right->value) !== 0 && self::together($groups, $this->access[$forum])->holds($right)) {
                    $this->waited[$group][$this->nameOf($forum)] = true;
                }
            }
        }
    }

    /**
     * What somebody in all of these groups may.
     *
     * @param list<int> $groups
     * @param array<int, ForumAccess> $access
     */
    private static function together(array $groups, array $access): ForumAccess
    {
        if (in_array(SystemGroup::Administrator->value, $groups, true)) {
            return ForumAccess::all();
        }
        $together = ForumAccess::none();
        foreach ($groups as $group) {
            $together = ($access[$group] ?? ForumAccess::none())->with($together);
        }
        return $together;
    }

    private static function bits(ForumAccess $access): int
    {
        $bits = 0;
        foreach (ForumRight::cases() as $right) {
            $bits |= $access->may($right) && !$access->refuses($right) ? $right->value : 0;
        }
        return $bits;
    }

    /**
     * @return array<int, list<int>> forum => all below it that say who may do what
     */
    private function below(): array
    {
        $below = [];
        foreach (array_keys($this->access) as $forum) {
            $passed = [$forum => true];
            for ($above = $this->forums[$forum]['parent'] ?? 0; isset($this->forums[$above]) && !isset($passed[$above]); $above = $this->forums[$above]['parent']) {
                $passed[$above] = true;
                $below[$above][] = $forum;
            }
        }
        return $below;
    }

    private function nameOf(int $forum): string
    {
        return $this->forums[$forum]['name'] ?? (string) $forum;
    }
}
