<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Admin;

use Inferno\Admin\Changes;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Setting;
use PHPUnit\Framework\TestCase;

final class ChangesTest extends TestCase
{
    public function testOnlyFieldsThatDifferAreRecordedWithBothValues(): void
    {
        $changes = Changes::between(
            ['title' => 'News', 'display_order' => 10, 'allow_posting' => true, 'icon' => 'megaphone'],
            ['title' => 'Announcements', 'display_order' => 10, 'allow_posting' => false, 'icon' => 'megaphone'],
        );

        self::assertSame([
            ['field' => 'title', 'from' => 'News', 'to' => 'Announcements'],
            ['field' => 'allow_posting', 'from' => true, 'to' => false],
        ], $changes);
        self::assertSame([], Changes::between(['a' => 1], ['a' => 1]));
    }

    public function testTheComparedFieldsCanBeChosen(): void
    {
        self::assertSame(
            [['field' => 'b', 'from' => 1, 'to' => 2]],
            Changes::between(['a' => 1, 'b' => 1], ['a' => 2, 'b' => 2], ['b', 'missing']),
        );
    }

    public function testSecretsAndEmailAddressesAreNeverStored(): void
    {
        $changes = Changes::between(
            ['smtp_password' => 'old-secret', 'webhook_secret' => 'a', 'email' => 'old@example.test', 'contact_email' => 'a@example.test', 'api_key' => 'x'],
            ['smtp_password' => 'new-secret', 'webhook_secret' => 'b', 'email' => 'new@example.test', 'contact_email' => 'b@example.test', 'api_key' => 'y'],
        );

        self::assertCount(5, $changes);
        foreach ($changes as $change) {
            self::assertSame([Changes::HIDDEN, Changes::HIDDEN], [$change['from'], $change['to']], $change['field']);
        }
        self::assertSame(['field' => 'password', 'from' => Changes::HIDDEN, 'to' => Changes::HIDDEN], Changes::one('password', null, 'hunter2'));
        self::assertStringNotContainsString('example.test', (string) json_encode($changes));
    }

    public function testLongTextKeepsTheStretchAroundTheChange(): void
    {
        $before = str_repeat('Lorem ipsum dolor sit amet. ', 40) . 'The old ending.';
        $after = str_repeat('Lorem ipsum dolor sit amet. ', 40) . 'A new ending.';

        [$change] = Changes::between(['css' => $before], ['css' => $after]);

        self::assertTrue($change['excerpt'] ?? false);
        self::assertIsString($change['from']);
        self::assertIsString($change['to']);
        self::assertStringContainsString('The old ending.', $change['from']);
        self::assertStringContainsString('A new ending.', $change['to']);
        self::assertStringStartsWith('…', $change['from']);
        self::assertLessThan(mb_strlen($before), mb_strlen($change['from']));
    }

    public function testAChangeAfterTheCutIsStillNoticed(): void
    {
        $base = str_repeat('a', 1000);
        $changes = Changes::between(['message' => $base . 'x'], ['message' => $base . 'y']);

        self::assertCount(1, $changes);
        self::assertStringEndsWith('x', (string) $changes[0]['from']);
        self::assertStringEndsWith('y', (string) $changes[0]['to']);
    }

    public function testLongListsKeepWhatWasRemovedAndAdded(): void
    {
        $before = array_map(static fn (int $i): string => "word{$i}", range(1, 80));
        $after = [...array_slice($before, 1), 'brandnew'];

        [$change] = Changes::between(['censored_words' => $before], ['censored_words' => $after]);

        self::assertTrue($change['excerpt'] ?? false);
        self::assertSame(['word1'], $change['from']);
        self::assertSame(['brandnew'], $change['to']);
    }

    public function testEnumsAndStructuredValuesAreStoredAsText(): void
    {
        $changes = Changes::between(['setting' => Setting::BoardTitle, 'map' => ['a' => 1]], ['setting' => Setting::BoardDescription, 'map' => ['a' => 2]]);

        self::assertSame('board_title', $changes[0]['from']);
        self::assertSame('board_description', $changes[0]['to']);
        self::assertSame('{"a":1}', $changes[1]['from']);
        self::assertSame(['x', 'true', ''], Changes::value(['x', true, null]));
    }

    public function testPermissionChangesUseTheirValueNames(): void
    {
        $changes = Changes::permissions(
            ['general.view' => PermissionValue::Allow, 'forum.post_thread' => PermissionValue::Allow, 'forum.edit_own' => PermissionValue::Never],
            ['general.view' => PermissionValue::Allow, 'forum.post_thread' => PermissionValue::Deny, 'forum.edit_own' => null, 'forum.react' => PermissionValue::Allow],
        );

        self::assertSame([
            ['field' => 'forum.post_thread', 'from' => 'allow', 'to' => 'deny'],
            ['field' => 'forum.edit_own', 'from' => 'never', 'to' => 'inherit'],
            ['field' => 'forum.react', 'from' => 'inherit', 'to' => 'allow'],
        ], $changes);
        self::assertSame([['field' => 'general.view', 'from' => 'allow', 'to' => 'unset']], Changes::permissions(['general.view' => PermissionValue::Allow], [], inForum: false));
    }
}
