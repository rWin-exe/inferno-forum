<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

final class BrowsingAndSecurityTest extends IntegrationTestCase
{
    public function testGuestSeesForumIndex(): void
    {
        $this->client->get('/')->assertOk()->assertSee('Test Board')->assertSee('General Discussion')->assertSee('Announcements');
    }

    public function testSecurityHeadersAreSentWithANoncedPolicy(): void
    {
        $response = $this->client->get('/')->assertOk();
        $csp = (string) $response->header('Content-Security-Policy');
        self::assertMatchesRegularExpression("/script-src 'nonce-[A-Za-z0-9_-]{24}' 'strict-dynamic'/", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringContainsString("require-trusted-types-for 'script'", $csp);
        self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
        self::assertSame('DENY', $response->header('X-Frame-Options'));
        self::assertSame('same-origin', $response->header('Cross-Origin-Opener-Policy'));
        // Every script tag carries this request's nonce; no inline style attributes anywhere.
        preg_match("/'nonce-([^']+)'/", $csp, $m);
        self::assertSame(substr_count($response->body(), '<script'), substr_count($response->body(), 'nonce="' . $m[1] . '"'));
        self::assertStringNotContainsString(' style="', $response->body());
    }

    public function testUnknownPagesReturnAThemed404(): void
    {
        $this->client->get('/threads/999999')->assertStatus(404)->assertSee('Page not found');
        $this->client->get('/nope')->assertStatus(404);
    }

    public function testTrailingSlashRedirectsToCanonicalUrl(): void
    {
        $this->client->get('/members/')->assertStatus(301)->assertRedirect('/members');
    }

    public function testGuestsAreSentToLoginForMemberPages(): void
    {
        $this->client->get('/account')->assertRedirect('/login');
        $this->client->get('/admin')->assertRedirect('/login');
    }

    public function testStateChangingRequestsRequireACsrfToken(): void
    {
        $this->client->post('/login', ['login' => 'Admin', 'password' => self::ADMIN_PASSWORD], withToken: false)->assertStatus(419);
        $this->client->post('/login', ['login' => 'Admin', 'password' => self::ADMIN_PASSWORD, '_token' => 'forged'])->assertStatus(419);
    }

    public function testCrossSiteRequestsAreRejectedViaFetchMetadata(): void
    {
        $this->client->post('/login', ['login' => 'Admin', 'password' => self::ADMIN_PASSWORD], ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(403);
    }

    public function testSessionCookieIsHttpOnlyAndSameSite(): void
    {
        $response = $this->client->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/');
        $cookie = $response->response->cookies['inferno_session'] ?? null;
        self::assertNotNull($cookie);
        self::assertTrue($cookie->httpOnly);
        self::assertSame('Lax', $cookie->sameSite->value);
        // Only the SHA-256 digest of the session token is stored.
        self::assertNull($this->row('SELECT id FROM sessions WHERE id = ?', [$cookie->value]));
        self::assertNotNull($this->row('SELECT id FROM sessions WHERE id = ?', [hash('sha256', $cookie->value)]));
    }

    public function testThemeSwitchWorksForGuests(): void
    {
        $this->client->post('/theme', ['theme' => 'dark'])->assertRedirect();
        $this->client->get('/')->assertSee('data-theme="dark"');
    }
}
