<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Database\Connection;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionHolders;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\User\User;

use function Inferno\View\absolute_route;

/**
 * E-mails to staff about work that waits: a new report, something held back
 * for approval, a registration to approve, a message through the contact form. Each member chooses which of them
 * they want (none at first), and gets only those they may act on.
 *
 * At most one e-mail of a kind goes to a member in a quarter of an hour.
 * Whatever comes in meanwhile is counted rather than dropped: the next
 * e-mail of that kind, or the cron task once the quarter hour is over, sums
 * it up.
 */
final readonly class StaffAlerts
{
    public const string REPORT = 'report';
    public const string APPROVAL = 'approval';
    public const string REGISTRATION = 'registration';
    public const string CONTACT = 'contact';
    public const array KINDS = [self::REPORT, self::APPROVAL, self::REGISTRATION, self::CONTACT];

    /** Seconds between two e-mails of the same kind to the same member. */
    public const int WINDOW = 900;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private JobQueue $queue,
        private PermissionHolders $holders,
        private LocaleNegotiator $locales,
    ) {
    }

    /**
     * The kinds a member may choose: those whose work they may do.
     *
     * @return list<string>
     */
    public function choices(int $userId): array
    {
        return array_values(array_filter(self::KINDS, fn (string $kind): bool => $this->holders->holds($userId, self::right($kind))));
    }

    /** A report was filed, or filed again after it was closed. */
    public function reportOpened(int $reportId, string $title, int $nodeId, int $reporterId, string $reporterName): void
    {
        $rights = $nodeId === 0 ? [Permission::ModHandleReports] : [Permission::ModHandleReports, Permission::ViewNode, Permission::ViewThreads];
        $this->notify(self::REPORT, $this->holders->userIds($rights, $nodeId === 0 ? null : $nodeId), $reporterId, [
            'title' => $title,
            'actor' => $reporterName,
            'url' => absolute_route('mod.report', ['id' => $reportId]),
        ]);
    }

    /** A new thread or reply waits for approval. */
    public function contentHeld(int $nodeId, string $title, int $authorId, string $authorName): void
    {
        $rights = [Permission::ModApprove, Permission::ViewNode, Permission::ViewThreads, Permission::ViewOthersThreads];
        $this->notify(self::APPROVAL, $this->holders->userIds($rights, $nodeId), $authorId, [
            'title' => $title,
            'actor' => $authorName,
            'url' => absolute_route('mod.approvals'),
        ]);
    }

    /** Someone wrote to the team through the contact form. */
    public function contactReceived(int $messageId, string $subject, int $senderId, string $senderName): void
    {
        $this->notify(self::CONTACT, $this->holders->userIds(Permission::ModHandleContact), $senderId, [
            'title' => $subject,
            'actor' => $senderName,
            'url' => absolute_route('mod.contact.show', ['id' => $messageId]),
        ]);
    }

    /** A new account waits for approval. */
    public function registrationWaiting(User $member): void
    {
        $this->notify(self::REGISTRATION, $this->holders->userIds(Permission::ModApproveRegistrations), $member->id, [
            'title' => $member->username,
            'actor' => $member->username,
            'url' => absolute_route('mod.registrations'),
        ]);
    }

    /**
     * Sends the summaries that waited out their quarter hour (the cron task).
     *
     * @return int how many were sent
     */
    public function sendSummaries(): int
    {
        $now = $this->clock->timestamp();
        $sent = 0;
        foreach ($this->db->select(
            'SELECT s.user_id, s.kind, s.last_sent_at, s.pending, s.pending_since, u.username, u.email, u.locale, u.timezone, u.email_verified_at, u.email_unreachable_at, u.staff_emails
             FROM staff_alert_state s INNER JOIN users u ON u.id = s.user_id
             WHERE s.pending > 0 AND s.last_sent_at <= ? ORDER BY s.last_sent_at LIMIT 500',
            [$now - self::WINDOW],
        ) as $row) {
            if (!$this->claim((int) $row['user_id'], (string) $row['kind'], (int) $row['last_sent_at'], (int) $row['pending'], $now)) {
                continue;
            }
            // Someone who no longer wants these, or may no longer act on them, is spared the summary.
            if ($this->wants($row, (string) $row['kind']) && $this->holders->holds((int) $row['user_id'], self::right((string) $row['kind']))) {
                $this->summary($row, (string) $row['kind'], (int) $row['pending'], (int) $row['pending_since']);
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * @param list<int> $recipientIds members who may act on it
     * @param array{title: string, actor: string, url: string} $item
     */
    private function notify(string $kind, array $recipientIds, int $exceptUserId, array $item): void
    {
        $recipientIds = array_values(array_diff($recipientIds, [$exceptUserId]));
        if ($recipientIds === []) {
            return;
        }
        $now = $this->clock->timestamp();
        foreach ($this->db->select(
            'SELECT id AS user_id, username, email, locale, timezone, email_verified_at, email_unreachable_at, staff_emails FROM users WHERE id IN (?) AND staff_emails <> ?',
            [$recipientIds, ''],
        ) as $user) {
            if (!$this->wants($user, $kind)) {
                continue;
            }
            $userId = (int) $user['user_id'];
            $this->db->insertIgnore('staff_alert_state', ['user_id' => $userId, 'kind' => $kind, 'last_sent_at' => 0, 'pending' => 0, 'pending_since' => 0], ['user_id', 'kind']);
            $state = $this->db->first('SELECT last_sent_at, pending, pending_since FROM staff_alert_state WHERE user_id = ? AND kind = ?', [$userId, $kind]);
            if ($state !== null && (int) $state['last_sent_at'] <= $now - self::WINDOW && $this->claim($userId, $kind, (int) $state['last_sent_at'], (int) $state['pending'], $now)) {
                $waiting = (int) $state['pending'];
                if ($waiting === 0) {
                    $this->single($user, $kind, $item);
                } else {
                    $this->summary($user, $kind, $waiting + 1, (int) $state['pending_since']);
                }
                continue;
            }
            $this->db->execute(
                'UPDATE staff_alert_state SET pending_since = CASE WHEN pending = 0 THEN ? ELSE pending_since END, pending = pending + 1 WHERE user_id = ? AND kind = ?',
                [$now, $userId, $kind],
            );
        }
    }

    /**
     * Takes the turn to e-mail about what was counted; false when another
     * request took it first, or counted one more meanwhile. What was counted
     * is then still there for the next e-mail, so nothing goes missing.
     */
    private function claim(int $userId, string $kind, int $lastSentAt, int $pending, int $now): bool
    {
        return $this->db->execute(
            'UPDATE staff_alert_state SET last_sent_at = ?, pending = 0, pending_since = 0 WHERE user_id = ? AND kind = ? AND last_sent_at = ? AND pending = ?',
            [$now, $userId, $kind, $lastSentAt, $pending],
        ) > 0;
    }

    /**
     * @param array<string, scalar|null> $user
     */
    private function wants(array $user, string $kind): bool
    {
        // An address that is not confirmed yet may not be the member's; one that does not work helps nobody.
        return in_array($kind, explode(',', (string) $user['staff_emails']), true)
            && (string) $user['email'] !== '' && (int) $user['email_verified_at'] > 0 && (int) $user['email_unreachable_at'] === 0;
    }

    /**
     * @param array<string, scalar|null> $user
     * @param array{title: string, actor: string, url: string} $item
     */
    private function single(array $user, string $kind, array $item): void
    {
        $this->send($user, "emails.staff_{$kind}_subject", ['title' => $item['title']], [
            'kind' => $kind,
            'count' => 1,
            'since' => 0,
            'title' => $item['title'],
            'actor' => $item['actor'],
            'url' => $item['url'],
        ]);
    }

    /**
     * @param array<string, scalar|null> $user
     */
    private function summary(array $user, string $kind, int $count, int $since): void
    {
        $this->send($user, "emails.staff_{$kind}_summary_subject", ['count' => $count], [
            'kind' => $kind,
            'count' => $count,
            'since' => $since,
            'title' => '',
            'actor' => '',
            'url' => match ($kind) {
                self::REPORT => absolute_route('mod.reports'),
                self::REGISTRATION => absolute_route('mod.registrations'),
                self::CONTACT => absolute_route('mod.contact.index'),
                default => absolute_route('mod.approvals'),
            },
        ]);
    }

    /**
     * @param array<string, scalar|null> $user
     * @param array<string, scalar> $subjectArguments
     * @param array<string, scalar> $data
     */
    private function send(array $user, string $subjectKey, array $subjectArguments, array $data): void
    {
        SendMail::queue(
            $this->queue,
            (string) $user['email'],
            (string) $user['username'],
            $this->locales->forMember((string) $user['locale']),
            $subjectKey,
            $subjectArguments,
            'staff_alert',
            [...$data, 'recipient' => (string) $user['username'], 'settingsUrl' => absolute_route('account.preferences', [], [], 'staff-emails')],
            timezone: (string) $user['timezone'],
        );
    }

    private static function right(string $kind): Permission
    {
        return match ($kind) {
            self::REPORT => Permission::ModHandleReports,
            self::APPROVAL => Permission::ModApprove,
            self::CONTACT => Permission::ModHandleContact,
            default => Permission::ModApproveRegistrations,
        };
    }
}
