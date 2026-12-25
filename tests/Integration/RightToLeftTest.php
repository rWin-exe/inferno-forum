<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\I18n\Translator;
use Inferno\Kernel\Application;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\View\Engine;
use Override;

/** Pages, e-mails and members' texts in scripts that run from right to left, tried with the made-up language ar_XB. */
final class RightToLeftTest extends ForumTestCase
{
    #[Override]
    protected function prepare(Application $app): Application
    {
        $app->container->instance(Translator::class, new Translator($app->paths->resources('lang'), $app->paths->cache(), pseudoLocales: true));
        return parent::prepare($app);
    }

    public function testPagesRunInTheDirectionOfTheirLanguage(): void
    {
        $guest = $this->newClient();
        $guest->get('/')->assertSee('<html lang="en" dir="ltr"')->assertSee('<option value="ar_XB" lang="ar-XB"');
        $guest->post('/language', ['locale' => 'ar_XB'])->assertRedirect();

        $page = $guest->get('/login')->assertOk()->assertSee('<html lang="ar-XB" dir="rtl"');
        // Scripts get the code in the form that Intl knows.
        self::assertStringContainsString('"locale":"ar-XB"', $page->body());
        // Embedded comments and the page for browsers without a connection have layouts of their own.
        $guest->get('/offline')->assertSee('dir="rtl"');

        $this->app()->container->get(Settings::class)->save([Setting::DefaultLocale->value => 'ar_XB']);
        $manifest = $this->newClient()->get('/manifest.webmanifest')->assertOk()->json();
        self::assertSame(['ar-XB', 'rtl'], [$manifest['lang'], $manifest['dir']]);
    }

    public function testMembersTextsHaveADirectionOfTheirOwn(): void
    {
        $member = $this->memberClient('Lena');
        $thread = $this->startThread($member, 'שלום לכולם (2)', "[quote=\"נועה\"]\nHello\n[/quote]\n\n- אחד\n- two\n\n```\nx = 1\n```");

        $page = $member->follow($member->get('/threads/' . $thread))->assertOk();
        $page->assertSee('<div class="post__body message-body" data-post-body dir="auto">')
            // The name above the quotation does not decide which side the quotation is on.
            ->assertSee('<blockquote class="quote" dir="auto"><div class="quote__source"><bdi>נועה</bdi></div>')
            ->assertSee('<ul dir="auto">')
            ->assertSee('<pre tabindex="0" dir="ltr"><code>x = 1');

        // Within a sentence of the other direction, a title is a unit of its own.
        $member->get('/search?q=' . rawurlencode('שלום'))->assertSee("“\u{2068}שלום\u{2069}”");
    }

    public function testEmailsBeginOnTheSideOfTheirLanguage(): void
    {
        $app = $this->app();
        $translator = $app->container->get(Translator::class);
        foreach (['en' => ['ltr', 'border-left:3px'], 'ar_XB' => ['rtl', 'border-right:3px']] as $locale => [$direction, $border]) {
            $translator->setLocale($locale);
            $html = $app->container->get(Engine::class)->render('emails/contact_reply', [
                'locale' => $locale, 'name' => 'Lena', 'reply' => 'Thank you', 'sentAt' => 1_800_000_000, 'subject' => 'Hello', 'original' => 'Hello there', 'board' => 'Inferno',
            ]);
            self::assertStringContainsString('dir="' . $direction . '"', $html);
            self::assertStringContainsString($border, $html);
        }
    }
}
