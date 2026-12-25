<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

final class PhraseOverridesTest extends ForumTestCase
{
    public function testAdministratorsChangeATextInOneLanguage(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/phrases?q=common.whats_new')->assertOk()->assertSee('common.whats_new')->assertSee('What’s new');
        $admin->post('/admin/phrases/edit', ['locale' => 'en', 'key' => 'common.whats_new', 'text' => 'Latest'])
            ->assertRedirect('/admin/phrases/edit?locale=en&key=common.whats_new');

        $guest = $this->newClient();
        $guest->get('/')->assertOk()->assertSee('Latest')->assertDontSee('What’s new');
        // Another language keeps its own text.
        $mira = $this->memberClient('Mira');
        static::$db->execute("UPDATE users SET locale = 'de' WHERE username = 'Mira'");
        $mira->get('/')->assertOk()->assertSee('Neues')->assertDontSee('Latest');

        $admin->get('/admin/phrases?filter=changed')->assertOk()->assertSee('common.whats_new')->assertSee('Latest');
        $admin->get('/admin/phrases/edit?locale=en&key=common.whats_new')->assertOk()->assertSee('What’s new')->assertSee('Back to the original');

        $admin->post('/admin/phrases/reset', ['locale' => 'en', 'key' => 'common.whats_new'])->assertRedirect();
        $this->newClient()->get('/')->assertOk()->assertSee('What’s new')->assertDontSee('Latest');
        self::assertSame(['phrase_update', 'phrase_reset'], array_map(strval(...), static::$db->column("SELECT action FROM admin_log WHERE action LIKE 'phrase_%' ORDER BY id")));
    }

    public function testATextMustStayAValidMessageWithTheOriginalsPlaceholders(): void
    {
        $admin = $this->adminClient();
        $edit = '/admin/phrases/edit?locale=en&key=contact.privacy';
        $back = ['Referer' => 'http://localhost' . $edit];
        // A placeholder the original does not have.
        $admin->follow($admin->post('/admin/phrases/edit', ['locale' => 'en', 'key' => 'contact.privacy', 'text' => 'Kept for {days} days by {owner}.'], $back))
            ->assertSee('The original has no {owner}.');
        // Braces that do not close.
        $admin->follow($admin->post('/admin/phrases/edit', ['locale' => 'en', 'key' => 'contact.privacy', 'text' => 'Kept {days, plural, one {a day} other {# days}.'], $back))
            ->assertSee('The braces do not form a valid message.');
        // Well-formed, but the same placeholder as a number and as text cannot be filled in.
        $admin->follow($admin->post('/admin/phrases/edit', ['locale' => 'en', 'key' => 'contact.privacy', 'text' => 'Kept {days, plural, one {a day} other {{days} days}}.'], $back))
            ->assertSee('a plural form writes its number as #.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM phrase_overrides'));

        // Words inside the plural forms are not placeholders.
        $admin->post('/admin/phrases/edit', ['locale' => 'en', 'key' => 'contact.privacy', 'text' => 'We delete it {days, plural, one {one day} other {# days}} later.'], $back)->assertRedirect($edit);
        $this->settings(['contact_retention_days' => 1]);
        $this->newClient()->get('/contact')->assertOk()->assertSee('We delete it one day later.');

        // Saving the original text again is the same as going back to it.
        $original = $this->app()->container->get(\Inferno\I18n\Translator::class)->defaults('en')['contact.privacy'];
        $admin->post('/admin/phrases/edit', ['locale' => 'en', 'key' => 'contact.privacy', 'text' => $original], $back)->assertRedirect($edit);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM phrase_overrides'));
    }

    public function testTextsWhoseOriginalChangedAreMarked(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/phrases/edit', ['locale' => 'de', 'key' => 'common.forums', 'text' => 'Bretter'])->assertRedirect();
        $admin->get('/admin/phrases?locale=de&filter=outdated')->assertOk()->assertSee('No original changed since its text was changed.');
        // As after an update that reworded the original.
        static::$db->execute("UPDATE phrase_overrides SET original_hash = 'something-else'");
        $admin->get('/admin/phrases?locale=de&filter=outdated')->assertOk()->assertSee('common.forums')->assertSee('Bretter');
        $admin->get('/admin/phrases/edit?locale=de&key=common.forums')->assertOk()->assertSee('The original text has changed since');
    }

    public function testEmailsUseTheChangedTexts(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/phrases/edit', ['locale' => 'en', 'key' => 'emails.contact_reply_subject', 'text' => 'Answer to “{subject}”'])->assertRedirect();
        $this->createMember('Jonas', 'Member-pass-5-x');
        $jonas = $this->newClient();
        $jonas->login('Jonas', 'Member-pass-5-x');
        $form = $jonas->get('/contact')->assertOk();
        preg_match('/name="_form" value="([^"]+)"/', $form->body(), $token);
        $this->clock->advance(\Time\Duration::fromSeconds(10));
        $jonas->post('/contact', ['subject' => 'Help', 'message' => 'Please.', '_form' => $token[1] ?? ''])->assertRedirect('/contact');
        $id = (int) $this->scalar('SELECT MAX(id) FROM contact_messages');
        $admin->post("/mod/contact/{$id}/reply", ['reply' => 'Sure.'])->assertRedirect();
        $mails = array_values(array_filter($this->mail->messages, static fn (\Inferno\Mail\Message $m): bool => $m->to === 'jonas@example.test'));
        self::assertSame('Answer to “Help”', $mails[0]->subject ?? null);
    }

    public function testOnlyAdministratorsWithSettingsChangeTexts(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->get('/admin/phrases')->assertStatus(403);
        $mira->post('/admin/phrases/edit', ['locale' => 'en', 'key' => 'common.forums', 'text' => 'Mine'])->assertStatus(403);
        $this->adminClient()->get('/admin/phrases/edit?locale=en&key=no.such.phrase')->assertStatus(404);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM phrase_overrides'));
    }

    /**
     * @param array<string, scalar> $values
     */
    private function settings(array $values): void
    {
        $this->app()->container->get(\Inferno\Settings\Settings::class)->save($values);
    }
}
