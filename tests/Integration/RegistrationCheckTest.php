<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Security\RegistrationCheck;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Time\Duration;

/**
 * The proof of work at registration, and the question for visitors
 * without JavaScript.
 */
final class RegistrationCheckTest extends IntegrationTestCase
{
    public function testTheFormCarriesAChallengeThatMustBeSolved(): void
    {
        $client = $this->newClient();
        $page = $client->get('/register')->assertOk()->assertSee('data-pow-bits="' . RegistrationCheck::BITS . '"');
        $fields = $this->registrationFields($page);
        $this->clock->advance(Duration::fromSeconds(10));

        $this->submit($client, 'Unsolved', ['pow' => ''] + $fields)->assertRedirect('/register');
        $this->submit($client, 'Wrong', ['pow' => (string) ((int) $fields['pow'] + 1)] + $fields)->assertRedirect('/register');
        $forged = $fields['pow_challenge'] . 'x';
        $this->submit($client, 'Forged', ['pow_challenge' => $forged, 'pow' => RegistrationCheck::solve($forged)] + $fields)->assertRedirect('/register');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM users WHERE username IN ('Unsolved', 'Wrong', 'Forged')"));
        $client->get('/register')->assertSee('The automatic check before registration did not pass.');

        $this->submit($client, 'Solved', $fields)->assertRedirect('/');
        self::assertNotNull($this->row("SELECT id FROM users WHERE username = 'Solved'"));

        // One solved form registers one account.
        $this->submit($this->newClient(), 'Again', $fields)->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Again'"));
    }

    public function testChallengesExpire(): void
    {
        $client = $this->newClient();
        $fields = $this->registrationFields($client->get('/register')->assertOk());
        $this->clock->advance(Duration::fromSeconds(2 * 3600));
        $this->submit($client, 'Late', $fields)->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Late'"));
    }

    public function testVisitorsWithoutJavaScriptAnswerTheQuestion(): void
    {
        $client = $this->newClient();
        $client->get('/register')->assertSee('<noscript>')->assertSee('Registration needs JavaScript');

        $this->settings(['registration_question' => 'What is the name of this board?', 'registration_answers' => "Test Board\nTB"]);
        $page = $client->get('/register')->assertOk()->assertSee('What is the name of this board?')->assertSee('name="check_answer"');
        $fields = ['pow' => ''] + $this->registrationFields($page);
        $this->clock->advance(Duration::fromSeconds(10));

        $this->submit($client, 'Guess', $fields + ['check_answer' => 'Another board'])->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Guess'"));
        $this->submit($client, 'Knows', $fields + ['check_answer' => '  test   BOARD '])->assertRedirect('/');
        self::assertNotNull($this->row("SELECT id FROM users WHERE username = 'Knows'"));
    }

    public function testTheCheckCanBeTurnedOff(): void
    {
        $this->settings(['registration_check' => 'off']);
        $client = $this->newClient();
        $page = $client->get('/register')->assertOk()->assertDontSee('data-pow');
        $this->clock->advance(Duration::fromSeconds(10));
        $this->submit($client, 'Plain', $this->registrationFields($page))->assertRedirect('/');
        self::assertNotNull($this->row("SELECT id FROM users WHERE username = 'Plain'"));
    }

    /**
     * @param array<string, string> $fields
     */
    private function submit(TestClient $client, string $username, array $fields): TestResponse
    {
        return $client->post('/register', [
            ...$fields,
            'username' => $username,
            'email' => strtolower($username) . '@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'website' => '',
        ], ['Referer' => 'http://localhost/register']);
    }

    /**
     * @param array<string, string|int|bool> $values
     */
    private function settings(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }
}
