<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Closure;
use Inferno\Import\FormerRights;
use Inferno\Import\ForumAccess;
use Inferno\Import\ForumRight;
use Inferno\User\SystemGroup;
use PHPUnit\Framework\TestCase;

final class FormerRightsTest extends TestCase
{
    private const int MEMBERS = SystemGroup::Registered->value;
    private const int READERS = 10;
    private const int CLUB = 11;
    /** One that is no group here, such as those by the number of posts. */
    private const int VETERANS = -7;

    /** Forum 1 with 2 below it, and 3, a category of its own; what the readers may there is up to a test. */
    private static function rights(ForumAccess $readers, array $members, ?ForumAccess $below = null): FormerRights
    {
        $all = ForumAccess::all();
        return new FormerRights([
            1 => [self::MEMBERS => $all, self::READERS => $readers, self::CLUB => $all, self::VETERANS => $all],
            2 => [self::MEMBERS => $all, self::READERS => $below ?? $readers, self::CLUB => $all, self::VETERANS => $all],
            3 => [self::MEMBERS => $all, self::READERS => new ForumAccess(view: true, read: false), self::CLUB => $all, self::VETERANS => $all],
        ], [
            1 => ['name' => 'News', 'parent' => 0, 'threads' => true],
            2 => ['name' => 'Market', 'parent' => 1, 'threads' => true],
            3 => ['name' => 'Everything', 'parent' => 0, 'threads' => false],
        ], $members);
    }

    /** @return list<string> what a group refuses in a forum */
    private static function refusals(array $access, int $forum = 1, int $group = self::READERS): array
    {
        return array_map(static fn (ForumRight $right): string => $right->name, $access[$forum][$group]->never);
    }

    public function testAGroupRefusesWhatItsMembersCouldNot(): void
    {
        $rights = self::rights(new ForumAccess(view: true, read: true, start: false, reply: false), [[[self::READERS], 3]]);
        $access = $rights->keep();
        self::assertSame(['Start', 'Reply'], self::refusals($access));
        self::assertSame([[], []], [self::refusals($access, 3), self::refusals($access, 1, self::CLUB)], 'Nobody reads or writes in a category.');
        self::assertSame([[self::READERS => ['News' => true, 'Market' => true]], [], [], []], [$rights->refused, $rights->lost, $rights->lostBelow, $rights->open]);
        self::assertSame([self::MEMBERS, self::READERS, self::CLUB], array_keys($access[1]), 'Groups that are none here are gone.');
    }

    public function testMembersWhoCouldByAnotherGroupStillCan(): void
    {
        $readers = new ForumAccess(view: true, read: true, start: false, reply: false);
        foreach ([[self::MEMBERS, self::READERS], [self::READERS, self::CLUB], [self::READERS, self::VETERANS]] as $groups) {
            $rights = self::rights($readers, [[$groups, 5]]);
            self::assertSame([], self::refusals($rights->keep()), implode(',', $groups));
            self::assertSame([], $rights->refused);
        }
        // Two who could not do not decide for five who could; as many do.
        $rights = self::rights($readers, [[[self::READERS, self::CLUB], 5], [[self::READERS], 2]]);
        self::assertSame([], self::refusals($rights->keep()));
        self::assertSame([self::READERS => ['News' => true, 'Market' => true]], $rights->open);
        $rights = self::rights($readers, [[[self::READERS, self::CLUB], 5], [[self::READERS], 5]]);
        self::assertSame(['Start', 'Reply'], self::refusals($rights->keep()));
        self::assertSame([[], [self::READERS => ['News' => true, 'Market' => true]]], [$rights->open, $rights->lost]);
    }

    public function testOfSeveralGroupsTheOneRefusesThatTakesItFromNobody(): void
    {
        // The readers' other members could write by the club, those of the mute group by nothing.
        $silent = new ForumAccess(view: true, read: true, start: false, reply: true);
        $rights = new FormerRights(
            [1 => [self::MEMBERS => ForumAccess::all(), self::READERS => $silent, 12 => $silent, self::CLUB => ForumAccess::all()]],
            [1 => ['name' => 'News', 'parent' => 0, 'threads' => true]],
            [[[self::READERS, 12], 1], [[self::READERS, self::CLUB], 9]],
        );
        $access = $rights->keep();
        self::assertSame([[], ['Start']], [self::refusals($access), self::refusals($access, 1, 12)]);
        self::assertSame([12 => ['News' => true]], $rights->refused);
    }

    public function testAGroupTookFromItsMembersWhatOthersGaveThem(): void
    {
        // Helpers write in the forum of the team, but the mute group's members did not, whatever else they were in.
        [$helpers, $mute] = [10, 12];
        $silent = new ForumAccess(view: true, read: true, start: false, reply: false);
        $could = static fn (ForumAccess $access): Closure => static fn (int $forum): ForumAccess => $access;
        $rights = new FormerRights(
            [1 => [self::MEMBERS => ForumAccess::none(), $helpers => ForumAccess::all(), $mute => $silent]],
            [1 => ['name' => 'Team', 'parent' => 0, 'threads' => true]],
            [[[self::MEMBERS, $helpers], 9, $could(ForumAccess::all())], [[self::MEMBERS, $helpers, $mute], 1, $could($silent)], [[self::MEMBERS, $mute], 2, $could($silent)], [[self::MEMBERS], 50, $could(ForumAccess::none())]],
        );
        $access = $rights->keep();
        self::assertSame([[], ['Start', 'Reply']], [self::refusals($access, 1, $helpers), self::refusals($access, 1, $mute)]);
        self::assertSame([[$mute => ['Team' => true]], [], []], [$rights->refused, $rights->lost, $rights->open]);

        // An administrator could do all of it here, and there, too.
        $rights = new FormerRights(
            [1 => [self::MEMBERS => ForumAccess::all(), $mute => $silent]],
            [1 => ['name' => 'News', 'parent' => 0, 'threads' => true]],
            [[[self::MEMBERS, SystemGroup::Administrator->value, $mute], 1, $could($silent)]],
        );
        self::assertSame([], self::refusals($rights->keep(), 1, $mute));
    }

    public function testWhatAGroupIsRefusedForGoodNoOtherGives(): void
    {
        $readers = new ForumAccess(view: true, read: true, start: true, reply: true, never: [ForumRight::Reply]);
        $rights = self::rights($readers, [[[self::MEMBERS, self::READERS], 4], [[SystemGroup::Administrator->value, self::READERS], 1]]);
        $access = $rights->keep();
        self::assertTrue($access[1][self::READERS]->refuses(ForumRight::Reply));
        self::assertFalse($access[1][self::READERS]->refuses(ForumRight::Start));
        // An administrator could, whatever a group of theirs says.
        self::assertSame([self::READERS => ['News' => true, 'Market' => true]], $rights->lost);
    }

    public function testSaysWhereMembersCouldDoMoreBelow(): void
    {
        $rights = self::rights(new ForumAccess(view: true, read: true, start: false, reply: true), [[[self::READERS], 2]], ForumAccess::all());
        self::assertSame(['Start'], self::refusals($rights->keep()));
        self::assertSame([[self::READERS => ['News' => true]], [self::READERS => ['Market' => true]]], [$rights->refused, $rights->lostBelow]);
        // Whoever does not see a forum sees none below it, refused or not.
        $rights = self::rights(ForumAccess::none(), [[[self::READERS], 2]], ForumAccess::all());
        self::assertTrue($rights->keep()[1][self::READERS]->refuses(ForumRight::Reply));
    }

    public function testSaysWhoseWordsWaitedForApproval(): void
    {
        $rights = self::rights(new ForumAccess(view: true, read: true, start: true, reply: true, repliesHeld: true), [[[self::READERS], 2]]);
        self::assertSame([], self::refusals($rights->keep()));
        self::assertSame([self::READERS => ['News' => true, 'Market' => true]], $rights->waited);
    }
}
