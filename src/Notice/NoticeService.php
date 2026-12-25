<?php

declare(strict_types=1);

namespace Inferno\Notice;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Forum\MessageRenderer;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Session\Session;
use Inferno\Support\Value;
use Time\Duration;

/**
 * Board notices: which ones a visitor sees, and dismissing them (stored
 * per member, or in the session for guests).
 */
final class NoticeService
{
    private const string SESSION_KEY = 'dismissed_notices';
    private const string CACHE_KEY = 'notices.active';

    /** @var list<Notice>|null */
    private ?array $active = null;
    /** Which texts they were built with. */
    private string $texts = '';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly MessageRenderer $renderer,
        private readonly ContentTranslations $translations,
        private readonly Cache $cache,
    ) {
    }

    /**
     * @return list<Notice> every notice, active or not, in display order
     */
    public function all(): array
    {
        return array_map($this->notice(...), $this->db->select('SELECT * FROM notices ORDER BY display_order, id'));
    }

    public function find(int $id): ?Notice
    {
        $row = $this->db->first('SELECT * FROM notices WHERE id = ?', [$id]);
        return $row === null ? null : $this->notice($row);
    }

    /**
     * The notices this visitor should see now.
     *
     * @param bool $startPage whether they look at the board's start page
     * @return list<Notice>
     */
    public function forVisitor(Visitor $visitor, ?Session $session, bool $startPage): array
    {
        $now = $this->clock->timestamp();
        $showing = array_filter($this->active(), static fn (Notice $notice): bool => $notice->showsAt($now) && ($startPage || !$notice->startPageOnly));
        if ($showing === []) {
            return [];
        }
        $dismissed = $visitor->isGuest
            ? Value::ints($session?->get(self::SESSION_KEY))
            : $this->db->ints('SELECT notice_id FROM notice_dismissals WHERE user_id = ?', [$visitor->id]);
        $user = $visitor->user;

        return array_values(array_filter($showing, static fn (Notice $notice): bool => match ($notice->audience) {
            NoticeAudience::Guests => $user === null,
            NoticeAudience::Members => $user !== null && $notice->reachesMemberWith($user->messageCount)
                && ($notice->groupIds === [] || array_intersect($notice->groupIds, $user->groupIds) !== []),
            NoticeAudience::Staff => $user !== null && $user->isStaff,
            NoticeAudience::All => $user === null || $notice->reachesMemberWith($user->messageCount),
        } && !($notice->dismissible && in_array($notice->id, $dismissed, true))));
    }

    /**
     * When the notices guests see next change on their own: the earliest
     * start or end still ahead, or 0. Pages kept for guests expire by then.
     */
    public function nextChangeForGuests(): int
    {
        $now = $this->clock->timestamp();
        $next = 0;
        foreach ($this->active() as $notice) {
            if ($notice->audience !== NoticeAudience::All && $notice->audience !== NoticeAudience::Guests) {
                continue;
            }
            foreach ([$notice->startsAt, $notice->endsAt] as $time) {
                if ($time > $now && ($next === 0 || $time < $next)) {
                    $next = $time;
                }
            }
        }
        return $next;
    }

    /**
     * The notices that are turned on, whether or not they show now.
     * Every page asks for them.
     *
     * @return list<Notice>
     */
    private function active(): array
    {
        $texts = $this->translations->state();
        if ($this->active === null || $this->texts !== $texts) {
            $this->texts = $texts;
            $rows = $this->cache->remember(self::CACHE_KEY, Duration::fromSeconds(60), fn (): array => $this->db->select('SELECT * FROM notices WHERE active = 1 ORDER BY display_order, id'));
            $this->active = array_map($this->notice(...), $rows);
        }
        return $this->active;
    }

    /**
     * @param list<int> $groupIds
     * @param int $maxMessages members with fewer messages see it (0: every member; only for everyone and members)
     * @param int $startsAt shown from (0: at once)
     * @param int $endsAt shown until (0: until turned off)
     */
    public function save(?int $id, string $title, string $message, NoticeStyle $style, NoticeAudience $audience, array $groupIds, bool $dismissible, bool $active, int $displayOrder, int $maxMessages = 0, int $startsAt = 0, int $endsAt = 0, bool $startPageOnly = false): int
    {
        $values = [
            'title' => $title,
            'message' => $message,
            'message_html' => $this->renderer->render($message, inline: true, allowImages: false)->html,
            'style' => $style->value,
            'audience' => $audience->value,
            'group_ids' => $audience === NoticeAudience::Members ? implode(',', array_unique($groupIds)) : '',
            'dismissible' => $dismissible,
            'active' => $active,
            'display_order' => $displayOrder,
            'max_messages' => $audience->allowsNewcomers() ? max(0, $maxMessages) : 0,
            'starts_at' => max(0, $startsAt),
            'ends_at' => max(0, $endsAt),
            'start_page_only' => $startPageOnly,
        ];
        if ($id === null) {
            $id = $this->db->insert('notices', [...$values, 'created_at' => $this->clock->timestamp()]);
        } else {
            $this->db->update('notices', $values, ['id' => $id]);
        }
        $this->forget();
        return $id;
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function (Connection $db) use ($id): void {
            $db->delete('notice_dismissals', ['notice_id' => $id]);
            $db->delete('notices', ['id' => $id]);
            $this->translations->forget(Translatable::Notice, [$id]);
        });
        $this->forget();
    }

    private function forget(): void
    {
        $this->active = null;
        $this->cache->delete(self::CACHE_KEY);
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function notice(array $row): Notice
    {
        return Notice::fromRow($this->translations->row(Translatable::Notice, $row));
    }

    /** Hides a dismissible notice for this visitor from now on. */
    public function dismiss(Visitor $visitor, ?Session $session, Notice $notice): void
    {
        if (!$notice->dismissible) {
            return;
        }
        if ($visitor->isGuest) {
            $dismissed = Value::ints($session?->get(self::SESSION_KEY));
            $session?->set(self::SESSION_KEY, array_values(array_unique([...$dismissed, $notice->id])));
            return;
        }
        $this->db->insertIgnore('notice_dismissals', ['user_id' => $visitor->id, 'notice_id' => $notice->id, 'dismissed_at' => $this->clock->timestamp()], ['user_id', 'notice_id']);
    }

    /** Shows a notice again to everyone who dismissed it. */
    public function resetDismissals(int $id): void
    {
        $this->db->delete('notice_dismissals', ['notice_id' => $id]);
    }
}
