<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\DataExporter;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;
use Time\Duration;

/**
 * Birthdays members choose to share: on the profile, and on the forum index
 * on the day, in each viewer's own time zone.
 */
final class BirthdaysTest extends ForumTestCase
{
    public function testAMemberSharesTheirBirthday(): void
    {
        $this->clock->set(gmmktime(12, 0, 0, 3, 14, 2027));
        $mira = $this->memberClient('Mira');
        $this->saveProfile($mira, ['birth_day' => '14', 'birth_month' => '3', 'birth_year' => '1990'])->assertRedirect('/account');
        $miraId = $this->userId('Mira');
        self::assertSame(
            ['birth_day' => 14, 'birth_month' => 3, 'birth_year' => 1990],
            array_map(intval(...), $this->row('SELECT birth_day, birth_month, birth_year FROM users WHERE id = ?', [$miraId])),
        );

        $guest = $this->newClient();
        $profile = $guest->follow($guest->get("/members/{$miraId}"))->assertOk()->body();
        self::assertStringContainsString('Birthday: March 14', self::birthdayLine($profile));
        self::assertStringContainsString('37 years old', self::birthdayLine($profile));
        $index = self::birthdays($guest->get('/')->assertOk());
        self::assertStringContainsString('>Mira<', $index);
        self::assertStringContainsString('turns 37', $index);

        // Without the year, the day is shown but not the age.
        $jonas = $this->memberClient('Jonas');
        $this->saveProfile($jonas, ['birth_day' => '14', 'birth_month' => '3'])->assertRedirect('/account');
        $jonasId = $this->userId('Jonas');
        $line = self::birthdayLine($guest->follow($guest->get("/members/{$jonasId}"))->body());
        self::assertStringContainsString('Birthday: March 14', $line);
        self::assertStringNotContainsString('years old', $line);
        $index = self::birthdays($guest->get('/'));
        self::assertStringContainsString('>Jonas<', $index);
        self::assertSame(1, substr_count($index, 'turns'), 'only Mira gave her year');

        // In German, the date reads the German way.
        $this->execute("UPDATE users SET locale = 'de' WHERE id = ?", [$jonasId]);
        self::assertStringContainsString('Geburtstag: 14. März', self::birthdayLine($jonas->follow($jonas->get("/members/{$miraId}"))->body()));

        // The day after, the index no longer lists them; the profile still shows the date.
        $this->clock->advance(Duration::fromHours(24));
        self::assertSame('', self::birthdays($guest->get('/')));
        self::assertStringContainsString('March 14', self::birthdayLine($guest->follow($guest->get("/members/{$miraId}"))->body()));

        // Day and month left empty remove the birthday.
        $this->clock->set(gmmktime(12, 0, 0, 3, 14, 2028));
        self::assertStringContainsString('turns 38', self::birthdays($guest->get('/')));
        // A year on, the session has long expired.
        $mira = $this->newClient();
        $mira->login('Mira', 'Member-pass-4-x')->assertRedirect('/');
        $this->saveProfile($mira, ['birth_day' => '', 'birth_month' => '', 'birth_year' => ''])->assertRedirect('/account');
        self::assertSame(0, (int) $this->scalar('SELECT birth_year FROM users WHERE id = ?', [$miraId]));
        $index = self::birthdays($guest->get('/'));
        self::assertStringNotContainsString('>Mira<', $index, 'the cached list is cleared');
        self::assertStringContainsString('>Jonas<', $index);
        self::assertSame('', self::birthdayLine($guest->follow($guest->get("/members/{$miraId}"))->body()));
    }

    public function testMistakesAreExplainedAndNothingIsSaved(): void
    {
        $this->clock->set(gmmktime(12, 0, 0, 3, 14, 2027));
        $mira = $this->memberClient('Mira');
        $cases = [
            [['birth_day' => '31', 'birth_month' => '4'], 'This date does not exist.'],
            [['birth_day' => '29', 'birth_month' => '2', 'birth_year' => '2027'], 'This date does not exist.'],
            [['birth_day' => '14', 'birth_month' => ''], 'Choose both the day and the month.'],
            [['birth_day' => '', 'birth_month' => '', 'birth_year' => '1990'], 'Choose both the day and the month.'],
            [['birth_day' => '40', 'birth_month' => '1'], 'This date does not exist.'],
            [['birth_day' => 'x', 'birth_month' => '1'], 'Choose both the day and the month.'],
            [['birth_day' => '1', 'birth_month' => '1', 'birth_year' => '90'], 'Enter the year with four digits'],
            [['birth_day' => '15', 'birth_month' => '3', 'birth_year' => '2027'], 'Enter the year with four digits'],
            [['birth_day' => '1', 'birth_month' => '1', 'birth_year' => '1900'], 'Enter the year with four digits'],
        ];
        foreach ($cases as [$input, $message]) {
            $this->saveProfile($mira, ['location' => 'Hamburg', ...$input])->assertRedirect('/account');
            $page = $mira->get('/account')->assertOk();
            $page->assertSee($message);
            $page->assertSee('aria-invalid="true"');
            self::assertSame('', (string) $this->scalar('SELECT location FROM users WHERE id = ?', [$this->userId('Mira')]), json_encode($input) . ' saved nothing');
        }
        self::assertSame(0, (int) $this->scalar('SELECT birth_day FROM users WHERE id = ?', [$this->userId('Mira')]));

        // Born today, or on 29 February of a leap year, is fine; so is 29 February without a year.
        foreach ([['14', '3', '2027'], ['29', '2', '2000'], ['29', '2', '']] as [$day, $month, $year]) {
            $this->saveProfile($mira, ['birth_day' => $day, 'birth_month' => $month, 'birth_year' => $year])->assertRedirect('/account');
            $mira->get('/account')->assertOk()->assertDontSee('aria-invalid="true"');
            self::assertSame((int) $day, (int) $this->scalar('SELECT birth_day FROM users WHERE id = ?', [$this->userId('Mira')]));
        }
    }

    public function testTodayIsTheViewersDay(): void
    {
        $mira = $this->memberClient('Mira');
        $this->saveProfile($mira, ['birth_day' => '14', 'birth_month' => '3', 'birth_year' => '1990'])->assertRedirect('/account');
        // Noon on 13 March in London is already 14 March on Kiritimati (UTC+14).
        $this->clock->set(gmmktime(12, 0, 0, 3, 13, 2027));
        $jonas = $this->memberClient('Jonas');
        $this->execute("UPDATE users SET timezone = 'Pacific/Kiritimati' WHERE username = 'Jonas'");
        self::assertStringContainsString('>Mira<', self::birthdays($jonas->get('/')->assertOk()));
        self::assertStringContainsString('turns 37', self::birthdays($jonas->get('/')));
        self::assertSame('', self::birthdays($this->newClient()->get('/')), 'still 13 March for guests (UTC)');
        // Her age on the profile follows the viewer's day as well.
        $miraId = $this->userId('Mira');
        self::assertStringContainsString('37 years old', self::birthdayLine($jonas->follow($jonas->get("/members/{$miraId}"))->body()));
        $guest = $this->newClient();
        self::assertStringContainsString('36 years old', self::birthdayLine($guest->follow($guest->get("/members/{$miraId}"))->body()));
    }

    public function testLeapDayBirthdaysAreCelebratedOnTheTwentyEighthOtherwise(): void
    {
        $mira = $this->memberClient('Mira');
        $this->saveProfile($mira, ['birth_day' => '29', 'birth_month' => '2', 'birth_year' => '2000'])->assertRedirect('/account');
        $guest = $this->newClient();

        $this->clock->set(gmmktime(12, 0, 0, 2, 28, 2027));
        self::assertStringContainsString('turns 27', self::birthdays($guest->get('/')));
        $this->clock->set(gmmktime(12, 0, 0, 2, 28, 2028));
        self::assertSame('', self::birthdays($guest->get('/')), 'a leap year has the day itself');
        $this->clock->set(gmmktime(12, 0, 0, 2, 29, 2028));
        self::assertStringContainsString('turns 28', self::birthdays($guest->get('/')));
        $this->clock->set(gmmktime(12, 0, 0, 3, 1, 2027));
        self::assertSame('', self::birthdays($guest->get('/')));
    }

    public function testTheListLeavesOutBannedMembersAndSummarisesCrowds(): void
    {
        $this->clock->set(gmmktime(12, 0, 0, 6, 1, 2027));
        for ($i = 1; $i <= 23; $i++) {
            $member = $this->createMember(sprintf('Reader %02d', $i));
            $this->execute('UPDATE users SET birth_day = 1, birth_month = 6 WHERE id = ?', [$member->id]);
        }
        $this->execute("UPDATE users SET is_banned = 1 WHERE username = 'Reader 23'");
        $list = self::birthdays($this->newClient()->get('/'));
        self::assertSame(20, substr_count($list, 'data-user-card'), $list);
        self::assertStringContainsString('>Reader 01<', $list, 'by name');
        self::assertStringNotContainsString('Reader 21', $list);
        self::assertStringContainsString('and 2 more members', $list, 'the banned member is not counted');

        // Without permission to view profiles, the list is not shown.
        $permissions = $this->app()->container->get(PermissionService::class);
        $entries = [];
        foreach (static::$db->select('SELECT permission, value FROM permission_entries WHERE group_id = ? AND node_id = 0', [SystemGroup::Guest->value]) as $row) {
            $entries[(string) $row['permission']] = PermissionValue::from((int) $row['value']);
        }
        self::assertArrayHasKey('general.view_profiles', $entries);
        unset($entries['general.view_profiles']);
        $permissions->saveEntries(SystemGroup::Guest->value, 0, $entries);
        self::assertSame('', self::birthdays($this->newClient()->get('/')->assertOk()));
    }

    public function testTheBirthdayIsPartOfTheDataExport(): void
    {
        $this->clock->set(gmmktime(12, 0, 0, 3, 14, 2027));
        $mira = $this->memberClient('Mira');
        $this->saveProfile($mira, ['birth_day' => '9', 'birth_month' => '11'])->assertRedirect('/account');
        self::assertSame('--11-09', $this->exportedBirthday('Mira'));
        $this->saveProfile($mira, ['birth_day' => '9', 'birth_month' => '11', 'birth_year' => '1984'])->assertRedirect('/account');
        self::assertSame('1984-11-09', $this->exportedBirthday('Mira'));
        $this->saveProfile($mira, ['birth_day' => '', 'birth_month' => ''])->assertRedirect('/account');
        self::assertNull($this->exportedBirthday('Mira'));
    }

    /**
     * @param array<string, string> $values
     */
    private function saveProfile(TestClient $client, array $values): TestResponse
    {
        $this->pass();
        return $client->post('/account', $values, ['Referer' => 'http://localhost/account']);
    }

    private function exportedBirthday(string $name): ?string
    {
        $path = $this->app()->container->get(DataExporter::class)->export($this->user($this->userId($name)));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        try {
            $account = json_decode((string) $zip->getFromName('account.json'), true);
            self::assertArrayHasKey('birthday', $account['account']);
            return $account['account']['birthday'];
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    /**
     * @param list<mixed> $params
     */
    private function execute(string $sql, array $params = []): void
    {
        static::$db->execute($sql, $params);
    }

    private static function birthdays(TestResponse $response): string
    {
        return preg_match('~<section class="card widget" data-birthdays>.*?</section>~s', $response->body(), $m) === 1 ? $m[0] : '';
    }

    private static function birthdayLine(string $html): string
    {
        return preg_match('~<span data-birthday>.*?</span>~s', $html, $m) === 1 ? html_entity_decode(strip_tags($m[0])) : '';
    }
}
