<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Database\Connection;
use Inferno\Database\Migrator;
use Inferno\Forum\ForumMode;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\PasswordPolicy;
use Inferno\User\SystemGroup;
use Inferno\User\User;
use Inferno\User\UserService;
use Inferno\User\UserState;
use Inferno\User\UsernamePolicy;
use Inferno\Validation\Validator;
use Inferno\View\Runtime;
use SensitiveParameter;

/**
 * Creates the schema and the default board configuration, then the first
 * administrator account.
 */
final readonly class Installer
{
    public function __construct(
        private Connection $db,
        private Migrator $migrator,
        private PermissionService $permissions,
        private UserService $users,
        private Settings $settings,
        private Clock $clock,
        private UsernamePolicy $usernames,
        private PasswordPolicy $passwords,
        private DefaultNames $names,
        private ContentTranslations $translations,
    ) {
    }

    public function isInstalled(): bool
    {
        try {
            return (int) $this->db->scalar('SELECT COUNT(*) FROM user_groups') > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The language the installer runs in becomes the board's: its forums and
     * groups are named in it, with translations into the other languages.
     *
     * @param (\Closure(string): void)|null $progress
     * @param string $timezone the board's time zone, one of TimeZones::names()
     */
    public function install(string $boardTitle, string $adminName, string $adminEmail, #[SensitiveParameter] string $adminPassword, ?\Closure $progress = null, string $timezone = 'UTC'): User
    {
        $progress ??= static fn (string $step): null => null;
        // Checked before anything is written, so a weak password does not leave a half-installed database.
        $this->assertValidAdministrator($adminName, $adminEmail, $adminPassword);

        $progress('Creating database tables');
        $this->migrator->migrate();
        if ($this->isInstalled()) {
            throw new \RuntimeException('Inferno Forum is already installed in this database.');
        }

        $now = $this->clock->timestamp();
        $locale = Runtime::translator()->locale();
        $this->db->transaction(function (Connection $db) use ($now, $locale, $progress): void {
            $progress('Creating user groups');
            foreach (DefaultData::groups() as $group) {
                $texts = ['title' => $this->names->text('group_' . $group['name'], $locale), 'user_title' => $this->names->text("group_{$group['name']}_title", $locale)];
                $db->insert('user_groups', [
                    'id' => $group['id'], ...$texts, 'style' => $group['style'], 'display_priority' => $group['display_priority'],
                    'is_staff' => $group['is_staff'], 'ladder_titles' => $group['ladder_titles'], 'is_system' => true, 'created_at' => $now,
                ]);
                $this->translate(Translatable::Group, $group['id'], ['title' => 'group_' . $group['name'], 'user_title' => "group_{$group['name']}_title"], $locale);
            }
            $this->resetIdentity('user_groups');

            $progress('Granting default permissions');
            $rows = [];
            foreach (DefaultData::grants() as $groupId => $permissions) {
                foreach (array_unique($permissions, SORT_REGULAR) as $permission) {
                    $rows[] = ['group_id' => $groupId, 'node_id' => 0, 'permission' => $permission->value, 'value' => PermissionValue::Allow->value];
                }
            }
            $db->insertMany('permission_entries', $rows);

            $progress('Adding reactions');
            foreach (DefaultData::reactions() as $order => $reaction) {
                $db->insert('reactions', [...$reaction, 'display_order' => ($order + 1) * 10, 'is_active' => true]);
            }

            $progress('Creating forums');
            $categoryOrder = 0;
            foreach (DefaultData::nodes() as $category) {
                $title = $this->names->text('forum_' . $category['name'], $locale);
                $categoryId = $db->insert('nodes', [
                    'parent_id' => 0, 'node_type' => 'category', 'title' => $title, 'slug' => Str::slug($title),
                    'display_order' => $categoryOrder += 10, 'created_at' => $now,
                ]);
                $this->translate(Translatable::Forum, $categoryId, ['title' => 'forum_' . $category['name']], $locale);
                $forumOrder = 0;
                foreach ($category['forums'] as $forum) {
                    $mode = $forum['mode'] ?? ForumMode::Discussions;
                    $title = $this->names->text('forum_' . $forum['name'], $locale);
                    $description = $this->names->text("forum_{$forum['name']}_description", $locale);
                    $forumId = $db->insert('nodes', [
                        'parent_id' => $categoryId, 'node_type' => 'forum', 'title' => $title, 'slug' => Str::slug($title),
                        'description' => $description, 'icon' => $forum['icon'], 'display_order' => $forumOrder += 10, 'created_at' => $now,
                        'forum_mode' => $mode->value, 'default_sort' => $mode->naturalSort()->value,
                    ]);
                    $this->translate(Translatable::Forum, $forumId, ['title' => 'forum_' . $forum['name'], 'description' => "forum_{$forum['name']}_description"], $locale);
                    if ($forum['staff_only_threads'] ?? false) {
                        $db->insert('permission_entries', [
                            'group_id' => SystemGroup::Registered->value, 'node_id' => $forumId,
                            'permission' => Permission::PostThread->value, 'value' => PermissionValue::Deny->value,
                        ], idColumn: null);
                    }
                }
            }

            $progress('Arranging menus and blocks');
            foreach (DefaultData::menus() as $item) {
                $db->insert('menu_items', ['place' => $item['place']->value, 'standard' => $item['link']->value, 'display_order' => $item['order'], 'created_at' => $now]);
            }
            foreach (DefaultData::blocks() as $order => $block) {
                $db->insert('blocks', ['place' => $block['place']->value, 'kind' => $block['kind']->value, 'items' => $block['items'], 'display_order' => ($order + 1) * 10, 'created_at' => $now]);
            }
        });

        $this->translations->refresh();

        $this->settings->save([
            Setting::BoardTitle->value => $boardTitle,
            Setting::DefaultLocale->value => $locale,
            Setting::DefaultTimezone->value => $timezone,
        ]);

        $progress('Creating the administrator account');
        $admin = $this->users->create(
            $adminName,
            $adminEmail,
            $adminPassword,
            SystemGroup::Administrator->value,
            UserState::Valid,
            [SystemGroup::Registered->value],
            enforceReserved: false,
        );

        $progress('Compiling permissions');
        $this->permissions->rebuildAll();
        return $admin;
    }

    /**
     * Adds the texts of a forum or group in the other installed languages.
     *
     * @param array<string, string> $phrases by field (see DefaultNames)
     * @param string $locale the board's language, which the originals are in
     */
    private function translate(Translatable $type, int $id, array $phrases, string $locale): void
    {
        foreach ($this->names->locales() as $other) {
            foreach ($other === $locale ? [] : $phrases as $field => $phrase) {
                $this->translations->save($type, $id, $field, $other, $this->names->text($phrase, $other), $this->names->text($phrase, $locale));
            }
        }
    }

    /**
     * What can be checked about the administrator without a database: the
     * name as account creation checks it, a usable e-mail address, and the
     * password policy.
     */
    private function assertValidAdministrator(string $name, string $email, #[SensitiveParameter] string $password): void
    {
        $translator = Runtime::translator();
        $name = $this->usernames->normalize($name);
        $errors = [];
        $error = $this->usernames->validate($name, (int) Setting::UsernameMinLength->default(), (int) Setting::UsernameMaxLength->default());
        if ($error !== null) {
            $errors['username'] = $translator->get($error);
        }
        if (!Validator::isEmail(mb_strtolower(trim($email)))) {
            $errors['email'] = $translator->get('validation.email');
        }
        $passwordError = $this->passwords->check($password, $name);
        if ($passwordError !== null) {
            $errors['password'] = $translator->get($passwordError, ['min' => $this->passwords->minLength]);
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    private function resetIdentity(string $table): void
    {
        $sql = $this->db->dialect->resetIdentity($table);
        if ($sql !== null) {
            $this->db->scalar($sql);
        }
    }
}
