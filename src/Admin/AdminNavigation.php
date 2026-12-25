<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Auth\Visitor;
use Inferno\Permission\Permission;

/**
 * The pages of the Admin control panel, in the order of its menu, with who
 * may open each: the menu is drawn from this list, and the search in the
 * Admin control panel finds its pages here.
 */
final class AdminNavigation
{
    /** Pages only full administrators may open, whatever rights are delegated. */
    private const string FULL = 'full';

    /**
     * section => [phrase, route, icon, right]; with several rights, one of them is enough
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: Permission|list<Permission>|string|null}>
     */
    private const array ITEMS = [
        'dashboard' => ['admin.nav_dashboard', 'admin.dashboard', 'dashboard', null],
        'statistics' => ['statistics.title', 'admin.statistics', 'trending-up', null],
        'settings' => ['admin.nav_settings', 'admin.settings', 'settings', Permission::AdminSettings],
        'maintenance' => ['maintenance.title', 'admin.maintenance', 'lock', Permission::AdminSettings],
        'appearance' => ['appearance.title', 'admin.appearance', 'palette', Permission::AdminSettings],
        'reactions' => ['reactions.admin_title', 'admin.reactions', 'smile-plus', Permission::AdminSettings],
        'emoji' => ['emoji.admin_title', 'admin.emoji', 'sparkles', Permission::AdminSettings],
        'warnings' => ['warnings.admin_title', 'admin.warnings', 'gavel', Permission::AdminSettings],
        'notices' => ['admin.nav_notices', 'admin.notices', 'megaphone', Permission::AdminSettings],
        'legal' => ['legal.admin_title', 'admin.legal', 'scroll', Permission::AdminSettings],
        'pages' => ['pages.admin_title', 'admin.pages', 'file', Permission::AdminSettings],
        'menus' => ['layout.menus_title', 'admin.menus', 'menu', Permission::AdminSettings],
        'blocks' => ['layout.blocks_title', 'admin.blocks', 'copy', Permission::AdminSettings],
        'phrases' => ['phrases.admin_title', 'admin.phrases', 'globe', Permission::AdminSettings],
        'translations' => ['translations.admin_title', 'admin.translations', 'languages', [Permission::AdminSettings, Permission::AdminNodes, Permission::AdminGroups, Permission::AdminMembers]],
        'nodes' => ['admin.nav_nodes', 'admin.nodes', 'folder', Permission::AdminNodes],
        'prefixes' => ['admin.nav_prefixes', 'admin.prefixes', 'tag', Permission::AdminNodes],
        'thread_fields' => ['thread_fields.admin_title', 'admin.thread_fields', 'list-checks', Permission::AdminNodes],
        'tags' => ['admin.nav_tags', 'admin.tags', 'hash', Permission::AdminNodes],
        'macros' => ['macros.admin_title', 'admin.macros', 'zap', Permission::AdminNodes],
        'batch_threads' => ['batch.threads_title', 'admin.batch.threads', 'layers', Permission::AdminNodes],
        'groups' => ['admin.nav_groups', 'admin.groups', 'shield', Permission::AdminGroups],
        'promotions' => ['admin.nav_promotions', 'admin.promotions', 'trending-up', Permission::AdminGroups],
        'members' => ['admin.nav_members', 'admin.members', 'users', Permission::AdminMembers],
        'invitations' => ['invitations.title', 'admin.invitations', 'mail', Permission::AdminMembers],
        'trophies' => ['admin.nav_trophies', 'admin.trophies', 'trophy', Permission::AdminMembers],
        'profile_fields' => ['profile_fields.admin_title', 'admin.profile_fields', 'list', Permission::AdminMembers],
        'batch_members' => ['batch.members_title', 'admin.batch.members', 'layers', Permission::AdminMembers],
        'webhooks' => ['webhooks.title', 'admin.webhooks', 'zap', self::FULL],
        'api-keys' => ['api.admin_title', 'admin.api-keys', 'key', self::FULL],
        'sign-in' => ['oidc.admin_title', 'admin.sign-in', 'log-in', self::FULL],
        'websites' => ['websites.title', 'admin.websites', 'globe', self::FULL],
        'tools' => ['admin.nav_tools', 'admin.tools', 'wrench', Permission::AdminTools],
        'log' => ['admin.admin_log', 'admin.log', 'scroll', Permission::AdminLogs],
        'mail' => ['mail.title', 'admin.mail', 'inbox', self::FULL],
        'extensions' => ['extensions.title', 'admin.extensions', 'puzzle', self::FULL],
        'system' => ['system.title', 'admin.system', 'activity', self::FULL],
    ];

    /**
     * The pages this visitor may open.
     *
     * @return array<string, array{phrase: string, route: string, icon: string}> by section
     */
    public static function for(Visitor $visitor): array
    {
        $items = [];
        foreach (self::ITEMS as $section => [$phrase, $route, $icon, $right]) {
            $allowed = match (true) {
                $right === null => true,
                is_array($right) => array_any($right, static fn (Permission $one): bool => $visitor->can($one)),
                $right instanceof Permission => $visitor->can($right),
                default => $visitor->isFullAdministrator(),
            };
            if ($allowed) {
                $items[$section] = ['phrase' => $phrase, 'route' => $route, 'icon' => $icon];
            }
        }
        return $items;
    }
}
