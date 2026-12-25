<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\ForumAccess;
use Inferno\Import\ForumRight;
use Inferno\Import\Invision\InvisionAccess;
use PHPUnit\Framework\TestCase;

final class InvisionAccessTest extends TestCase
{
    private const array LISTS = ['perm_view' => '*', 'perm_2' => ',2,3,4,', 'perm_3' => '4', 'perm_4' => '3,4'];

    /** What somebody may, in letters: view, read, others, start, reply; "?" after what waits. */
    private static function letters(?ForumAccess $access): string
    {
        $letters = ['v' => ForumRight::View, 'r' => ForumRight::Read, 'o' => ForumRight::Others, 's' => ForumRight::Start, 'a' => ForumRight::Reply];
        return $access === null ? 'nobody' : implode('', array_map(static fn (string $letter, ForumRight $right): string => $access->may($right) ? $letter . ($access->holds($right) ? '?' : '') : '', array_keys($letters), $letters));
    }

    /**
     * @param array<string, scalar|null> $forum
     * @param array<string, scalar|null> $lists
     * @param array<int, array<string, scalar|null>> $groups
     * @param array<int, string> $clubs
     * @param array<int, list<string>> $sets
     * @return array<int, string>
     */
    private static function in(array $forum, array $lists = self::LISTS, array $groups = [2 => [], 3 => [], 4 => [], 8 => []], bool $first = false, array $clubs = [], array $sets = []): array
    {
        return array_map(self::letters(...), new InvisionAccess($first, $groups, $clubs, $sets)->in($forum, $lists));
    }

    public function testListsNameGroups(): void
    {
        self::assertSame([2 => 'vro', 3 => 'vroa', 4 => 'vrosa', 8 => 'v'], self::in([]));
        self::assertSame([2 => '', 3 => '', 4 => '', 8 => ''], self::in([], []));
    }

    /** There they name sets of permissions, and those for topics and replies are the other way round. */
    public function testIn3GroupsHaveSetsOfPermissions(): void
    {
        $groups = [2 => ['g_perm_id' => '9'], 3 => ['g_perm_id' => '3'], 5 => ['g_perm_id' => '8,4'], 6 => ['g_perm_id' => '4', 'g_other_topics' => 0, 'g_reply_other_topics' => 0]];
        self::assertSame(
            [2 => 'v', 3 => 'vros', 5 => 'vrosa', 6 => 'vrs', InvisionAccess::SET + 1 => 'vros'],
            self::in([], groups: $groups, first: true, sets: [InvisionAccess::SET + 1 => ['3']]),
        );
    }

    public function testAClosedClubIsForItsMembers(): void
    {
        $lists = ['perm_view' => '*', 'perm_2' => '*', 'perm_3' => 'c7,cm', 'perm_4' => '*'];
        $club = InvisionAccess::CLUB + 7;
        self::assertSame([3 => '', $club => 'vrosa'], self::in(['club_id' => 7], $lists, [3 => []], clubs: [7 => 'private']));
        self::assertSame([3 => 'vroa', $club => 'vrosa'], self::in(['club_id' => 7], $lists, [3 => []], clubs: [7 => 'open']));
        // Its members see it, whatever the lists say; and nobody the forums of a club that is gone.
        self::assertSame([3 => '', $club => 'vro'], self::in(['club_id' => 7], [], [3 => []], clubs: [7 => 'closed']));
        self::assertSame([3 => ''], self::in(['club_id' => 9], $lists, [3 => []], clubs: [7 => 'open']));
    }

    public function testWhatTheBoardCannotAskForStaysClosed(): void
    {
        self::assertSame([2 => '', 3 => '', 4 => 'vrosa', 8 => ''], self::in(['password' => 'x', 'password_override' => '4']));
        self::assertSame([2 => '', 3 => '', 4 => '', 8 => ''], self::in(['min_posts_view' => 10]));
        self::assertSame([2 => 'vro', 3 => 'vro', 4 => 'vro', 8 => 'v'], self::in(['min_posts_post' => 10]));
    }

    public function testWhatWaitsForApproval(): void
    {
        $groups = [3 => [], 4 => ['g_avoid_q' => 1], 5 => ['g_mod_preview' => 1], 6 => ['g_view_board' => 0]];
        $lists = array_fill_keys(['perm_view', 'perm_2', 'perm_3', 'perm_4'], '*');
        self::assertSame([3 => 'vrs?a?', 4 => 'vrsa', 5 => 'vrs?a?', 6 => ''], self::in(['preview_posts' => 1, 'can_view_others' => 0], $lists, $groups));
        self::assertSame([3 => 'vros?a', 4 => 'vrosa', 5 => 'vros?a?', 6 => ''], self::in(['preview_posts' => 2], $lists, $groups));
        self::assertSame([3 => 'vrosa?', 4 => 'vrosa', 5 => 'vros?a?', 6 => ''], self::in(['preview_posts' => 3], $lists, $groups));
    }
}
