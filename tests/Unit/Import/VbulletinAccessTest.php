<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\ForumAccess;
use Inferno\Import\ForumRight;
use Inferno\Import\Vbulletin\VbulletinAccess;
use Inferno\Import\Vbulletin\VbulletinBits as Bits;
use Inferno\Import\Vbulletin\VbulletinForum;
use PHPUnit\Framework\TestCase;

final class VbulletinAccessTest extends TestCase
{
    private const int READER = Bits::VIEW | Bits::OTHERS | Bits::READ | Bits::FORUM_DECIDES;
    private const int MEMBER = self::READER | Bits::START | Bits::REPLY_OWN | Bits::REPLY;

    private static function forum(int $id, int $parent = 0, int $options = Bits::ACTIVE, string $password = '', bool $isListed = true): VbulletinForum
    {
        return new VbulletinForum($id, $parent, "Forum {$id}", '', $id, $options, password: $password, isListed: $isListed);
    }

    /** What somebody may, in letters: view, read, others, start, reply; "?" after what waits. */
    private static function letters(ForumAccess $access): string
    {
        $letters = ['v' => ForumRight::View, 'r' => ForumRight::Read, 'o' => ForumRight::Others, 's' => ForumRight::Start, 'a' => ForumRight::Reply];
        return implode('', array_map(static fn (string $letter, ForumRight $right): string => $access->may($right) ? $letter . ($access->holds($right) ? '?' : '') : '', array_keys($letters), $letters));
    }

    /**
     * @param array<int, int> $groups
     * @param array<int, array<int, array{int, bool}>> $own
     * @param list<VbulletinForum> $forums the last is the one asked about
     * @return array<int, string>
     */
    private static function in(array $groups, array $own, VbulletinForum ...$forums): array
    {
        $byId = array_column($forums, null, 'id');
        return array_map(self::letters(...), new VbulletinAccess($groups, $own, $byId)->in($forums[array_key_last($forums)]));
    }

    public function testAForumMayGiveOthersThanEverywhereAndSoDoThoseBelow(): void
    {
        $groups = [1 => self::READER, 2 => self::MEMBER, 5 => self::MEMBER];
        $own = [10 => [1 => [0, false], 2 => [self::READER, false]], 11 => [1 => [self::READER, false]]];
        self::assertSame([1 => 'vro', 2 => 'vrosa', 5 => 'vrosa'], self::in($groups, $own, self::forum(9)));
        self::assertSame([1 => '', 2 => 'vro', 5 => 'vrosa'], self::in($groups, $own, self::forum(10)));
        // The nearest counts for each group.
        self::assertSame([1 => 'vro', 2 => 'vro', 5 => 'vrosa'], self::in($groups, $own, self::forum(10), self::forum(11, 10), self::forum(12, 11)));
    }

    public function testOnesOwnThreads(): void
    {
        $own = self::MEMBER & ~Bits::OTHERS;
        self::assertSame([2 => 'vrsa', 3 => 'vros'], self::in([2 => $own, 3 => self::MEMBER & ~Bits::REPLY], [], self::forum(1)));
        $access = new VbulletinAccess([2 => $own, 3 => self::MEMBER & ~Bits::REPLY], [], [1 => self::forum(1)]);
        self::assertSame([3], $access->onlyInTheirOwn(self::forum(1)));
    }

    public function testWhatWaits(): void
    {
        $held = self::MEMBER & ~Bits::FORUM_DECIDES;
        self::assertSame([2 => 'vros?a?', 3 => 'vrosa'], self::in([2 => $held, 3 => self::MEMBER], [], self::forum(1)));
        self::assertSame([3 => 'vros?a'], self::in([3 => self::MEMBER], [], self::forum(1, options: Bits::ACTIVE | Bits::HOLD_THREADS)));
        self::assertSame([3 => 'vrosa?'], self::in([3 => self::MEMBER], [], self::forum(1, options: Bits::ACTIVE | Bits::HOLD_REPLIES)));
        self::assertSame([3 => 'vros?a?'], self::in([3 => self::MEMBER], [1 => [3 => [self::MEMBER, true]]], self::forum(1)));
    }

    /** Older versions knew neither: what none of its groups has, was not there to be refused. */
    public function testWhatAVersionDoesNotKnowRefusesNothing(): void
    {
        $old = Bits::VIEW | Bits::OTHERS | Bits::START | Bits::REPLY;
        self::assertSame([2 => 'vrosa'], self::in([2 => $old], [], self::forum(1)));
        // Once one of them has it, the others do not.
        self::assertSame([2 => 'v', 3 => 'vrosa'], self::in([2 => $old, 3 => self::MEMBER], [], self::forum(1)));
    }

    public function testWhatNobodySawStaysClosed(): void
    {
        $groups = [2 => self::MEMBER];
        self::assertSame([2 => ''], self::in($groups, [], self::forum(1, options: 0)));
        self::assertSame([2 => ''], self::in($groups, [], self::forum(1, isListed: false)));
        self::assertSame([2 => ''], self::in($groups, [], self::forum(1, options: Bits::ACTIVE | Bits::PASSWORD, password: 'secret')));
        self::assertSame([2 => 'vrosa'], self::in($groups, [], self::forum(1, options: Bits::ACTIVE | Bits::PASSWORD)));
        // Nor what was in one of these; and a circle is no reason to wait forever.
        self::assertSame([2 => ''], self::in($groups, [], self::forum(1, options: 0), self::forum(2, 1)));
        self::assertSame([2 => 'vrosa'], self::in($groups, [], self::forum(1, 2), self::forum(2, 1)));
    }
}
