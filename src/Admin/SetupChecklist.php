<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Backup\BackupWriter;
use Inferno\Database\Connection;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Install\DefaultNames;
use Inferno\Kernel\Clock;
use Inferno\Legal\LegalKind;
use Inferno\Legal\LegalService;
use Inferno\Page\PageService;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\System\SystemState;

/**
 * What a new board still needs before its first members arrive, for the
 * dashboard of full administrators. A step ticks itself once the board can
 * tell that it is done. Where the board as installed may be right already,
 * or something outside it takes care of a step, it can be ticked by hand.
 *
 * The list stays until an administrator closes it, and can be opened again
 * on the system status page.
 */
final readonly class SetupChecklist
{
    public const string CLOSED_AT = 'setup.closed_at';
    private const string TICKED = 'setup.ticked.';

    /** Each step with the page it is done on. */
    public const array STEPS = [
        'forums' => ['admin.nodes', null],
        'permissions' => ['admin.groups', null],
        'look' => ['admin.appearance', null],
        'privacy' => ['admin.legal', null],
        'notice' => ['admin.pages', null],
        'mail' => ['admin.system', 'mail'],
        'cron' => ['admin.system', 'tasks'],
        'backup' => ['admin.system', null],
    ];

    /**
     * Whether these are done the board knows for certain: ticking them by hand
     * would only hide that they are not. Cron is none of them: a small board can
     * do with visits (TasksByVisits).
     */
    private const array CERTAIN = ['mail'];

    /** What an administrator does who looks after permissions; looking at the board as a group counts. */
    private const array PERMISSION_ACTIONS = ['group_permissions', 'node_permissions', 'view_as_start'];

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private SystemState $state,
        private Settings $settings,
        private NodeRepository $nodes,
        private LegalService $legal,
        private PageService $pages,
        private DefaultNames $names,
    ) {
    }

    public function isClosed(): bool
    {
        return $this->state->get(self::CLOSED_AT) !== null;
    }

    /**
     * @return list<SetupStep>
     */
    public function steps(): array
    {
        $names = array_map(static fn (string $key): string => self::TICKED . $key, array_keys(self::STEPS));
        $known = $this->state->values(SystemState::CRON_FINISHED_AT, SystemState::MAIL_ACCEPTED_AT, BackupWriter::STATE, ...$names);
        $done = [
            'forums' => $this->forumsChanged(),
            'permissions' => $this->db->scalar('SELECT 1 FROM admin_log WHERE action IN (?) LIMIT 1', [self::PERMISSION_ACTIONS]) !== null,
            'look' => array_any(Setting::cases(), fn (Setting $setting): bool => $setting->group() === 'appearance' && $this->settings->get($setting) !== $setting->default()),
            'privacy' => $this->legal->find(LegalKind::Privacy) !== null,
            'notice' => $this->pages->hasPublicLink(),
            'mail' => isset($known[SystemState::MAIL_ACCEPTED_AT]),
            'cron' => isset($known[SystemState::CRON_FINISHED_AT]),
            'backup' => isset($known[BackupWriter::STATE]),
        ];
        $steps = [];
        foreach (self::STEPS as $key => [$route, $fragment]) {
            $ticked = !$done[$key] && isset($known[self::TICKED . $key]);
            $steps[] = new SetupStep($key, $route, $fragment, $done[$key] || $ticked, $ticked, self::canTick($key));
        }
        return $steps;
    }

    public static function canTick(string $step): bool
    {
        return isset(self::STEPS[$step]) && !in_array($step, self::CERTAIN, true);
    }

    public function tick(string $step, bool $done): void
    {
        if (!self::canTick($step)) {
            throw new \InvalidArgumentException('Not a step to tick by hand: ' . $step);
        }
        if ($done) {
            $this->state->set(self::TICKED . $step, (string) $this->clock->timestamp());
        } else {
            $this->state->forget(self::TICKED . $step);
        }
    }

    public function close(): void
    {
        $this->state->set(self::CLOSED_AT, (string) $this->clock->timestamp());
    }

    public function open(): void
    {
        $this->state->forget(self::CLOSED_AT);
    }

    /** Whether the forums are still the ones the installer made, by their names in any language. */
    private function forumsChanged(): bool
    {
        $now = array_map(static fn (Node $node): string => $node->title, array_values($this->nodes->tree()->all()));
        sort($now);
        return !array_any($this->names->locales(), function (string $locale) use ($now): bool {
            $installed = $this->names->forumTitles($locale);
            sort($installed);
            return $now === $installed;
        });
    }
}
