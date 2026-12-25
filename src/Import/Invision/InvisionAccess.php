<?php

declare(strict_types=1);

namespace Inferno\Import\Invision;

use Inferno\Import\ForumAccess;

/**
 * Who may do what in Invision's forums. For each forum it keeps lists of who
 * may see it, read it, start topics and reply: "*" for everybody, or numbers.
 * A member may what one of their groups may.
 *
 * Since version 4 the numbers are groups, and "c5" stands for the members of
 * a club. In IP.Board 3 they are sets of permissions, of which a group has
 * one or more, and a member may have others in place of their groups'. The
 * lists for topics and for replies changed places in between.
 */
final readonly class InvisionAccess
{
    /** Clubs, and sets of permissions of single members, are groups here, with numbers above those of the groups there. */
    public const int CLUB = 1_000_000_000;
    public const int SET = 2_000_000_000;

    /**
     * @param array<int, array<string, scalar|null>> $groups the groups there, by number, without those nobody has rights by
     * @param array<int, string> $clubs club => what kind it is
     * @param array<int, list<string>> $sets a member's own permission sets, as a group's number (see SET) => their numbers
     */
    public function __construct(private bool $first, private array $groups, private array $clubs = [], private array $sets = [])
    {
    }

    /**
     * @param array<string, scalar|null> $forum
     * @param array<string, scalar|null> $lists its row among the permissions; empty when it has none, which lets nobody in
     * @return array<int, ForumAccess> group, club or set of permissions => what it may
     */
    public function in(array $forum, array $lists): array
    {
        $access = [];
        $club = (int) ($forum['club_id'] ?? 0);
        // What is in a club that others do not see is for its members alone, whatever else the lists say.
        $closed = $club > 0 && !in_array($this->clubs[$club] ?? '', ['public', 'open', 'readonly'], true);
        $password = trim((string) ($forum['password'] ?? '')) !== '';
        $free = self::numbers($forum['password_override'] ?? '');
        foreach ($this->groups as $number => $group) {
            $may = $this->first ? self::numbers($group['g_perm_id'] ?? '') : [(string) $number];
            $access[$number] = $closed || ($password && !in_array((string) $number, $free, true)) || (int) ($group['g_view_board'] ?? 1) !== 1
                ? ForumAccess::none()
                : $this->with($may, $forum, $lists, $group);
        }
        foreach ($this->sets as $number => $may) {
            $access[$number] = $password ? ForumAccess::none() : $this->with($may, $forum, $lists, []);
        }
        if ($club > 0 && isset($this->clubs[$club])) {
            // Those in the club see its forums; whether they may write there, the lists say.
            $access[self::CLUB + $club] = $this->with(["c{$club}"], $forum, $lists, [])->reading();
        }
        return $access;
    }

    /**
     * @param list<string> $as what stands for somebody in the lists
     * @param array<string, scalar|null> $forum
     * @param array<string, scalar|null> $lists
     * @param array<string, scalar|null> $group
     */
    private function with(array $as, array $forum, array $lists, array $group): ForumAccess
    {
        $listed = static function (string $name) use ($as, $lists): bool {
            $list = trim((string) ($lists[$name] ?? ''));
            return $list === '*' || array_intersect($as, self::numbers($list)) !== [];
        };
        [$start, $reply] = $this->first ? ['perm_4', 'perm_3'] : ['perm_3', 'perm_4'];
        // Somebody new could not do it yet, whichever groups they were in; everybody here may be new.
        $sees = (int) ($forum['min_posts_view'] ?? 0) <= 0;
        $writes = (int) ($forum['min_posts_post'] ?? 0) <= 0;
        $others = (int) ($forum['can_view_others'] ?? 1) === 1 && (int) ($group['g_other_topics'] ?? 1) === 1;
        // Whose writing waits: everything of a group's, and in a forum all of it (1), topics (2) or replies (3).
        $held = (int) ($group['g_mod_preview'] ?? 0) > 0;
        $waits = (int) ($group['g_avoid_q'] ?? 0) === 1 ? 0 : (int) ($forum['preview_posts'] ?? 0);
        return new ForumAccess(
            view: $sees && $listed('perm_view'),
            read: $sees && $listed('perm_view') && $listed('perm_2'),
            others: $others,
            start: $writes && $listed($start) && (int) ($group['g_post_new_topics'] ?? 1) === 1,
            reply: $writes && $listed($reply) && (int) ($group['g_reply_other_topics'] ?? 1) === 1,
            threadsHeld: $held || in_array($waits, [1, 2], true),
            repliesHeld: $held || in_array($waits, [1, 3], true),
        );
    }

    /**
     * The numbers in one of Invision's lists (",3,4,c7,").
     *
     * @return list<string>
     */
    public static function numbers(int|float|string|bool|null $list): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', (string) $list)), static fn (string $number): bool => $number !== '')));
    }
}
