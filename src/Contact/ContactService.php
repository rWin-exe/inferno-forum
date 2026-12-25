<?php

declare(strict_types=1);

namespace Inferno\Contact;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Clock;
use Inferno\Moderation\StaffAlerts;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionHolders;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;

/**
 * The contact form and the team's inbox behind it.
 *
 * Guests and members write to the team; whoever may handle contact messages
 * reads them under Moderation, notes things among themselves, hands a
 * message to one of them, and replies by e-mail from the board's address.
 * The sender never learns who on the team replied. Nothing is ever sent to
 * the address a guest typed except those replies, so the form cannot be used
 * to make the board e-mail strangers.
 *
 * Closed messages are removed after the days the board keeps them; open ones
 * stay until someone closes them.
 */
final readonly class ContactService
{
    /** Who may use the form. */
    public const array MODES = ['everyone', 'members', 'off'];

    /** The lists of the inbox: open ones, those handed to the visitor, those handed to nobody, and closed ones. */
    public const array FILTERS = ['open', 'mine', 'unassigned', 'closed'];

    public const int NAME_MAX = 100;
    public const int SUBJECT_MAX = 150;
    public const int MESSAGE_MAX = 5000;
    public const int REPLY_MAX = 10000;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private PermissionHolders $holders,
        private StaffAlerts $staffAlerts,
        private JobQueue $queue,
        private LocaleNegotiator $locales,
    ) {
    }

    public function mode(): string
    {
        $mode = $this->settings->string(Setting::ContactForm);
        return in_array($mode, self::MODES, true) ? $mode : 'everyone';
    }

    /** Whether the visitor may write to the team: banned members too, so that they can ask why. */
    public function availableTo(Visitor $visitor): bool
    {
        return match ($this->mode()) {
            'everyone' => true,
            'members' => !$visitor->isGuest,
            default => false,
        };
    }

    /**
     * Files a message. A member writes under their name and account address;
     * a guest gives both.
     *
     * @throws ValidationException
     */
    public function send(Visitor $visitor, string $name, string $email, string $subject, string $message, string $locale): ContactMessage
    {
        if ($visitor->user !== null) {
            $name = $visitor->user->username;
            $email = $visitor->user->email;
        }
        $name = mb_substr(Str::clean(trim($name)), 0, self::NAME_MAX);
        $subject = mb_substr(Str::clean(trim($subject)), 0, self::SUBJECT_MAX);
        $message = mb_substr(Str::clean(trim($message)), 0, self::MESSAGE_MAX);
        $errors = array_filter([
            'name' => $name === '' ? 'validation.required' : null,
            'subject' => $subject === '' ? 'validation.required' : null,
            'message' => $message === '' ? 'validation.required' : null,
            'email' => $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false ? 'validation.email' : null,
        ]);
        if ($errors !== []) {
            throw new ValidationException(array_map(static fn (string $key): string => Runtime::translator()->get($key), $errors));
        }
        $now = $this->clock->timestamp();
        $id = $this->db->insert('contact_messages', [
            'user_id' => $visitor->user->id ?? 0,
            'name' => $name,
            'email' => mb_substr($email, 0, 254),
            'subject' => $subject,
            'message' => $message,
            'ip' => $visitor->ip,
            'locale' => $locale,
            'state' => 'open',
            'created_at' => $now,
            'last_activity_at' => $now,
        ]);
        $this->staffAlerts->contactReceived($id, $subject, $visitor->user->id ?? 0, $name);
        return $this->find($id) ?? throw new \LogicException('The contact message just saved is gone.');
    }

    public function find(int $id): ?ContactMessage
    {
        $row = $this->db->first('SELECT * FROM contact_messages WHERE id = ?', [$id]);
        return $row === null ? null : ContactMessage::fromRow($row);
    }

    /**
     * @return list<ContactMessage>
     */
    public function list(Visitor $visitor, string $filter, int $limit = 30, int $offset = 0): array
    {
        [$where, $params] = $this->filterSql($visitor, $filter);
        $order = $filter === 'closed' ? 'closed_at DESC, id DESC' : 'last_activity_at DESC, id DESC';
        return array_map(ContactMessage::fromRow(...), $this->db->select(
            "SELECT * FROM contact_messages WHERE {$where} ORDER BY {$order} LIMIT ? OFFSET ?",
            [...$params, $limit, $offset],
        ));
    }

    public function count(Visitor $visitor, string $filter = 'open'): int
    {
        [$where, $params] = $this->filterSql($visitor, $filter);
        return Value::int($this->db->scalar("SELECT COUNT(*) FROM contact_messages WHERE {$where}", $params));
    }

    /**
     * @return list<ContactEntry>
     */
    public function entries(int $messageId): array
    {
        return array_map(ContactEntry::fromRow(...), $this->db->select('SELECT * FROM contact_entries WHERE message_id = ? ORDER BY created_at, id', [$messageId]));
    }

    /**
     * Earlier messages from the same member or address, newest first.
     *
     * @return list<ContactMessage>
     */
    public function others(ContactMessage $message, int $limit = 10): array
    {
        [$where, $params] = $message->userId > 0 ? ['user_id = ?', [$message->userId]] : ['user_id = 0 AND email = ?', [$message->email]];
        return array_map(ContactMessage::fromRow(...), $this->db->select(
            "SELECT * FROM contact_messages WHERE {$where} AND id <> ? ORDER BY id DESC LIMIT " . max(1, $limit),
            [...$params, $message->id],
        ));
    }

    /**
     * E-mails a reply from the board's address, in the sender's language, and
     * keeps it with the message. With $close the message is closed as well.
     */
    public function reply(Visitor $staff, ContactMessage $message, string $body, bool $close): void
    {
        $member = $staff->requireMember();
        $body = mb_substr(Str::clean(trim($body)), 0, self::REPLY_MAX);
        if ($body === '') {
            throw new ValidationException(['reply' => Runtime::translator()->get('validation.required')]);
        }
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($member, $message, $body, $close, $now): void {
            $this->entry($db, $message->id, $member->id, $member->username, 'reply', $body, $now);
            $db->update('contact_messages', ['replied_at' => $now, 'last_activity_at' => $now], ['id' => $message->id]);
            if ($close && $message->isOpen) {
                $this->close($db, $message->id, $member->id, $member->username, $now);
            }
        });
        SendMail::queue(
            $this->queue,
            $message->email,
            $message->name,
            $this->locales->forMember($message->locale),
            'emails.contact_reply_subject',
            ['subject' => $message->subject],
            'contact_reply',
            [
                'name' => $message->name, 'reply' => $body, 'subject' => $message->subject, 'original' => $message->message,
                'sentAt' => $message->createdAt, 'board' => $this->settings->string(Setting::BoardTitle),
            ],
        );
    }

    /** A note for the team only; the sender never sees it. */
    public function note(Visitor $staff, ContactMessage $message, string $body): void
    {
        $member = $staff->requireMember();
        $body = mb_substr(Str::clean(trim($body)), 0, self::REPLY_MAX);
        if ($body === '') {
            throw new ValidationException(['note' => Runtime::translator()->get('validation.required')]);
        }
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($member, $message, $body, $now): void {
            $this->entry($db, $message->id, $member->id, $member->username, 'note', $body, $now);
            $db->update('contact_messages', ['last_activity_at' => $now], ['id' => $message->id]);
        });
    }

    /** Closes the message, or opens it again. */
    public function setOpen(Visitor $staff, ContactMessage $message, bool $open): void
    {
        $member = $staff->requireMember();
        if ($open === $message->isOpen) {
            return;
        }
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($member, $message, $open, $now): void {
            if ($open) {
                $db->update('contact_messages', ['state' => 'open', 'closed_at' => 0, 'closed_by_user_id' => 0, 'last_activity_at' => $now], ['id' => $message->id]);
                $this->entry($db, $message->id, $member->id, $member->username, 'reopened', null, $now);
            } else {
                $this->close($db, $message->id, $member->id, $member->username, $now);
            }
        });
    }

    /**
     * The team members a message can be handed to.
     *
     * @return list<UserSummary>
     */
    public function handlers(): array
    {
        return $this->holders->summaries(Permission::ModHandleContact);
    }

    /**
     * Hands the message to a team member, or to nobody with 0.
     *
     * @return bool whether anything changed (false when someone else changed it first)
     * @throws ValidationException when the member may not handle contact messages
     */
    public function assign(Visitor $by, ContactMessage $message, int $assigneeId): bool
    {
        $member = $by->requireMember();
        if ($assigneeId === $message->assignedUserId) {
            return false;
        }
        $assignee = null;
        if ($assigneeId !== 0) {
            $assignee = array_find($this->handlers(), static fn (UserSummary $handler): bool => $handler->id === $assigneeId);
            if ($assignee === null) {
                throw new ValidationException(['assignee' => Runtime::translator()->get('moderation.assignee_invalid')]);
            }
        }
        $now = $this->clock->timestamp();
        return $this->db->transaction(function (Connection $db) use ($member, $message, $assignee, $now): bool {
            // Two people taking the same message at once: the first one keeps it.
            if ($db->execute(
                'UPDATE contact_messages SET assigned_user_id = ?, assigned_at = ?, last_activity_at = ? WHERE id = ? AND assigned_user_id = ?',
                [$assignee->id ?? 0, $assignee === null ? 0 : $now, $now, $message->id, $message->assignedUserId],
            ) === 0) {
                return false;
            }
            $db->insert('contact_entries', [
                'message_id' => $message->id,
                'user_id' => $member->id,
                'username' => $member->username,
                'kind' => $assignee === null ? 'unassigned' : 'assigned',
                'body' => null,
                'assigned_user_id' => $assignee->id ?? 0,
                'assigned_username' => $assignee->username ?? '',
                'created_at' => $now,
            ]);
            return true;
        });
    }

    /** Removes a message and everything about it, such as spam. */
    public function delete(ContactMessage $message): void
    {
        $this->db->transaction(static function (Connection $db) use ($message): void {
            $db->execute('DELETE FROM contact_entries WHERE message_id = ?', [$message->id]);
            $db->execute('DELETE FROM contact_messages WHERE id = ?', [$message->id]);
        });
    }

    /**
     * Removes closed messages once the board no longer keeps them (cron);
     * 0 days keeps them.
     *
     * @return int messages removed
     */
    public function prune(): int
    {
        $days = $this->settings->int(Setting::ContactRetentionDays);
        if ($days === 0) {
            return 0;
        }
        $ids = Value::ints($this->db->column(
            "SELECT id FROM contact_messages WHERE state = 'closed' AND closed_at < ? ORDER BY id LIMIT 1000",
            [$this->clock->timestamp() - $days * 86_400],
        ));
        if ($ids === []) {
            return 0;
        }
        return $this->db->transaction(static function (Connection $db) use ($ids): int {
            $db->execute('DELETE FROM contact_entries WHERE message_id IN (?)', [$ids]);
            return $db->execute('DELETE FROM contact_messages WHERE id IN (?)', [$ids]);
        });
    }

    private function close(Connection $db, int $messageId, int $userId, string $username, int $now): void
    {
        $db->update('contact_messages', ['state' => 'closed', 'closed_at' => $now, 'closed_by_user_id' => $userId, 'last_activity_at' => $now], ['id' => $messageId]);
        $this->entry($db, $messageId, $userId, $username, 'closed', null, $now);
    }

    private function entry(Connection $db, int $messageId, int $userId, string $username, string $kind, ?string $body, int $now): void
    {
        $db->insert('contact_entries', [
            'message_id' => $messageId,
            'user_id' => $userId,
            'username' => $username,
            'kind' => $kind,
            'body' => $body,
            'created_at' => $now,
        ]);
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function filterSql(Visitor $visitor, string $filter): array
    {
        if (!$visitor->can(Permission::ModHandleContact)) {
            return ['1 = 0', []];
        }
        return match ($filter) {
            'mine' => ["state = 'open' AND assigned_user_id = ?", [$visitor->id]],
            'unassigned' => ["state = 'open' AND assigned_user_id = 0", []],
            'closed' => ["state = 'closed'", []],
            default => ["state = 'open'", []],
        };
    }
}
