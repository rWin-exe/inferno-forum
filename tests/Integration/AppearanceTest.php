<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Appearance\SurfacePalette;
use Inferno\Appearance\SurfaceTone;
use Inferno\Appearance\Theme;
use Inferno\Http\UploadedFile;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * The Appearance page: colours and shapes, the colour scheme for visitors,
 * logos, the site icon and custom CSS, the files they become, and who may
 * change what.
 */
final class AppearanceTest extends ForumTestCase
{
    private const string DIRECTORY = __DIR__ . '/../../public/data/appearance';

    /** @var list<string> */
    private array $existing = [];
    /** @var list<string> */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->existing = $this->files();
    }

    protected function tearDown(): void
    {
        // Only what this test created: the directory is shared with a running development board.
        foreach (array_diff($this->files(), $this->existing) as $file) {
            @unlink(self::DIRECTORY . '/' . $file);
        }
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    public function testAThemeBecomesOneStylesheetOnEveryPage(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/appearance')->assertOk()->assertSee('Accent colour')->assertSee('Background tone')->assertSee('Corners')
            ->assertSee('Button text on the accent colour, light theme')->assertSee('Muted text on the page and cards, dark theme');
        $admin->post('/admin/appearance/theme', ['accent' => 'custom', 'accent_colour' => '#7A3FE0', 'tone' => 'cool', 'corners' => 'round', 'default_theme' => 'dark'])
            ->assertRedirect('/admin/appearance#theme');

        self::assertSame('#7a3fe0', json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'accent_colour'")));
        self::assertSame('cool', json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_tone'")));
        self::assertSame('round', json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_corners'")));
        $file = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_theme_file'"));
        self::assertMatchesRegularExpression('/^theme-[0-9a-f]{16}\.css$/', $file);
        $css = (string) file_get_contents(self::DIRECTORY . '/' . $file);
        self::assertStringContainsString('accent #7a3fe0', $css);
        self::assertStringContainsString('--accent: light-dark(oklch(', $css);
        self::assertStringContainsString('--surface: light-dark(oklch(', $css);
        self::assertStringContainsString('--radius-m: 15px;', $css);

        // Guests get the stylesheet, the dark scheme and browser colours to match.
        $colours = SurfacePalette::browserColours(SurfaceTone::Cool, Theme::surfaceHue('#7a3fe0'));
        $this->newClient()->get('/')->assertSee('<link rel="stylesheet" href="http://localhost/data/appearance/' . $file . '">')
            ->assertSee('data-theme="dark"')
            ->assertSee('<meta name="theme-color" content="' . $colours['light'] . '" media="not all" data-theme-color="light">')
            ->assertSee('<meta name="theme-color" content="' . $colours['dark'] . '" media="all" data-theme-color="dark">');
        $admin->get('/admin/settings')->assertOk()->assertDontSee('accent_colour')->assertDontSee('Default colour theme');
        $admin->get('/admin/appearance')->assertOk()->assertSee('<input type="radio" name="accent" value="custom" checked>')
            ->assertSee('value="#7a3fe0"');

        // A ready-made colour is chosen as itself.
        $admin->post('/admin/appearance/theme', ['accent' => '#2f6fdb', 'accent_colour' => '#7a3fe0', 'tone' => 'cool', 'corners' => 'round', 'default_theme' => 'dark'])->assertRedirect();
        self::assertSame('#2f6fdb', json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'accent_colour'")));
        $admin->get('/admin/appearance')->assertSee('<input type="radio" name="accent" value="#2f6fdb" checked>');
        $file = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_theme_file'"));

        // Back to the built-in look: the file goes, and so does the link.
        $admin->post('/admin/appearance/theme', ['accent' => 'default', 'accent_colour' => '#2f6fdb', 'tone' => 'warm', 'corners' => 'standard', 'default_theme' => 'auto'])->assertRedirect();
        self::assertSame('', json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'accent_colour'")));
        self::assertFileDoesNotExist(self::DIRECTORY . '/' . $file);
        $this->newClient()->get('/')->assertDontSee('/data/appearance/theme-')->assertSee('data-theme="auto"')
            ->assertSee('<meta name="theme-color" content="#faf8f5" media="(prefers-color-scheme: light)" data-theme-color="light">');
        self::assertSame(['appearance_theme', 'appearance_theme', 'appearance_theme'], static::$db->column("SELECT action FROM admin_log WHERE action LIKE 'appearance%'"));
        $admin->get('/admin/log')->assertOk()->assertSee('Changed the colours and shapes')->assertSee('Background tone')->assertSee('Cool')
            ->assertSee('Accent colour')->assertSee('#7a3fe0');
    }

    public function testChoicesThatDoNotExistChangeNothing(): void
    {
        $admin = $this->adminClient();
        foreach ([['tone' => 'purple'], ['corners' => 'pointy'], ['default_theme' => 'sepia'], ['accent' => 'custom', 'accent_colour' => 'red; }'], ['accent' => '#123456'], ['accent' => 'custom', 'accent_colour' => '']] as $wrong) {
            $admin->post('/admin/appearance/theme', $wrong + ['accent' => 'default'], ['Referer' => 'http://localhost/admin/appearance'])->assertRedirect('/admin/appearance');
        }
        $admin->get('/admin/appearance')->assertSee('Enter the colour as #rrggbb or #rgb');
        self::assertNull($this->scalar("SELECT value FROM options WHERE name IN ('appearance_tone', 'appearance_corners', 'accent_colour')"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'appearance_theme'"));
    }

    public function testMembersWhoNeverChoseFollowTheBoardsScheme(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/appearance/theme', ['accent' => 'default', 'tone' => 'warm', 'corners' => 'standard', 'default_theme' => 'dark'])->assertRedirect();

        $member = $this->memberClient('Mira');
        $member->get('/')->assertSee('data-theme="dark"');
        $member->get('/account/preferences')->assertOk()->assertSee('<option value="board" selected>As the board is set</option>');
        // "System" is a choice of its own, kept when the board's default changes.
        $member->post('/theme', ['theme' => 'auto'])->assertRedirect();
        $member->get('/')->assertSee('data-theme="auto"');
        self::assertSame('system', $this->scalar("SELECT theme FROM users WHERE username = 'Mira'"));
        $member->get('/account/preferences')->assertSee('<option value="auto" selected>System</option>');
        $member->post('/account/preferences', ['theme' => 'board', 'locale' => 'en', 'timezone' => 'UTC'])->assertRedirect('/account/preferences');
        $member->get('/')->assertSee('data-theme="dark"');

        $guest = $this->newClient();
        $guest->get('/')->assertSee('data-theme="dark"');
        $guest->post('/theme', ['theme' => 'light'])->assertRedirect();
        $guest->get('/')->assertSee('data-theme="light"')->assertSee('media="all" data-theme-color="light"');
    }

    public function testThePreviewReportsReadableContrast(): void
    {
        $admin = $this->adminClient();
        $preview = $admin->get('/admin/appearance/preview?accent=custom&accent_colour=%23ffd60a&tone=tinted&corners=sharp', ['Accept' => 'application/json'])->assertOk()->json();
        $hue = (string) Theme::surfaceHue('#ffd60a');
        self::assertStringContainsString(' ' . $hue . ')', $preview['tokens']['--bg']);
        // A yellow keeps its colour on buttons; only its links are darkened in the light theme, and the preview says so.
        self::assertSame(['Light theme: links and accent text use ' . Theme::of('#ffd60a', SurfaceTone::Tinted)->accent->colours['--accent-text']['light']->hex() . ', so that they stay readable on the page.'], $preview['notes']);
        self::assertSame('4px', $preview['tokens']['--radius-m']);
        self::assertCount(8, $preview['checks']);
        foreach ($preview['checks'] as $check) {
            self::assertGreaterThanOrEqual(4.5, $check['ratio'], $check['label']);
        }
        $builtIn = $admin->get('/admin/appearance/preview?accent=default', ['Accept' => 'application/json'])->json();
        self::assertSame([], $builtIn['notes']);
        self::assertSame('light-dark(oklch(0.565 0.2 38), oklch(0.72 0.17 48))', $builtIn['tokens']['--accent']);
        self::assertSame('10px', $builtIn['tokens']['--radius-m']);
        $this->memberClient('Mira')->get('/admin/appearance/preview?accent=default')->assertStatus(403);
    }

    public function testALogoIsReencodedAndReplacesTheBoardName(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/appearance/logo', [], [], ['logo' => $this->upload('logo.png', $this->png(400, 100))])->assertRedirect('/admin/appearance#logo');
        $logo = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_logo'"));
        self::assertMatchesRegularExpression('/^logo-[0-9a-f]{16}-320x80\.webp$/', $logo);
        self::assertSame('image/webp', mime_content_type(self::DIRECTORY . '/' . $logo));
        $this->newClient()->get('/')->assertSee('<img class="brand__logo" src="http://localhost/data/appearance/' . $logo . '" width="160" height="40" alt="Test Board">')
            ->assertDontSee('class="brand__name"');

        $admin->post('/admin/appearance/logo', [], ['Referer' => 'http://localhost/admin/appearance'], ['logo' => $this->upload('logo.png', '<svg onload="alert(1)"/>')])
            ->assertRedirect('/admin/appearance');
        self::assertSame($logo, (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_logo'")), 'A bad file changes nothing.');

        $admin->post('/admin/appearance/logo', ['remove' => '1'])->assertRedirect();
        self::assertFileDoesNotExist(self::DIRECTORY . '/' . $logo);
        $this->newClient()->get('/')->assertSee('class="brand__mark"')->assertDontSee('brand__logo');
    }

    public function testTheDarkSchemeCanHaveALogoOfItsOwnAndTheNameCanStay(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/appearance')->assertDontSee('Logo for the dark scheme');
        $admin->post('/admin/appearance/logo', [], [], ['logo' => $this->upload('logo.png', $this->png(400, 100))])->assertRedirect();
        $admin->get('/admin/appearance')->assertSee('Logo for the dark scheme');
        $admin->post('/admin/appearance/logo', ['variant' => 'dark'], [], ['logo' => $this->upload('dark.png', $this->png(200, 100, [240, 240, 240]))])->assertRedirect('/admin/appearance#logo');
        $logo = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_logo'"));
        $dark = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_logo_dark'"));
        self::assertMatchesRegularExpression('/^logo-[0-9a-f]{16}-160x80\.webp$/', $dark);
        $this->newClient()->get('/')
            ->assertSee('<img class="brand__logo brand__logo--light" src="http://localhost/data/appearance/' . $logo . '"')
            ->assertSee('<img class="brand__logo brand__logo--dark" src="http://localhost/data/appearance/' . $dark . '" width="80" height="40" alt="Test Board">');

        // With the name beside it, the logo itself needs no text alternative.
        $admin->post('/admin/appearance/logo-title', ['with_title' => '1'])->assertRedirect('/admin/appearance#logo');
        $this->newClient()->get('/')->assertSee('width="80" height="40" alt="">')->assertSee('<span class="brand__name" dir="auto">Test Board</span>');

        // Without the main logo, the dark one has no place either.
        $admin->post('/admin/appearance/logo', ['remove' => '1'])->assertRedirect();
        self::assertFileDoesNotExist(self::DIRECTORY . '/' . $logo);
        self::assertFileDoesNotExist(self::DIRECTORY . '/' . $dark);
        self::assertSame('', json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_logo_dark'")));
        self::assertSame(['logo' => 'uploaded'], json_decode((string) $this->scalar("SELECT details FROM admin_log WHERE action = 'appearance_logo' ORDER BY id LIMIT 1"), true));
        $admin->get('/admin/log')->assertSee('Logo for the dark scheme: Uploaded');
    }

    public function testASiteIconBecomesEveryIconAndAppIcon(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/appearance/icon', [], ['Referer' => 'http://localhost/admin/appearance'], ['icon' => $this->upload('small.png', $this->png(120, 120))])->assertRedirect('/admin/appearance');
        $admin->get('/admin/appearance')->assertSee('The icon has to be at least 192 pixels wide or high.');
        self::assertSame('', (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_icon'")));

        $admin->post('/admin/appearance/icon', [], [], ['icon' => $this->upload('icon.png', $this->png(300, 200))])->assertRedirect('/admin/appearance#icon');
        $icon = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_icon'"));
        self::assertMatchesRegularExpression('/^icon-[0-9a-f]{16}$/', $icon);
        foreach (['32' => 32, '180' => 180, '192' => 192, '512' => 512, 'maskable' => 512] as $name => $side) {
            $size = getimagesize(self::DIRECTORY . "/{$icon}-{$name}.png");
            self::assertSame([$side, $side, IMAGETYPE_PNG], [$size[0] ?? 0, $size[1] ?? 0, $size[2] ?? 0], (string) $name);
        }
        $base = 'http://localhost/data/appearance/' . $icon;
        $this->newClient()->get('/')->assertSee('<link rel="icon" href="' . $base . '-32.png" sizes="32x32" type="image/png">')
            ->assertSee('<link rel="apple-touch-icon" href="' . $base . '-180.png">')->assertDontSee('favicon.svg');
        $this->newClient()->get('/login')->assertSee('<img class="auth-card__icon" src="' . $base . '-192.png"');
        $manifest = $this->newClient()->get('/manifest.webmanifest')->assertOk()->json();
        self::assertSame([$base . '-192.png', $base . '-512.png', $base . '-maskable.png'], array_column($manifest['icons'], 'src'));
        self::assertSame('maskable', $manifest['icons'][2]['purpose']);

        $admin->post('/admin/appearance/icon', ['remove' => '1'])->assertRedirect();
        self::assertFileDoesNotExist(self::DIRECTORY . "/{$icon}-32.png");
        $this->newClient()->get('/')->assertSee('favicon.svg');
        self::assertSame(['appearance_icon', 'appearance_icon'], static::$db->column("SELECT action FROM admin_log WHERE action LIKE 'appearance%' ORDER BY id"));
    }

    public function testResetBringsBackTheBuiltInLookButKeepsCustomCss(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/appearance/theme', ['accent' => 'custom', 'accent_colour' => '#2f8f46', 'tone' => 'tinted', 'corners' => 'sharp', 'default_theme' => 'light'])->assertRedirect();
        self::assertSame('#2f8f46', json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'accent_colour'")));
        $admin->post('/admin/appearance/logo', [], [], ['logo' => $this->upload('logo.png', $this->png(400, 100))])->assertRedirect();
        $admin->post('/admin/appearance/icon', [], [], ['icon' => $this->upload('icon.png', $this->png(256, 256))])->assertRedirect();
        $admin->post('/admin/appearance/css', ['custom_css' => '.reset-test { color: red; }'])->assertRedirect();
        $before = $this->files();

        $admin->post('/admin/appearance/reset')->assertRedirect('/admin/appearance');
        $left = array_values(array_diff($this->files(), $this->existing));
        self::assertCount(1, $left, 'Only the custom stylesheet stays: ' . implode(', ', $left));
        self::assertStringStartsWith('custom-', $left[0]);
        self::assertGreaterThan(1, count(array_diff($before, $this->files())));
        $this->newClient()->get('/')->assertSee('data-theme="auto"')->assertSee('class="brand__mark"')->assertSee('favicon.svg')
            ->assertDontSee('/data/appearance/theme-')->assertSee('/data/appearance/' . $left[0]);
        self::assertSame('', json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'accent_colour'")));
        self::assertSame('appearance_reset', $this->scalar("SELECT action FROM admin_log ORDER BY id DESC LIMIT 1"));
    }

    public function testCustomCssIsForFullAdministratorsAndStaysOutOfTheAdminCp(): void
    {
        $admin = $this->adminClient();
        $css = "/* appearance test */\n.thread-row { --radius-m: 3px; }";
        $admin->post('/admin/appearance/css', ['custom_css' => $css])->assertRedirect('/admin/appearance#css');
        $file = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_custom_file'"));
        self::assertStringContainsString($css, (string) file_get_contents(self::DIRECTORY . '/' . $file));
        $this->newClient()->get('/')->assertSee('/data/appearance/' . $file);
        $admin->get('/admin/appearance')->assertOk()->assertDontSee('/data/appearance/' . $file)->assertSee('.thread-row { --radius-m: 3px; }');

        $admin->post('/admin/appearance/css', ['custom_css' => str_repeat('a', 50_001)], ['Referer' => 'http://localhost/admin/appearance'])->assertRedirect('/admin/appearance');
        $admin->get('/admin/appearance')->assertSee('Custom CSS can have at most 50,000 characters.');

        // A delegated administrator with "settings" rights only: colours and logo yes, CSS no.
        $helper = $this->createMember('Helper', 'Member-pass-6-x');
        $group = static::$db->insert('user_groups', ['title' => 'Settings helpers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => true, 'created_at' => $this->clock->timestamp()]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.settings' => PermissionValue::Allow]);
        $this->app()->container->get(UserRepository::class)->setGroups($helper->id, SystemGroup::Registered->value, [$group]);
        $permissions->rebuildAll();
        $client = $this->newClient();
        $client->login('Helper', 'Member-pass-6-x');
        $client->get('/admin/appearance')->assertOk()->assertSee('Only members of the Administrators group can change custom CSS');
        $client->post('/admin/appearance/css', ['custom_css' => 'body { display: none; }'])->assertStatus(403);
        $client->post('/admin/appearance/theme', ['accent' => 'custom', 'accent_colour' => '#123456'])->assertRedirect('/admin/appearance#theme');
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_values(array_diff(scandir(self::DIRECTORY) ?: [], ['.', '..', '.gitkeep']));
    }

    private function upload(string $name, string $contents): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($path, $contents);
        $this->temporary[] = $path;
        return new UploadedFile($path, $name, strlen($contents), UPLOAD_ERR_OK);
    }

    /** @param array{int, int, int} $colour */
    private function png(int $width, int $height, array $colour = [30, 120, 200]): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 10, 10, $width - 10, $height - 10, (int) imagecolorallocate($image, ...$colour));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }
}
