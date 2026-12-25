<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Privacy\DataExporter;
use Inferno\Profile\ProfileFieldService;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;

/**
 * Profile fields the administrators define, who sees the values, values
 * beside posts, and signatures readers can hide.
 */
final class ProfileFieldTest extends ForumTestCase
{
    public function testAdministratorsManageProfileFields(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/profile-fields')->assertOk()->assertSee('There are no profile fields yet.');
        $form = ['Referer' => 'http://localhost/admin/profile-fields/create'];

        $admin->post('/admin/profile-fields/create', ['title' => 'Favourite colour', 'field_type' => 'choice', 'choices' => 'Red', 'audience' => 'everyone'], $form)
            ->assertRedirect('/admin/profile-fields/create');
        $admin->get('/admin/profile-fields/create')->assertSee('Enter at least two options, one per line.');

        $admin->post('/admin/profile-fields/create', [
            'title' => 'Favourite colour', 'field_type' => 'choice', 'choices' => "Red\n Green \n\nRed\nBlue", 'max_length' => '500',
            'audience' => 'members', 'show_in_posts' => '1',
        ])->assertRedirect('/admin/profile-fields');
        $field = $this->row('SELECT id, choices, max_length, audience, show_in_posts, is_required FROM profile_fields') ?? [];
        self::assertSame(["Red\nGreen\nBlue", 5, 'members', 1, 0], [$field['choices'], (int) $field['max_length'], $field['audience'], (int) $field['show_in_posts'], (int) $field['is_required']]);
        $admin->get('/admin/profile-fields')->assertSee('Favourite colour')->assertSee('Choice from a list')->assertSee('Beside posts');

        $admin->post("/admin/profile-fields/{$field['id']}/edit", ['title' => 'Colour', 'field_type' => 'choice', 'choices' => "Red\nGreen", 'audience' => 'members'])
            ->assertRedirect('/admin/profile-fields');
        $this->createMember('Mira');
        static::$db->insert('user_field_values', ['user_id' => $this->userId('Mira'), 'field_id' => $field['id'], 'value' => 'Red'], idColumn: null);
        $admin->get('/admin/profile-fields')->assertSee('Delete the field “Colour” together with the values members have entered (1)?');
        $admin->post("/admin/profile-fields/{$field['id']}/delete")->assertRedirect('/admin/profile-fields');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_field_values'));

        self::assertSame(['profile_field_create', 'profile_field_update', 'profile_field_delete'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'profile_field' ORDER BY id"));
        $admin->get('/admin/log')->assertSee('Created profile field')->assertSee('Field type: Choice from a list')->assertSee('Shown to: Members')
            ->assertSee('Changed profile field')->assertSee('Deleted profile field')->assertSee('Values: 1');

        $this->memberClient('Jonas')->get('/admin/profile-fields')->assertStatus(403);
    }

    public function testMembersFillInFieldsAndTheAudienceDecidesWhoSeesThem(): void
    {
        $hometown = $this->field('Hometown', showInPosts: true);
        $discord = $this->field('Discord name', audience: 'members', showInPosts: true);
        $phone = $this->field('Phone number', audience: 'staff', required: true);
        $homepage = $this->field('Homepage', type: 'url');
        $bio = $this->field('Longer bio', type: 'textarea', maxLength: 300);
        $mira = $this->memberClient('Mira');
        $mira->get('/account')->assertOk()->assertSee('Hometown')->assertSee('Only the member and the staff can see this.');

        // Every mistake is shown at once, in the fields above and in the profile fields.
        $this->saveProfile($mira, ['website' => 'nope', "field_{$homepage}" => 'javascript:alert(1)', "field_{$hometown}" => str_repeat('x', 101)])->assertRedirect('/account');
        $mira->get('/account')->assertSee('id="website-error"')->assertSee("id=\"field_{$homepage}-error\"")->assertSee("id=\"field_{$phone}-error\"")
            ->assertSee("id=\"field_{$hometown}-error\"")->assertSee('Please enter a web address starting with http:// or https://.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_field_values'));

        $this->saveProfile($mira, [
            "field_{$hometown}" => '  Hamburg  ', "field_{$discord}" => 'mira#42', "field_{$phone}" => '+49 40 123',
            "field_{$homepage}" => 'HTTPS://Example.COM/über uns', "field_{$bio}" => "Line one\nLine <two>",
        ])->assertRedirect('/account');
        self::assertSame('https://example.com/%C3%BCber%20uns', $this->scalar('SELECT value FROM user_field_values WHERE field_id = ?', [$homepage]));
        self::assertSame('Hamburg', $this->scalar('SELECT value FROM user_field_values WHERE field_id = ?', [$hometown]));

        $about = '/members/' . $this->userId('Mira') . '/mira?tab=about';
        $this->newClient()->get($about)->assertOk()->assertSee('Hamburg')->assertSee('href="https://example.com/%C3%BCber%20uns"')->assertSee('Line one<br />')
            ->assertSee('Line &lt;two&gt;')->assertDontSee('mira#42')->assertDontSee('+49 40 123');
        $this->memberClient('Jonas')->get($about)->assertSee('mira#42')->assertSee('Members only')->assertDontSee('+49 40 123');
        $mira->get($about)->assertSee('+49 40 123')->assertSee('Staff only');
        $this->createMember('Mod', 'Member-pass-3-x', SystemGroup::Moderator->value);
        $mod = $this->newClient();
        $mod->login('Mod', 'Member-pass-3-x')->assertRedirect('/');
        $mod->get($about)->assertSee('+49 40 123');

        // Beside posts, for readers who may see the field.
        $thread = $this->startThread($mira, 'Mira introduces herself');
        $this->threadPage($this->newClient(), $thread)->assertSee('Hometown')->assertSee('Hamburg')->assertDontSee('mira#42');
        $this->threadPage($this->memberClient('Lena'), $thread)->assertSee('mira#42');
    }

    public function testValuesThatNoLongerFitTheirFieldAreNotShown(): void
    {
        $site = $this->field('Site');
        $colour = $this->field('Colour', type: 'choice', choices: "Red\nBlue");
        $mira = $this->memberClient('Mira');
        $this->saveProfile($mira, ["field_{$site}" => 'javascript:alert(1)', "field_{$colour}" => 'Blue'])->assertRedirect('/account');
        $fields = $this->app()->container->get(ProfileFieldService::class);
        $about = '/members/' . $this->userId('Mira') . '/mira?tab=about';
        $this->newClient()->get($about)->assertSee('javascript:alert(1)')->assertSee('Blue');

        // The site field becomes a web address and the option goes: neither old value turns up.
        foreach ([[$site, ['type' => 'url']], [$colour, ['choices' => "Red\nGreen"]]] as [$id, $change]) {
            $field = $fields->find($id) ?? self::fail('Missing field');
            $fields->save($field, $change + [
                'title' => $field->title, 'description' => '', 'type' => $field->type, 'choices' => implode("\n", $field->choices),
                'maxLength' => 100, 'isRequired' => false, 'audience' => 'everyone', 'showInPosts' => false, 'displayOrder' => 10,
            ]);
        }
        $this->newClient()->get($about)->assertDontSee('javascript:alert(1)')->assertDontSee('>Blue<');
        // Saving the profile asks for a proper address.
        $this->saveProfile($mira, ["field_{$site}" => 'javascript:alert(1)', "field_{$colour}" => 'Blue'])->assertRedirect('/account');
        $mira->get('/account')->assertSee('Please enter a web address starting with http:// or https://.')->assertSee('Please pick one of the options.');
    }

    public function testReadersMayHideSignatures(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->saveProfile($mira, ['signature' => 'Signed with care by Mira'])->assertRedirect('/account');
        $thread = $this->startThread($mira, 'Signed thread');
        $this->threadPage($jonas, $thread)->assertSee('Signed with care by Mira');

        $jonas->post('/account/preferences', ['theme' => 'auto', 'locale' => 'en', 'timezone' => 'UTC'])->assertRedirect('/account/preferences');
        $jonas->get('/account/preferences')->assertSee('Show signatures below posts');
        $this->threadPage($jonas, $thread)->assertDontSee('Signed with care by Mira');
        $this->threadPage($this->newClient(), $thread)->assertSee('Signed with care by Mira');
        $jonas->post('/account/preferences', ['theme' => 'auto', 'locale' => 'en', 'timezone' => 'UTC', 'show_signatures' => '1']);
        $this->threadPage($jonas, $thread)->assertSee('Signed with care by Mira');
    }

    public function testTheDataExportHoldsFieldsFollowsAndProfilePosts(): void
    {
        $hometown = $this->field('Hometown');
        $mira = $this->memberClient('Mira');
        $jonasId = $this->createMember('Jonas')->id;
        $this->saveProfile($mira, ["field_{$hometown}" => 'Hamburg']);
        $mira->post("/members/{$jonasId}/follow", ['follow' => '1']);
        $mira->post("/members/{$jonasId}/profile-posts", ['message' => 'Hello from Mira']);

        $path = $this->app()->container->get(DataExporter::class)->export($this->user($this->userId('Mira')));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        try {
            $account = json_decode((string) $zip->getFromName('account.json'), true);
            self::assertSame([['field' => 'Hometown', 'value' => 'Hamburg']], $account['profile_fields']);
            self::assertSame([true, 'members'], [$account['account']['show_signatures'], $account['account']['profile_posts_from']]);
            self::assertSame('Jonas', json_decode((string) $zip->getFromName('following.json'), true)[0]['username']);
            $posts = json_decode((string) $zip->getFromName('profile_posts.json'), true);
            self::assertSame(['Jonas', 'Hello from Mira', false], [$posts[0]['on_profile_of'], $posts[0]['message'], $posts[0]['deleted']]);
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    private function threadPage(TestClient $client, int $thread): \Inferno\Tests\Support\TestResponse
    {
        return $client->follow($client->get("/threads/{$thread}"))->assertOk();
    }

    /**
     * @param array<string, string> $values
     */
    private function saveProfile(TestClient $client, array $values): \Inferno\Tests\Support\TestResponse
    {
        return $client->post('/account', $values, ['Referer' => 'http://localhost/account']);
    }

    private function field(string $title, string $type = 'text', string $audience = 'everyone', bool $showInPosts = false, bool $required = false, int $maxLength = 100, string $choices = ''): int
    {
        return $this->app()->container->get(ProfileFieldService::class)->save(null, [
            'title' => $title, 'description' => '', 'type' => $type, 'choices' => $choices, 'maxLength' => $maxLength,
            'isRequired' => $required, 'audience' => $audience, 'showInPosts' => $showInPosts, 'displayOrder' => 10,
        ]);
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
