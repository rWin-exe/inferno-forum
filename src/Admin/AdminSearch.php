<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\I18n\Translatable;
use Inferno\I18n\Translator;
use Inferno\Permission\Permission;
use Inferno\Routing\Router;
use Inferno\Settings\Setting;
use Inferno\Settings\SettingType;
use Inferno\Support\Value;

/**
 * Finds things in the Admin control panel by name: its pages, every setting
 * (by its label or hint, in the visitor's language and in English), and
 * members, forums, groups, prefixes, trophies, profile fields, pages and
 * texts. Only what the visitor may open is found.
 */
final readonly class AdminSearch
{
    public const int PER_GROUP = 8;

    public function __construct(
        private Connection $db,
        private Translator $translator,
        private Router $router,
    ) {
    }

    /**
     * @return array<string, list<array{label: string, detail: string, url: string}>> group => hits, groups without hits left out
     */
    public function search(Visitor $visitor, string $query): array
    {
        $query = trim(mb_substr($query, 0, 100));
        if (mb_strlen($query) < 2) {
            return [];
        }
        $navigation = AdminNavigation::for($visitor);
        $groups = [
            'admin_pages' => $this->pages($navigation, $query),
            'settings' => isset($navigation['settings']) ? $this->settings($query) : [],
            'members' => $visitor->can(Permission::AdminMembers) ? $this->rows(
                "SELECT id, username AS label, email AS detail FROM users WHERE username_key LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!' ORDER BY username_key",
                2,
                $query,
                'admin.members.edit',
            ) : [],
            'forums' => $visitor->can(Permission::AdminNodes) ? $this->rows("SELECT id, title AS label, description AS detail FROM nodes WHERE " . self::named(Translatable::Forum) . ' ORDER BY title', 2, $query, 'admin.nodes.edit') : [],
            'prefixes' => $visitor->can(Permission::AdminNodes) ? $this->rows("SELECT id, title AS label, '' AS detail FROM thread_prefixes WHERE " . self::named(Translatable::Prefix) . ' ORDER BY title', 2, $query, 'admin.prefixes.edit') : [],
            'thread_fields' => $visitor->can(Permission::AdminNodes) ? $this->rows("SELECT id, title AS label, description AS detail FROM thread_fields WHERE " . self::named(Translatable::ThreadField) . ' ORDER BY title', 2, $query, 'admin.thread_fields.edit') : [],
            'macros' => $visitor->can(Permission::AdminNodes) ? $this->rows("SELECT id, title AS label, description AS detail FROM mod_macros WHERE LOWER(title) LIKE ? ESCAPE '!' ORDER BY title", 1, $query, 'admin.macros.edit') : [],
            'groups' => $visitor->can(Permission::AdminGroups) ? $this->rows("SELECT id, title AS label, user_title AS detail FROM user_groups WHERE " . self::named(Translatable::Group) . ' ORDER BY title', 2, $query, 'admin.groups.edit') : [],
            'trophies' => $visitor->can(Permission::AdminMembers) ? $this->rows("SELECT id, title AS label, description AS detail FROM trophies WHERE " . self::named(Translatable::Trophy) . ' ORDER BY title', 2, $query, 'admin.trophies.edit') : [],
            'profile_fields' => $visitor->can(Permission::AdminMembers) ? $this->rows("SELECT id, title AS label, description AS detail FROM profile_fields WHERE " . self::named(Translatable::ProfileField) . ' ORDER BY title', 2, $query, 'admin.profile_fields.edit') : [],
            'site_pages' => $visitor->can(Permission::AdminSettings) ? $this->rows(
                "SELECT p.id, t.title AS label, p.slug AS detail FROM pages p INNER JOIN page_translations t ON t.page_id = p.id
                 WHERE (LOWER(t.title) LIKE ? ESCAPE '!' OR p.slug LIKE ? ESCAPE '!') AND t.locale = (SELECT MIN(locale) FROM page_translations WHERE page_id = p.id) ORDER BY t.title",
                2,
                $query,
                'admin.pages.edit',
            ) : [],
            'texts' => $visitor->can(Permission::AdminSettings) ? $this->texts($query) : [],
        ];
        return array_filter($groups, static fn (array $hits): bool => $hits !== []);
    }

    /**
     * @param array<string, array{phrase: string, route: string, icon: string}> $navigation
     * @return list<array{label: string, detail: string, url: string}>
     */
    private function pages(array $navigation, string $query): array
    {
        $hits = [];
        foreach ($navigation as $item) {
            $label = $this->translator->get($item['phrase']);
            if ($this->matches($query, $label, $this->english($item['phrase']))) {
                $hits[] = ['label' => $label, 'detail' => '', 'url' => $this->router->url($item['route'])];
            }
        }
        return array_slice($hits, 0, self::PER_GROUP);
    }

    /**
     * @return list<array{label: string, detail: string, url: string}>
     */
    private function settings(string $query): array
    {
        $hits = [];
        foreach (Setting::cases() as $setting) {
            if (in_array($setting->group(), ['appearance', 'maintenance', 'phrases'], true)) {
                continue;
            }
            $key = 'admin.setting_' . $setting->value;
            if (!$this->translator->has($key)) {
                continue;
            }
            $label = $this->translator->get($key);
            $hint = $this->translator->has($key . '_hint') ? $this->translator->get($key . '_hint') : '';
            if ($this->matches($query, $label, $this->english($key), $hint, $this->english($key . '_hint'))) {
                $anchor = (in_array($setting->type(), [SettingType::Boolean, SettingType::Choices], true) ? 'field-' : 'setting-') . $setting->value;
                $hits[] = ['label' => $label, 'detail' => $this->translator->get('admin.settings_' . $setting->group()), 'url' => $this->router->url('admin.settings', [], [], $anchor)];
            }
        }
        return array_slice($hits, 0, self::PER_GROUP);
    }

    /**
     * @return list<array{label: string, detail: string, url: string}>
     */
    private function texts(string $query): array
    {
        $count = 0;
        $locale = $this->translator->locale();
        $needle = mb_strtolower($query);
        foreach ($this->translator->defaults($locale) as $key => $text) {
            if (str_contains(mb_strtolower($key), $needle) || str_contains(mb_strtolower($text), $needle)) {
                $count++;
            }
        }
        return $count === 0 ? [] : [[
            'label' => $this->translator->get('admin.search_texts', ['count' => $count, 'query' => $query]),
            'detail' => '',
            'url' => $this->router->url('admin.phrases', [], ['q' => $query, 'locale' => $locale]),
        ]];
    }

    /**
     * @return list<array{label: string, detail: string, url: string}>
     */
    private function rows(string $sql, int $placeholders, string $query, string $route): array
    {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query)) . '%';
        return array_map(fn (array $row): array => [
            'label' => Value::string($row['label']),
            'detail' => mb_strimwidth(Value::string($row['detail']), 0, 80, '…'),
            'url' => $this->router->url($route, ['id' => Value::int($row['id'])]),
        ], $this->db->select($sql . ' LIMIT ' . self::PER_GROUP, array_fill(0, $placeholders, $like)));
    }

    /** Whether something is called that, in any language; for two placeholders. */
    private static function named(Translatable $type): string
    {
        return "(LOWER(title) LIKE ? ESCAPE '!' OR id IN (SELECT content_id FROM content_translations
            WHERE content_type = '" . $type->value . "' AND field = 'title' AND LOWER(text) LIKE ? ESCAPE '!'))";
    }

    private function matches(string $query, string ...$texts): bool
    {
        $needle = mb_strtolower($query);
        return array_any($texts, static fn (string $text): bool => str_contains(mb_strtolower($text), $needle));
    }

    /** The English wording, so that English words find a setting in every language. */
    private function english(string $key): string
    {
        return $this->translator->defaults('en')[$key] ?? '';
    }
}
