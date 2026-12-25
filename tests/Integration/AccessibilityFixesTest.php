<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;

final class AccessibilityFixesTest extends ForumTestCase
{
    public function testHeaderLinksNameTheirUnreadCounts(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->get('/')->assertOk()
            ->assertSee('aria-label="Alerts" data-label="Alerts" data-count="0"')
            ->assertSee('role="dialog" aria-label="Alerts"');

        static::$db->execute("UPDATE users SET alerts_unread = 3 WHERE username = 'Mira'");
        $mira->get('/')->assertOk()->assertSee('aria-label="Alerts (3 unread)" data-label="Alerts" data-count="3"');

        // The badge shows at most 99+, the name and data-count the exact number.
        static::$db->execute("UPDATE users SET alerts_unread = 120 WHERE username = 'Mira'");
        $mira->get('/')->assertOk()
            ->assertSee('aria-label="Alerts (120 unread)" data-label="Alerts" data-count="120"')
            ->assertSee('data-alerts-count aria-hidden="true">99+</span>');

        static::$db->execute("UPDATE users SET alerts_unread = 3, locale = 'de' WHERE username = 'Mira'");
        $mira->get('/')->assertOk()->assertSee('aria-label="Benachrichtigungen (3 ungelesen)"');
    }

    public function testUnreadThreadRowsSayUnread(): void
    {
        $anna = $this->memberClient('Anna');
        $mira = $this->memberClient('Mira');
        $id = $this->startThread($anna, 'Seed swap this spring');

        $mira->get('/whats-new')->assertOk()->assertSee('Seed swap this spring<span class="visually-hidden"> (Unread)</span>');
        $mira->get("/threads/{$id}/seed-swap-this-spring")->assertOk();
        $mira->get('/whats-new')->assertOk()->assertSee('Seed swap this spring</a>')
            ->assertDontSee('Seed swap this spring<span class="visually-hidden">');
    }

    public function testThreadPageHasAStatusRegionForNewReplies(): void
    {
        $anna = $this->memberClient('Anna');
        $id = $this->startThread($anna);
        $anna->get("/threads/{$id}/hello-world-thread")->assertOk()->assertSee('role="status" data-live-status');
    }

    public function testPermissionRadiosAreNamedByRowAndColumn(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/groups/2/permissions')->assertOk()
            ->assertSee('<th scope="row" class="perm-row"><span class="perm-name" id="perm-forum-view">')
            ->assertSee('aria-labelledby="perm-forum-view perm-col-forum-0"')
            ->assertSee('id="perm-col-forum-0">Not set</th>')
            ->assertDontSee('id="perm-col-forum-2"');
        $admin->get('/admin/nodes/5/permissions?group=2')->assertOk()
            ->assertSee('id="perm-col-forum-0">Inherit</th>')
            ->assertSee('id="perm-col-forum-2">Revoke</th>')
            ->assertSee('aria-describedby="perm-forum-view-inherited"');
    }

    public function testNodePermissionsShowWhatInheritWouldGive(): void
    {
        $permissions = $this->app()->container->get(PermissionService::class);
        $group = SystemGroup::Registered->value;
        $category = (int) $this->node(self::GENERAL)['parent_id'];
        self::assertGreaterThan(0, $category);

        // Registered members may reply board-wide by default.
        $inherited = $permissions->inheritedEntries($group, [$category]);
        self::assertSame(PermissionValue::Allow, $inherited['forum.post_reply']);

        // Revoked in the category: nothing reaches the forum.
        $permissions->saveEntries($group, $category, ['forum.post_reply' => PermissionValue::Deny]);
        self::assertNull($permissions->inheritedEntries($group, [$category])['forum.post_reply']);

        // Never in the category sticks, and the page says it cannot be allowed below.
        $permissions->saveEntries($group, $category, ['forum.post_reply' => PermissionValue::Never]);
        self::assertSame(PermissionValue::Never, $permissions->inheritedEntries($group, [$category])['forum.post_reply']);
        $page = $this->adminClient()->get('/admin/nodes/' . self::GENERAL . '/permissions?group=' . $group)->assertOk();
        self::assertMatchesRegularExpression(
            '~id="perm-forum-post_reply">[^<]+</span>\s*<small class="perm-inherited is-never" id="perm-forum-post_reply-inherited">Inherited: never \(cannot be allowed here\)</small>~',
            $page->body(),
        );
        self::assertMatchesRegularExpression(
            '~id="perm-forum-view">[^<]+</span>\s*<small class="perm-inherited is-allowed" id="perm-forum-view-inherited">Inherited: allowed</small>~',
            $page->body(),
        );
    }
}
