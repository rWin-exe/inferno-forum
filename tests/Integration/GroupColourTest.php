<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

/**
 * Group colours: administrators pick one of the readable colours for a
 * group, and its members' names and a staff group's badge take it on.
 */
final class GroupColourTest extends ForumTestCase
{
    public function testAdministratorsGiveAGroupAColourItsMembersAreShownIn(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/groups/create')->assertOk()
            ->assertSee('Name colour')
            ->assertSee('<input type="radio" name="style" value="teal" >', false)
            ->assertSee('<span class="username username--teal">Teal</span>', false)
            ->assertSee('<input type="radio" name="style" value="" checked>', false);

        $admin->post('/admin/groups/create', ['title' => 'Supporters', 'style' => 'teal', 'display_priority' => '200'])->assertRedirect('/admin/groups/');
        $group = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Supporters'");
        self::assertSame('teal', $this->scalar('SELECT style FROM user_groups WHERE id = ?', [$group]));
        $admin->get('/admin/groups')->assertSee('<strong class="username username--teal">Supporters</strong>', false);
        $admin->get("/admin/groups/{$group}/edit")->assertSee('<input type="radio" name="style" value="teal" checked>', false);

        // Members whose main group it is are shown in its colour.
        $mira = $this->memberClient('Mira');
        static::$db->update('users', ['primary_group_id' => $group], ['id' => $this->userId('Mira')]);
        $thread = $this->startThread($mira, 'Colourful names', 'Shown in teal.');
        $page = $this->newClient()->get("/threads/{$thread}/colourful-names")->assertOk();
        $page->assertSee('username username--teal', false);
        self::assertStringNotContainsString('staff-badge', $page->body(), 'Only staff groups have a badge.');

        // A staff group's badge takes the colour on as well.
        $admin->post("/admin/groups/{$group}/edit", ['title' => 'Supporters', 'style' => 'rose', 'is_staff' => '1'])->assertRedirect('/admin/groups');
        $this->pass();
        $this->newClient()->get("/threads/{$thread}/colourful-names")->assertOk()
            ->assertSee('username username--rose', false)
            ->assertSee('staff-badge staff-badge--rose', false);
        $admin->get('/admin/log')->assertOk()->assertSee('Teal')->assertSee('Rose');

        // Colours outside the palette are not taken.
        $admin->post("/admin/groups/{$group}/edit", ['title' => 'Supporters', 'style' => 'gold'])->assertRedirect("/admin/groups/{$group}/edit");
        self::assertSame('rose', $this->scalar('SELECT style FROM user_groups WHERE id = ?', [$group]));
    }

    public function testTheColoursHaveNamesInGerman(): void
    {
        $admin = $this->adminClient();
        static::$db->update('users', ['locale' => 'de'], ['id' => 1]);
        $admin->get('/admin/groups/4/edit')->assertOk()
            ->assertSee('Farbe der Namen')
            ->assertSee('<span class="username username--moderator">Ozeanblau</span>', false)
            ->assertSee('<span class="username username--teal">Petrol</span>', false)
            ->assertSee('<input type="radio" name="style" value="moderator" checked>', false);
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
