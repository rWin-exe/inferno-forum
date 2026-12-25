<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Admin\Maintenance;
use Inferno\Admin\SetupChecklist;
use Inferno\Admin\StaffSecurity;
use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Cache\CacheDirectory;
use Inferno\Database\Connection;
use Inferno\Forum\BoardStats;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Media\EmbedSites;
use Inferno\Moderation\ApprovalQueue;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Queue\JobQueue;
use Inferno\Report\ReportService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Settings\Setting;
use Inferno\Settings\SettingType;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\Support\TimeZones;
use Inferno\Support\Value;
use Inferno\System\SystemCheck;

#[RouteGroup(prefix: '/admin', name: 'admin.', middleware: [RequireAdmin::class])]
final class AdminController extends Controller
{
    /** Settings groups saved on pages of their own, with their own checks. */
    private const array OWN_PAGES = ['appearance', 'maintenance', 'phrases'];

    public function __construct(
        private readonly Connection $db,
        private readonly Settings $settings,
        private readonly AdminLog $log,
        private readonly BoardStats $stats,
        private readonly ReportService $reports,
        private readonly Maintenance $maintenance,
        private readonly PermissionService $permissions,
        private readonly Cache $cache,
        private readonly LocaleNegotiator $locales,
        private readonly JobQueue $queue,
        private readonly CacheDirectory $cacheDirectory,
        private readonly SystemCheck $systemCheck,
        private readonly StaffSecurity $staffSecurity,
        private readonly SetupChecklist $setup,
        private readonly Clock $clock,
        private readonly ApprovalQueue $approvals,
    ) {
    }

    #[Get('', name: 'dashboard')]
    public function dashboard(Request $request, Visitor $visitor): Response
    {
        $driverVersion = match ($this->db->driver()) {
            'sqlite' => 'SQLite ' . $this->db->scalar('SELECT sqlite_version()'),
            'mysql' => 'MySQL/MariaDB ' . $this->db->scalar('SELECT VERSION()'),
            'pgsql' => 'PostgreSQL ' . $this->db->scalar('SHOW server_version'),
            default => $this->db->driver(),
        };
        return $this->render('admin/dashboard', [
            'section' => 'dashboard',
            'stats' => $this->stats->get(),
            'daily' => $this->dailyPosts(),
            'pendingMembers' => (int) $this->db->scalar("SELECT COUNT(*) FROM users WHERE state = 'moderated'"),
            'openReports' => $this->reports->openCount($visitor),
            // What the approval queue shows this administrator; null when they approve nowhere.
            'waitingContent' => $this->approvals->forums($visitor) !== [] ? $this->approvals->counts($visitor)->total() : null,
            'recentMembers' => $this->db->select('SELECT id, username, email, created_at, state, avatar_version FROM users ORDER BY id DESC LIMIT 8'),
            'log' => $visitor->can(Permission::AdminLogs) ? $this->log->recent(8) : [],
            'staffWithoutTwoStep' => $visitor->can(Permission::AdminMembers) ? $this->staffSecurity->withoutTwoStep() : ['count' => 0, 'members' => []],
            'staffTwoStepRequired' => $this->settings->bool(Setting::StaffTwoStep),
            'system' => [
                'Inferno Forum' => Application::VERSION,
                'PHP' => PHP_VERSION,
                $this->t('system.group_database') => $driverVersion,
            ],
            'setup' => $visitor->isFullAdministrator() && !$this->setup->isClosed() ? $this->setup->steps() : null,
            // The full status is for full administrators (see SystemController); others see the versions.
            'systemSummary' => $visitor->isFullAdministrator() ? SystemCheck::summary($this->systemCheck->run($request, quick: true)) : null,
        ]);
    }

    #[Get('/settings', name: 'settings')]
    public function settings(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $groups = [];
        foreach (Setting::cases() as $setting) {
            if (in_array($setting->group(), self::OWN_PAGES, true)) {
                continue;
            }
            $groups[$setting->group()][] = [
                'setting' => $setting,
                'value' => $this->settings->get($setting),
                'choices' => $this->choiceOptions($setting),
            ];
        }
        return $this->render('admin/settings', ['section' => 'settings', 'groups' => $groups]);
    }

    #[Post('/settings')]
    public function saveSettings(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        if ($request->bool(Setting::StaffTwoStep->value) && !$this->settings->bool(Setting::StaffTwoStep) && !$visitor->requireMember()->hasTwoFactor) {
            // Otherwise the administrator's own rights would wait from the next page on.
            throw new ValidationException([Setting::StaffTwoStep->value => $this->t('admin.staff_two_step_own_first')]);
        }
        $values = [];
        $before = [];
        foreach (Setting::cases() as $setting) {
            if (in_array($setting->group(), self::OWN_PAGES, true)) {
                // Saved on their own pages, with their own checks.
                continue;
            }
            $before[$setting->value] = $this->logged($setting);
            if ($setting->type() === SettingType::Boolean) {
                $values[$setting->value] = $request->bool($setting->value);
            } elseif ($setting->type() === SettingType::Choices) {
                $values[$setting->value] = implode("\n", Value::strings($request->input($setting->value)));
            } elseif (array_key_exists($setting->value, $request->body)) {
                $value = $request->string($setting->value);
                $choices = $this->choiceOptions($setting);
                if ($choices !== null && !array_key_exists($value, $choices)) {
                    continue;
                }
                $values[$setting->value] = $value;
            }
        }
        $this->settings->save($values);
        $after = [];
        foreach (array_keys($before) as $key) {
            $after[$key] = $this->logged(Setting::from($key));
        }
        $lists = array_values(array_map(static fn (Setting $s): string => $s->value, array_filter(Setting::cases(), static fn (Setting $s): bool => $s->isList())));
        $changes = Changes::between($before, $after, byItem: $lists);
        if ($changes !== []) {
            $this->log->record($visitor, 'settings_update', changes: $changes);
        }
        // Kept as entered, so that nothing of a long form is lost; the mistake can be corrected there.
        $noServer = array_find($this->settings->lines(Setting::PeertubeServers), static fn (string $line): bool => EmbedSites::host($line) === '');
        if ($noServer !== null) {
            $this->flash($this->t('admin.peertube_server_invalid', ['line' => Str::limit($noServer, 60)]), 'error');
        } else {
            $this->flash($this->t('common.saved'));
        }
        return $this->redirectTo('admin.settings');
    }

    /**
     * A setting's value as the admin log compares it: lists entry by entry,
     * everything else as it is saved.
     *
     * @return string|int|bool|list<string>
     */
    private function logged(Setting $setting): string|int|bool|array
    {
        return match (true) {
            $setting->type() === SettingType::Choices => array_values(array_intersect_key($this->choiceOptions($setting) ?? [], array_flip($this->settings->lines($setting)))),
            $setting->isList() => $this->settings->lines($setting),
            default => $this->settings->get($setting),
        };
    }

    /**
     * Selectable values of a setting with their labels, or null for free input.
     *
     * @return array<string, string>|null
     */
    private function choiceOptions(Setting $setting): ?array
    {
        return match ($setting) {
            Setting::DefaultLocale => $this->locales->options(),
            Setting::DefaultTimezone => TimeZones::options(),
            Setting::MediaEmbeds => EmbedSites::NAMES,
            default => ($choices = $setting->choices()) === null ? null : array_combine(
                $choices,
                array_map(fn (string $c): string => $this->t('admin.choice_' . $setting->value . '_' . $c), $choices),
            ),
        };
    }

    #[Get('/tools', name: 'tools')]
    public function tools(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminTools);
        return $this->render('admin/tools', [
            'section' => 'tools',
            'log' => $visitor->can(Permission::AdminLogs) ? $this->log->recent(50) : [],
            'jobs' => $this->queue->stats(),
        ]);
    }

    #[Post('/tools')]
    public function runTool(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminTools);
        $tool = $request->string('tool');
        $started = hrtime(true);
        $count = match ($tool) {
            'threads' => $this->maintenance->rebuildThreads(),
            'forums' => $this->maintenance->rebuildForums(),
            'members' => $this->maintenance->rebuildMembers(),
            'search' => $this->maintenance->rebuildSearch(),
            'permissions' => (function (): int {
                $this->permissions->rebuildAll();
                return (int) $this->db->scalar('SELECT COUNT(*) FROM permission_combinations');
            })(),
            'cache' => (function (): int {
                $this->cache->clear();
                // Compiled templates, routes and phrases too: files changed without a command line need this.
                return $this->cacheDirectory->clear();
            })(),
            'jobs' => $this->queue->retryFailed(),
            default => $this->notFound(),
        };
        $this->stats->forget();
        $this->log->record($visitor, 'tool_' . $tool, details: ['items' => $count]);
        $this->flash($this->t('admin.tool_done', ['count' => $count, 'ms' => intdiv(hrtime(true) - $started, 1_000_000)]));
        return $this->redirectTo('admin.tools');
    }

    /**
     * Posts per day for the last 14 days (UTC), oldest first. A day the
     * statistics task did not record is null rather than 0, so a stopped
     * cron does not look like a quiet board.
     *
     * @return list<array{stat_date: int, posts: ?int}>
     */
    private function dailyPosts(): array
    {
        $today = intdiv($this->clock->timestamp(), 86400);
        $recorded = [];
        foreach ($this->db->select('SELECT stat_date, posts FROM stats_daily WHERE stat_date >= ?', [(int) gmdate('Ymd', ($today - 13) * 86400)]) as $row) {
            $recorded[(int) $row['stat_date']] = (int) $row['posts'];
        }
        $days = [];
        for ($day = $today - 13; $day <= $today; $day++) {
            $date = (int) gmdate('Ymd', $day * 86400);
            $days[] = ['stat_date' => $date, 'posts' => $recorded[$date] ?? null];
        }
        return $days;
    }
}
