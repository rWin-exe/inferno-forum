<?php

declare(strict_types=1);

namespace Inferno\Mail;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use SortDirection;

/**
 * What became of the e-mails the board sent: to whom, of which kind, and
 * whether the mail server took it, refused it or sent it back later. The
 * subject and the text are not kept. Entries go after the time the board's
 * settings say.
 *
 * A member whose address does not work gets no more notifications by
 * e-mail, for their own sake and for the board's: mail servers take a
 * sender that keeps writing to dead addresses for a spammer. What a member
 * asks for themselves, such as a new password, is still sent.
 */
final readonly class MailLog
{
    /** What is sent because something happened on the board, not because the recipient asked for it or has to know. */
    public const array NOTIFICATIONS = ['digest', 'forum_thread', 'missed', 'staff_alert', 'thread_reply'];

    /** A mailbox that does not exist will not tomorrow. One that is full may work again: that many days with a returned e-mail... */
    private const int BAD_DAYS = 3;
    /** ...within this many days. */
    private const int WINDOW_DAYS = 30;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
    ) {
    }

    /** One attempt to send an e-mail; the same e-mail tried again keeps its entry. */
    public function record(string $token, string $address, string $template, MailStatus $status, string $code = '', string $detail = ''): void
    {
        $now = $this->clock->timestamp();
        $outcome = ['status' => $status->value, 'code' => substr($code, 0, 12), 'detail' => mb_substr(mb_scrub($detail), 0, 500), 'updated_at' => $now];
        $again = $this->db->execute(
            'UPDATE mail_log SET status = ?, code = ?, detail = ?, updated_at = ?, attempts = attempts + 1 WHERE token = ?',
            [...array_values($outcome), $token],
        ) === 1;
        if (!$again) {
            $this->db->insert('mail_log', [
                'token' => $token,
                'user_id' => (int) $this->db->scalar('SELECT id FROM users WHERE email = ?', [$address]),
                'address' => $address,
                'template' => substr($template, 0, 60),
                'created_at' => $now,
                ...$outcome,
            ]);
        }
        if ($status === MailStatus::Bounced) {
            $this->weigh($token);
        }
    }

    /** Notes that an e-mail came back; false when it is none of the board's, or no longer in the log. */
    public function returned(Bounce $bounce): bool
    {
        $status = $this->db->scalar('SELECT status FROM mail_log WHERE token = ?', [$bounce->token]);
        if ($status === null) {
            return false;
        }
        // Some servers report the same e-mail more than once.
        if ($status !== MailStatus::Bounced->value) {
            $this->db->update('mail_log', [
                'status' => MailStatus::Bounced->value,
                'code' => substr($bounce->code, 0, 12),
                'detail' => $bounce->detail,
                'updated_at' => $this->clock->timestamp(),
            ], ['token' => $bounce->token]);
            $this->weigh($bounce->token);
        }
        return true;
    }

    /** Whether notifications to this address would only come back. */
    public function isUnreachable(string $address): bool
    {
        return (int) $this->db->scalar('SELECT email_unreachable_at FROM users WHERE email = ?', [$address]) > 0;
    }

    /** The address works, as the member proved or an administrator knows: notifications go there again. */
    public static function reachable(Connection $db, int $userId): void
    {
        $db->update('users', ['email_unreachable_at' => 0, 'email_bounce' => ''], ['id' => $userId]);
    }

    /**
     * @param string $search part of an address or of a member's name
     * @return array{total: int, entries: list<array<string, scalar|null>>}
     */
    public function find(?MailStatus $status, string $search, int $page, int $perPage): array
    {
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)) . '%';
        $query = $this->db->table('mail_log', 'm')
            ->select('m.id', 'm.user_id', 'm.address', 'm.template', 'm.status', 'm.attempts', 'm.code', 'm.detail', 'm.created_at', 'm.updated_at', 'u.username')
            ->leftJoin('users u', 'u.id = m.user_id')
            ->when($status !== null, static fn ($q) => $q->where('m.status', $status?->value))
            ->when($search !== '', static fn ($q) => $q->whereRaw("LOWER(m.address) LIKE ? ESCAPE '!' OR u.username_key LIKE ? ESCAPE '!'", [$pattern, $pattern]));
        $total = $query->count();
        return [
            'total' => $total,
            'entries' => $query->orderBy('m.updated_at', SortDirection::Descending)->orderBy('m.id', SortDirection::Descending)->page($page, $perPage, $total, 'm.id'),
        ];
    }

    /**
     * How many e-mails ended how since then.
     *
     * @return array<value-of<MailStatus>, int>
     */
    public function totals(int $since): array
    {
        $totals = array_fill_keys(array_column(MailStatus::cases(), 'value'), 0);
        foreach ($this->db->pairs('SELECT status, COUNT(*) FROM mail_log WHERE updated_at >= ? GROUP BY status', [$since]) as $status => $count) {
            if (isset($totals[$status])) {
                $totals[$status] = (int) $count;
            }
        }
        return $totals;
    }

    /** How many members get no notifications by e-mail because their address does not work. */
    public function unreachableMembers(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM users WHERE email_unreachable_at > 0');
    }

    /** Removes entries past their time (cron). */
    public function prune(): int
    {
        return $this->db->execute('DELETE FROM mail_log WHERE updated_at < ?', [$this->clock->timestamp() - $this->settings->int(Setting::MailLogDays) * 86_400]);
    }

    /** Decides, after an e-mail came back, whether to go on writing to its member. */
    private function weigh(string $token): void
    {
        // Only for the address the member still has.
        $row = $this->db->first(
            'SELECT m.user_id, m.address, m.code FROM mail_log m INNER JOIN users u ON u.id = m.user_id AND u.email = m.address WHERE m.token = ? AND u.email_unreachable_at = 0',
            [$token],
        );
        if ($row === null) {
            return;
        }
        $reason = BounceReason::of((string) $row['code']);
        if ($reason !== BounceReason::Unknown) {
            $days = array_unique(array_map(static fn (int $at): int => intdiv($at, 86_400), $this->db->ints(
                'SELECT updated_at FROM mail_log WHERE user_id = ? AND status = ? AND updated_at > ? AND address = ?',
                [$row['user_id'], MailStatus::Bounced->value, $this->clock->timestamp() - self::WINDOW_DAYS * 86_400, $row['address']],
            )));
            if (count($days) < self::BAD_DAYS) {
                return;
            }
        }
        $this->db->update('users', ['email_unreachable_at' => $this->clock->timestamp(), 'email_bounce' => $reason->value], ['id' => (int) $row['user_id']]);
    }
}
