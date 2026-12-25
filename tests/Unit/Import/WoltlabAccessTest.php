<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\ForumAccess;
use Inferno\Import\Woltlab\WoltlabAccess;
use Inferno\Import\Woltlab\WoltlabForum;
use Inferno\Import\Woltlab\WoltlabGroup;
use PHPUnit\Framework\TestCase;

final class WoltlabAccessTest extends TestCase
{
    // Everybody, guests, registered members, administrators, helpers, and those who only read.
    private const array GUEST = [1, 2];
    private const array MEMBER = [1, 3];
    private const array ADMINISTRATOR = [1, 3, 4];
    private const array HELPER = [1, 3, 5];
    private const array READER = [1, 3, 6];

    private const array READS = ['canViewBoard' => 1, 'canEnterBoard' => 1, 'canReadThread' => 1];
    private const array WRITES = ['canStartThread' => 1, 'canReplyThread' => 1, 'canStartThreadWithoutModeration' => 1, 'canReplyThreadWithoutModeration' => 1];

    /**
     * News (1) with Market (2) below it, and Team (3) with Archive (4) and, in that, Old (5).
     *
     * @param array<int, array<int, array<string, bool>>> $entries
     * @param array<int, array<string, mixed>> $forums what is special about some
     * @param array<int, array<string, int>> $groups what is special about some
     */
    private static function access(array $entries, array $forums = [], array $groups = []): WoltlabAccess
    {
        $everywhere = [1 => self::READS, 2 => [], 3 => self::WRITES, 4 => ['canReadPrivateThread' => 1], 5 => [], 6 => []];
        $kinds = [1 => WoltlabGroup::EVERYBODY, 2 => WoltlabGroup::GUESTS, 3 => WoltlabGroup::REGISTERED];
        return new WoltlabAccess(
            array_combine(array_keys($everywhere), array_map(static fn (int $id): WoltlabGroup => new WoltlabGroup($id, $kinds[$id] ?? WoltlabGroup::OTHER, "Group {$id}", rights: [...$everywhere[$id], ...$groups[$id] ?? []]), array_keys($everywhere))),
            $entries,
            self::forums($forums),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $special
     * @return array<int, WoltlabForum>
     */
    private static function forums(array $special = []): array
    {
        $forums = [];
        foreach ([1 => 0, 2 => 1, 3 => 0, 4 => 3, 5 => 4] as $id => $parent) {
            $forums[$id] = new WoltlabForum(...[...['id' => $id, 'parent' => $parent, 'title' => "Forum {$id}", 'description' => '', 'order' => $id], ...$special[$id] ?? []]);
        }
        return $forums;
    }

    /** What somebody may, in short: "read own start reply", "title" for a forum they only see, "" for one they do not. */
    private static function in(WoltlabAccess $access, array $groups, int $forum, array $forums = []): string
    {
        $may = $access->of($groups, self::forums($forums)[$forum]);
        return !$may->view ? '' : (!$may->read ? 'title' : implode(' ', array_filter([
            $may->others ? 'read' : 'own', $may->start === true ? ($may->threadsHeld ? 'start?' : 'start') : '', $may->reply === true ? ($may->repliesHeld ? 'reply?' : 'reply') : '',
        ])));
    }

    public function testWithoutAWordInTheForumWhatGroupsMayEverywhereCounts(): void
    {
        $access = self::access([]);
        self::assertSame(['read', 'read start reply', 'read start reply'], [self::in($access, self::GUEST, 1), self::in($access, self::MEMBER, 2), self::in($access, self::READER, 5)]);
        // Never is stronger than any yes.
        $access = self::access([], groups: [6 => ['canStartThread' => -1, 'canReplyThread' => 0]]);
        self::assertSame('read reply', self::in($access, self::READER, 1));
        self::assertSame('read start reply', self::in($access, self::MEMBER, 1));
    }

    public function testOneWordInTheForumSilencesWhatIsSaidEverywhere(): void
    {
        // The usual way to a forum for the team: "no" for everybody, "yes" for the helpers.
        $team = [3 => [1 => ['canViewBoard' => false], 5 => ['canViewBoard' => true]]];
        $access = self::access($team);
        self::assertSame(['', '', 'read start reply'], [self::in($access, self::GUEST, 3), self::in($access, self::MEMBER, 3), self::in($access, self::HELPER, 3)]);
        self::assertSame('', self::in($access, self::ADMINISTRATOR, 3), 'Nor the administrators, whom nobody had let in.');
        // It holds below, for each group and right, until something nearer says otherwise.
        $access = self::access($team + [4 => [5 => ['canStartThread' => false]], 5 => [1 => ['canViewBoard' => true], 5 => ['canStartThread' => true]]]);
        self::assertSame(['', 'read reply', 'read start reply'], [self::in($access, self::MEMBER, 4), self::in($access, self::HELPER, 4), self::in($access, self::HELPER, 5)]);
        self::assertSame(['read', 'read start reply'], [self::in($access, self::GUEST, 5), self::in($access, self::MEMBER, 5)]);
    }

    public function testOfSeveralWordsAYesIsEnough(): void
    {
        $access = self::access([1 => [3 => ['canReplyThread' => true], 6 => ['canReplyThread' => false, 'canStartThread' => false]]]);
        self::assertSame('read reply', self::in($access, self::READER, 1), 'A no against what is only said everywhere.');
        // In both groups, one gives what the other takes.
        $access = self::access([1 => [5 => ['canStartThread' => true], 6 => ['canStartThread' => false]]], groups: [3 => ['canStartThread' => 0]]);
        self::assertSame(['read start reply', 'read reply', 'read reply'], [self::in($access, [1, 3, 5, 6], 1), self::in($access, self::READER, 1), self::in($access, self::MEMBER, 1)]);
    }

    public function testWhoSeesAForumMayNotReadIt(): void
    {
        $access = self::access([1 => [2 => ['canEnterBoard' => false]], 2 => [2 => ['canEnterBoard' => true, 'canReadThread' => false]]]);
        self::assertSame(['title', 'title', 'read start reply'], [self::in($access, self::GUEST, 1), self::in($access, self::GUEST, 2), self::in($access, self::MEMBER, 1)]);
    }

    public function testPrivateForums(): void
    {
        $private = [1 => ['isPrivate' => true]];
        $access = self::access([1 => [5 => ['canReadPrivateThread' => true]]], $private, [3 => ['canReplyThread' => 0, 'canReplyOwnThread' => 1]]);
        self::assertSame(['title', 'own start reply', 'read start'], [self::in($access, self::GUEST, 1, $private), self::in($access, self::MEMBER, 1, $private), self::in($access, self::HELPER, 1, $private)]);
        self::assertSame('title', self::in($access, [1, 2, 4], 1, $private), 'A guest has no threads of their own, whatever else they may.');
        self::assertSame('read start', self::in($access, self::ADMINISTRATOR, 1, $private), 'What is said there of the helpers is nothing about them: what they may everywhere counts.');
    }

    public function testOnlyInTheirOwnThreads(): void
    {
        $own = [3 => ['canReplyThread' => 0, 'canReplyOwnThread' => 1]];
        $access = self::access([], groups: $own);
        self::assertTrue($access->onlyInTheirOwn(self::MEMBER, self::forums()[1]));
        self::assertFalse($access->onlyInTheirOwn(self::GUEST, self::forums()[1]));
        self::assertSame('read start', self::in($access, self::MEMBER, 1));
        // Version 3 could let members read only their own threads.
        $access = self::access([1 => [1 => ['canReadThread' => false], 3 => ['canReadOwnThread' => true]]], groups: $own);
        self::assertSame(['title', 'own start reply'], [self::in($access, self::GUEST, 1), self::in($access, self::MEMBER, 1)]);
    }

    public function testWhatWaitsForApproval(): void
    {
        $access = self::access([1 => [3 => ['canStartThreadWithoutModeration' => false]]]);
        self::assertSame('read start? reply', self::in($access, self::MEMBER, 1));
        // Where the forum's version has no word for it, nothing waits.
        $free = new WoltlabAccess([3 => new WoltlabGroup(3, WoltlabGroup::REGISTERED, 'Members', rights: [...self::READS, 'canStartThread' => 1])], [], self::forums());
        self::assertSame('read start', self::in($free, [3], 1));
    }

    public function testHiddenForumsAndThoseInACircle(): void
    {
        $access = self::access([], [3 => ['isHidden' => true]]);
        self::assertTrue($access->isHidden(self::forums()[5]));
        self::assertEquals(ForumAccess::none(), $access->of(self::ADMINISTRATOR, self::forums()[5]));
        self::assertFalse($access->isHidden(self::forums()[1]));
        $access = self::access([], [3 => ['isLocked' => true]]);
        self::assertSame([true, false, ''], [$access->isLocked(self::forums()[4]), $access->isHidden(self::forums()[4]), self::in($access, self::MEMBER, 4)]);
        $access = self::access([2 => [3 => ['canViewBoard' => false]]], [1 => ['parent' => 2]]);
        self::assertSame(['', ''], [self::in($access, self::MEMBER, 1, [1 => ['parent' => 2]]), self::in($access, self::MEMBER, 2)]);
    }
}
