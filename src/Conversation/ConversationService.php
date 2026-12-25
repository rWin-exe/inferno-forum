<?php

declare(strict_types=1);

namespace Inferno\Conversation;

use Inferno\Attachment\Attachment;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\PostAuthor;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Push\PushService;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\FloodCheck;
use Inferno\User\IgnoreService;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;
use Time\Duration;

/**
 * Private, multi-participant conversations.
 *
 * Only active participants can read a conversation; staff cannot browse
 * them. Each participant row carries its own unread flag, and the unread
 * badge is counted from those flags (indexed) rather than kept in a
 * denormalised counter, so concurrent replies and reads cannot make it
 * drift.
 */
final readonly class ConversationService
{
    /** Maximum number of active participants, the starter included. */
    public const int MAX_PARTICIPANTS = 11;

    /** What attachments and reports call a message. */
    public const string CONTENT_TYPE = 'conversation_message';

    /** New conversations a member may start per hour (flood control). */
    private const int STARTS_PER_HOUR = 10;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private MessageRenderer $renderer,
        private UserRepository $users,
        private RateLimiter $limiter,
        private Settings $settings,
        private IgnoreService $ignores,
        private PushService $push,
        private FloodCheck $flood,
        private AttachmentService $attachments,
    ) {
    }

    /**
     * @param list<string> $recipientNames
     * @param string $attachmentKey what the files uploaded for the message wait under, '' without any
     */
    public function start(Visitor $visitor, array $recipientNames, string $title, string $message, string $attachmentKey = ''): int
    {
        $starter = $visitor->requireMember();
        $visitor->authorize(Permission::StartConversations);
        $title = Str::squish(Str::clean($title, multiline: false));
        $message = Str::clean($message);
        $errors = [];

        $titleLength = Str::length($title);
        if ($titleLength < 2) {
            $errors['title'] = $this->t('validation.min_length', ['min' => 2]);
        } elseif ($titleLength > 150) {
            $errors['title'] = $this->t('validation.max_length', ['max' => 150]);
        }
        $this->validateMessage($message, $errors);
        $recipients = $this->resolveRecipients($visitor, $recipientNames, $errors);
        if (count($recipients) > self::MAX_PARTICIPANTS - 1) {
            $errors['recipients'] = $this->t('conversations.too_many', ['max' => self::MAX_PARTICIPANTS - 1]);
        } elseif ($recipients === [] && !isset($errors['recipients'])) {
            $errors['recipients'] = $this->t('conversations.need_recipient');
        }
        if ($errors !== []) {
            throw new ValidationException($errors, ['title' => $title, 'message' => $message, 'recipients' => implode(', ', $recipientNames)]);
        }

        $this->flood->pass($visitor, $starter);
        if (!$visitor->can(Permission::BypassFloodCheck)) {
            $wait = $this->limiter->hit(RateLimiter::bucket('conversation', (string) $starter->id), self::STARTS_PER_HOUR, Duration::fromHours(1));
            if ($wait !== null) {
                throw new TooManyRequestsException($wait, $this->t('conversations.too_many_started'));
            }
        }

        $attachmentKey = $this->mayAttach($visitor) ? $attachmentKey : '';
        $html = $this->renderer->render($message, $this->attachments->pending($attachmentKey, $starter->id))->html;
        $now = $this->clock->timestamp();

        return $this->db->transaction(function (Connection $db) use ($starter, $recipients, $title, $message, $html, $now, $visitor, $attachmentKey): int {
            $conversationId = $db->insert('conversations', [
                'title' => $title,
                'starter_user_id' => $starter->id,
                'starter_username' => $starter->username,
                'created_at' => $now,
                'participant_count' => count($recipients) + 1,
                'last_message_at' => $now,
                'last_message_user_id' => $starter->id,
                'last_message_username' => $starter->username,
            ]);
            $messageId = $this->insertMessage($conversationId, $starter, $message, $html, $now, $visitor->ip, $attachmentKey);
            $db->update('conversations', ['first_message_id' => $messageId, 'last_message_id' => $messageId], ['id' => $conversationId]);

            $rows = [$this->participantRow($conversationId, $starter->id, $now, unread: false)];
            foreach ($recipients as $recipient) {
                $rows[] = $this->participantRow($conversationId, $recipient->id, $now, unread: true);
            }
            $db->insertMany('conversation_participants', $rows);
            $db->update('users', ['last_post_at' => $now], ['id' => $starter->id]);
            $this->push->messageSent(array_values(array_map(static fn (User $recipient): int => $recipient->id, $recipients)), $messageId);
            return $conversationId;
        });
    }

    public function reply(Visitor $visitor, Conversation $conversation, string $message, string $attachmentKey = ''): Message
    {
        $user = $visitor->requireMember();
        $visitor->authorize(Permission::ReplyConversations);
        if (!$this->canReply($visitor, $conversation)) {
            throw new ForbiddenException($this->t('conversations.closed'));
        }
        $message = Str::clean($message);
        $errors = [];
        $this->validateMessage($message, $errors);
        if ($errors !== []) {
            throw new ValidationException($errors, ['message' => $message]);
        }
        $this->flood->pass($visitor, $user);

        $attachmentKey = $this->mayAttach($visitor) ? $attachmentKey : '';
        $html = $this->renderer->render($message, $this->attachments->pending($attachmentKey, $user->id))->html;
        $now = $this->clock->timestamp();

        $messageId = $this->db->transaction(function (Connection $db) use ($conversation, $user, $message, $html, $now, $visitor, $attachmentKey): int {
            $messageId = $this->insertMessage($conversation->id, $user, $message, $html, $now, $visitor->ip, $attachmentKey);
            $db->execute(
                'UPDATE conversations SET reply_count = reply_count + 1, last_message_id = ?, last_message_at = ?,
                    last_message_user_id = ?, last_message_username = ? WHERE id = ?',
                [$messageId, $now, $user->id, $user->username, $conversation->id],
            );
            // Everyone else sees it as unread; members who left without
            // ignoring future messages get the conversation back.
            $db->execute(
                'UPDATE conversation_participants SET state = ?, is_unread = CASE WHEN user_id = ? THEN 0 ELSE 1 END, last_message_at = ?
                 WHERE conversation_id = ? AND state IN (?)',
                [ParticipantState::Active->value, $user->id, $now, $conversation->id, [ParticipantState::Active->value, ParticipantState::Left->value]],
            );
            $db->update('users', ['last_post_at' => $now], ['id' => $user->id]);
            $this->push->messageSent(array_map(intval(...), $db->column(
                'SELECT user_id FROM conversation_participants WHERE conversation_id = ? AND user_id <> ? AND state = ?',
                [$conversation->id, $user->id, ParticipantState::Active->value],
            )), $messageId);
            return $messageId;
        });

        return $this->findMessage($messageId) ?? throw new \LogicException('Message vanished after insert.');
    }

    /**
     * Adds members to an open conversation. Only the starter may invite.
     *
     * @param list<string> $names
     * @return int number of members added
     */
    public function invite(Visitor $visitor, Conversation $conversation, array $names): int
    {
        $visitor->requireMember();
        if (!$this->canInvite($visitor, $conversation)) {
            throw new ForbiddenException();
        }
        $current = [];
        foreach ($conversation->participants as $participant) {
            $current[$participant->user->id] = $participant->state;
        }
        $errors = [];
        $invitees = $this->resolveRecipients($visitor, $names, $errors);
        foreach ($invitees as $id => $invitee) {
            if (($current[$id] ?? null) === ParticipantState::Active) {
                unset($invitees[$id]);
            } elseif (($current[$id] ?? null) === ParticipantState::LeftPermanently) {
                $errors['recipients'] = $this->t('conversations.left_permanently', ['name' => $invitee->username]);
            }
        }
        $room = self::MAX_PARTICIPANTS - count($conversation->activeParticipants);
        if (count($invitees) > $room) {
            $errors['recipients'] = $this->t('conversations.too_many', ['max' => self::MAX_PARTICIPANTS - 1]);
        } elseif ($invitees === [] && !isset($errors['recipients'])) {
            $errors['recipients'] = $this->t('conversations.need_recipient');
        }
        if ($errors !== []) {
            throw new ValidationException($errors, ['recipients' => implode(', ', $names)]);
        }

        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($conversation, $invitees, $current, $now): void {
            $new = [];
            foreach ($invitees as $id => $invitee) {
                if (isset($current[$id])) {
                    $db->execute(
                        'UPDATE conversation_participants SET state = ?, is_unread = 1, last_message_at = ? WHERE conversation_id = ? AND user_id = ?',
                        [ParticipantState::Active->value, $now, $conversation->id, $id],
                    );
                } else {
                    $new[] = $this->participantRow($conversation->id, $id, $now, unread: true);
                }
            }
            $db->insertMany('conversation_participants', $new);
            $db->execute('UPDATE conversations SET participant_count = participant_count + ? WHERE id = ?', [count($new), $conversation->id]);
        });
        return count($invitees);
    }

    public function setOpen(Visitor $visitor, Conversation $conversation, bool $open): void
    {
        if (!$conversation->isStarter($visitor->id) || !$conversation->isActiveParticipant) {
            throw new ForbiddenException();
        }
        $this->db->update('conversations', ['is_open' => $open], ['id' => $conversation->id]);
    }

    /**
     * Marks the conversation read if the member has seen its newest message.
     * Passing the newest message time actually shown (not "now") keeps a
     * reply that arrives while the page renders unread.
     */
    public function markRead(Conversation $conversation, int $userId, int $seenUpTo): bool
    {
        return $conversation->isUnread && $this->db->execute(
            'UPDATE conversation_participants SET is_unread = 0, last_read_at = ?
             WHERE conversation_id = ? AND user_id = ? AND last_message_at <= ?',
            [$seenUpTo, $conversation->id, $userId, $seenUpTo],
        ) > 0;
    }

    public function markUnread(Conversation $conversation, int $userId): void
    {
        $this->db->execute(
            'UPDATE conversation_participants SET is_unread = 1 WHERE conversation_id = ? AND user_id = ? AND state = ?',
            [$conversation->id, $userId, ParticipantState::Active->value],
        );
    }

    /**
     * Removes the conversation from the member's list. With $ignoreFuture
     * new messages do not bring it back. When nobody is left, the
     * conversation is deleted, unless a report about it is still open.
     */
    public function leave(Conversation $conversation, int $userId, bool $ignoreFuture): void
    {
        $state = $ignoreFuture ? ParticipantState::LeftPermanently : ParticipantState::Left;
        $files = $this->db->transaction(function (Connection $db) use ($conversation, $userId, $state): array {
            $db->execute(
                'UPDATE conversation_participants SET state = ?, is_unread = 0 WHERE conversation_id = ? AND user_id = ?',
                [$state->value, $conversation->id, $userId],
            );
            $remaining = (int) $db->scalar(
                'SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ? AND state = ?',
                [$conversation->id, ParticipantState::Active->value],
            );
            return $remaining === 0 && !$this->hasOpenReport($conversation->id) ? $this->purge($db, $conversation->id) : [];
        });
        $this->attachments->discard($files);
    }

    /**
     * Deletes the conversations everyone has left whose reports are closed by now.
     *
     * @return int conversations deleted
     */
    public function pruneAbandoned(): int
    {
        $count = 0;
        foreach ($this->db->ints(
            'SELECT c.id FROM conversations c WHERE NOT EXISTS (SELECT 1 FROM conversation_participants p WHERE p.conversation_id = c.id AND p.state = ?) ORDER BY c.id',
            [ParticipantState::Active->value],
        ) as $id) {
            if (!$this->hasOpenReport($id)) {
                $this->attachments->discard($this->db->transaction(fn (Connection $db): array => $this->purge($db, $id)));
                $count++;
            }
        }
        return $count;
    }

    /**
     * Deletes, for everyone in them, the conversations a member started that
     * nobody else wrote in: what a spam account sends.
     *
     * @return int conversations deleted
     */
    public function removeUnansweredBy(int $userId): int
    {
        $ids = array_map(intval(...), $this->db->column(
            'SELECT c.id FROM conversations c WHERE c.starter_user_id = ?
               AND NOT EXISTS (SELECT 1 FROM conversation_messages m WHERE m.conversation_id = c.id AND m.user_id <> ?)',
            [$userId, $userId],
        ));
        foreach ($ids as $id) {
            $this->attachments->discard($this->db->transaction(fn (Connection $db): array => $this->purge($db, $id)));
        }
        return count($ids);
    }

    public function mayAttach(Visitor $visitor): bool
    {
        return $visitor->can(Permission::AttachInConversations);
    }

    /**
     * The files of messages.
     *
     * @param list<Message> $messages
     * @return array<int, list<Attachment>> message id => its files
     */
    public function files(array $messages): array
    {
        $with = array_values(array_filter($messages, static fn (Message $message): bool => $message->attachCount > 0));
        return $this->attachments->forContent(self::CONTENT_TYPE, array_map(static fn (Message $message): int => $message->id, $with));
    }

    /** Whether the visitor may open the files of a message: who takes part in the conversation, and who handles a report about it. */
    public function canOpenFiles(Visitor $visitor, int $messageId): bool
    {
        return $this->db->scalar(
            'SELECT 1 FROM conversation_messages m INNER JOIN conversation_participants p ON p.conversation_id = m.conversation_id
             WHERE m.id = ? AND p.user_id = ? AND p.state = ?',
            [$messageId, $visitor->id, ParticipantState::Active->value],
        ) !== null || ($visitor->can(Permission::ModHandleReports) && $this->db->scalar(
            'SELECT 1 FROM reports WHERE content_type = ? AND content_id = ?',
            [self::CONTENT_TYPE, $messageId],
        ) !== null);
    }

    /** Whether members may take a file out of what they wrote: not while the team looks into the message. */
    public function canRemoveFile(Visitor $visitor, Attachment $file): bool
    {
        return $visitor->id > 0 && $file->userId === $visitor->id && $file->contentType === self::CONTENT_TYPE
            && $this->db->scalar(
                'SELECT 1 FROM reports WHERE content_type = ? AND content_id = ? AND state = ?',
                [self::CONTENT_TYPE, $file->contentId, 'open'],
            ) === null;
    }

    /** Takes a file out of a message, so its uploader gets the space back. The text stays as it was. */
    public function removeFile(Attachment $file): void
    {
        $this->attachments->delete($file);
        $message = $file->contentType === self::CONTENT_TYPE ? $this->findMessage($file->contentId) : null;
        if ($message !== null) {
            $left = $this->attachments->forContent(self::CONTENT_TYPE, [$message->id])[$message->id] ?? [];
            $this->db->update('conversation_messages', [
                'message_html' => $this->renderer->render($message->message, $left)->html,
                'render_version' => $this->renderer->version(),
                'attach_count' => count($left),
            ], ['id' => $message->id]);
        }
    }

    public function canReply(Visitor $visitor, Conversation $conversation): bool
    {
        return $conversation->isActiveParticipant
            && ($conversation->isOpen || $conversation->isStarter($visitor->id))
            && $visitor->can(Permission::ReplyConversations);
    }

    public function canInvite(Visitor $visitor, Conversation $conversation): bool
    {
        return $conversation->isStarter($visitor->id) && $conversation->isOpen && $conversation->isActiveParticipant
            && count($conversation->activeParticipants) < self::MAX_PARTICIPANTS;
    }

    /**
     * The conversation as seen by one member, or null if they never took part.
     */
    public function find(int $id, int $userId): ?Conversation
    {
        if ($userId <= 0) {
            return null;
        }
        $row = $this->db->first(
            'SELECT c.*, p.state AS participant_state, p.is_unread AS participant_unread, p.last_read_at AS participant_last_read_at, p.is_starred AS participant_starred, p.folder_id AS participant_folder
             FROM conversations c INNER JOIN conversation_participants p ON p.conversation_id = c.id AND p.user_id = ?
             WHERE c.id = ?',
            [$userId, $id],
        );
        return $row === null ? null : Conversation::fromRow($row, $this->participants([(int) $row['id']])[(int) $row['id']] ?? []);
    }

    /**
     * @param string $filter "all", "unread" or "starred"
     * @return array{items: list<Conversation>, total: int}
     */
    public function listFor(int $userId, int $page, int $perPage, string $filter = 'all', ?int $folderId = null): array
    {
        $where = 'p.user_id = ? AND p.state = ?' . match ($filter) {
            'unread' => ' AND p.is_unread = 1',
            'starred' => ' AND p.is_starred = 1',
            default => '',
        };
        $params = [$userId, ParticipantState::Active->value];
        if ($folderId !== null) {
            $where .= ' AND p.folder_id = ?';
            $params[] = $folderId;
        }
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM conversation_participants p WHERE {$where}", $params);
        $rows = $this->db->select(
            "SELECT c.*, p.state AS participant_state, p.is_unread AS participant_unread, p.last_read_at AS participant_last_read_at, p.is_starred AS participant_starred, p.folder_id AS participant_folder
             FROM conversation_participants p INNER JOIN conversations c ON c.id = p.conversation_id
             WHERE {$where} ORDER BY p.last_message_at DESC, c.id DESC LIMIT ? OFFSET ?",
            [...$params, $perPage, ($page - 1) * $perPage],
        );
        $participants = $this->participants(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        return [
            'items' => array_map(static fn (array $r): Conversation => Conversation::fromRow($r, $participants[(int) $r['id']] ?? []), $rows),
            'total' => $total,
        ];
    }

    /** Stars or unstars a conversation for one of its members; the others never see it. */
    public function setStarred(Conversation $conversation, int $userId, bool $starred): void
    {
        $this->db->update('conversation_participants', ['is_starred' => $starred], ['conversation_id' => $conversation->id, 'user_id' => $userId]);
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->db->scalar(
            'SELECT COUNT(*) FROM conversation_participants WHERE user_id = ? AND is_unread = 1 AND state = ?',
            [$userId, ParticipantState::Active->value],
        );
    }

    /**
     * @return list<Message>
     */
    public function messages(Conversation $conversation, int $page, int $perPage): array
    {
        $rows = $this->db->select(
            $this->messageSelect() . ' WHERE m.conversation_id = ? ORDER BY m.created_at, m.id LIMIT ? OFFSET ?',
            [$conversation->id, $perPage, ($page - 1) * $perPage],
        );
        return $this->freshen(array_map($this->hydrateMessage(...), $rows));
    }

    /**
     * Messages after one the member has on the screen, oldest first.
     *
     * @return list<Message>
     */
    public function newerThan(Conversation $conversation, int $messageId, int $limit): array
    {
        return $this->freshen(array_map($this->hydrateMessage(...), $this->db->select(
            $this->messageSelect() . ' WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.created_at, m.id LIMIT ?',
            [$conversation->id, $messageId, $limit],
        )));
    }

    public function findMessage(int $id): ?Message
    {
        $row = $this->db->first($this->messageSelect() . ' WHERE m.id = ?', [$id]);
        return $row === null ? null : $this->freshen([$this->hydrateMessage($row)])[0];
    }

    /** The first message newer than the member's last visit, else the latest one. */
    public function firstUnreadMessageId(Conversation $conversation): int
    {
        $id = $this->db->scalar(
            'SELECT id FROM conversation_messages WHERE conversation_id = ? AND created_at > ? ORDER BY created_at, id LIMIT 1',
            [$conversation->id, $conversation->viewerLastReadAt],
        );
        return $id !== null ? (int) $id : $conversation->lastMessageId;
    }

    /** Zero-based position of a message within its conversation. */
    public function position(Message $message): int
    {
        return (int) $this->db->scalar(
            'SELECT COUNT(*) FROM conversation_messages WHERE conversation_id = ? AND (created_at < ? OR (created_at = ? AND id < ?))',
            [$message->conversationId, $message->createdAt, $message->createdAt, $message->id],
        );
    }

    /**
     * @param list<string> $names
     * @param array<string, string> $errors
     * @return array<int, User> keyed by user id
     */
    private function resolveRecipients(Visitor $visitor, array $names, array &$errors): array
    {
        $recipients = [];
        $names = array_values(array_unique(array_filter(array_map(mb_trim(...), $names), static fn (string $n): bool => $n !== '')));
        foreach (array_slice($names, 0, self::MAX_PARTICIPANTS + 1) as $name) {
            $user = $this->users->findByUsername($name);
            if ($user === null || $user->state !== UserState::Valid) {
                $errors['recipients'] = $this->t('conversations.unknown_recipient', ['name' => $name]);
            } elseif ($user->id === $visitor->id) {
                $errors['recipients'] = $this->t('conversations.not_yourself');
            } elseif ((!$user->allowConversations || $this->ignores->isIgnoring($user->id, $visitor->id)) && !$visitor->isModerator()) {
                $errors['recipients'] = $this->t('conversations.not_accepting', ['name' => $user->username]);
            } else {
                $recipients[$user->id] = $user;
            }
        }
        if (count($names) > self::MAX_PARTICIPANTS) {
            $errors['recipients'] = $this->t('conversations.too_many', ['max' => self::MAX_PARTICIPANTS - 1]);
        }
        return $recipients;
    }

    /**
     * @param list<int> $conversationIds
     * @return array<int, list<Participant>>
     */
    private function participants(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $grouped = [];
        foreach ($this->db->select(
            'SELECT p.conversation_id, p.state AS participant_state, u.id, u.username, u.avatar_version, g.style
             FROM conversation_participants p
             INNER JOIN users u ON u.id = p.user_id LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE p.conversation_id IN (?) ORDER BY p.joined_at, u.id',
            [$conversationIds],
        ) as $row) {
            $grouped[(int) $row['conversation_id']][] = new Participant(
                UserSummary::fromRow($row),
                ParticipantState::tryFrom((string) $row['participant_state']) ?? ParticipantState::Left,
            );
        }
        return $grouped;
    }

    private function hasOpenReport(int $conversationId): bool
    {
        return $this->db->scalar(
            'SELECT 1 FROM reports r INNER JOIN conversation_messages m ON m.id = r.content_id
             WHERE r.content_type = ? AND r.state = ? AND m.conversation_id = ?',
            [self::CONTENT_TYPE, 'open', $conversationId],
        ) !== null;
    }

    /** @return list<Attachment> its files, to be discarded once the change is saved */
    private function purge(Connection $db, int $conversationId): array
    {
        $files = array_map(Attachment::fromRow(...), $db->select(
            'SELECT a.* FROM attachments a INNER JOIN conversation_messages m ON m.id = a.content_id WHERE a.content_type = ? AND m.conversation_id = ?',
            [self::CONTENT_TYPE, $conversationId],
        ));
        $this->attachments->forget($files);
        $db->delete('conversation_messages', ['conversation_id' => $conversationId]);
        $db->delete('conversation_participants', ['conversation_id' => $conversationId]);
        $db->delete('conversations', ['id' => $conversationId]);
        $db->delete('drafts', ['draft_key' => 'conversation:' . $conversationId]);
        return $files;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    private function freshen(array $messages): array
    {
        $files = $this->files(array_values(array_filter($messages, fn (Message $message): bool => $message->renderVersion !== $this->renderer->version())));
        return array_map(function (Message $message) use ($files): Message {
            if ($message->renderVersion === $this->renderer->version()) {
                return $message;
            }
            $html = $this->renderer->render($message->message, $files[$message->id] ?? [])->html;
            $this->db->update('conversation_messages', ['message_html' => $html, 'render_version' => $this->renderer->version()], ['id' => $message->id]);
            return $message->withHtml($html, $this->renderer->version());
        }, $messages);
    }

    private function messageSelect(): string
    {
        return 'SELECT m.*, ' . PostAuthor::COLUMNS . '
            FROM conversation_messages m
            LEFT JOIN users u ON u.id = m.user_id
            LEFT JOIN user_groups g ON g.id = u.primary_group_id';
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function hydrateMessage(array $row): Message
    {
        $onlineSince = $this->clock->timestamp() - 60 * $this->settings->int(Setting::OnlineWindowMinutes);
        return Message::fromRow($row, PostAuthor::fromRow($row, $onlineSince));
    }

    /**
     * @return array<string, mixed>
     */
    private function participantRow(int $conversationId, int $userId, int $now, bool $unread): array
    {
        return [
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'state' => ParticipantState::Active->value,
            'is_unread' => $unread,
            'last_read_at' => $unread ? 0 : $now,
            'last_message_at' => $now,
            'joined_at' => $now,
        ];
    }

    private function insertMessage(int $conversationId, User $author, string $message, string $html, int $now, string $ip, string $attachmentKey): int
    {
        $id = $this->db->insert('conversation_messages', [
            'conversation_id' => $conversationId,
            'user_id' => $author->id,
            'username' => $author->username,
            'created_at' => $now,
            'message' => $message,
            'message_html' => $html,
            'render_version' => $this->renderer->version(),
            'ip' => $ip,
        ]);
        $files = $this->attachments->associate($attachmentKey, $author->id, self::CONTENT_TYPE, $id);
        if ($files !== []) {
            $this->db->update('conversation_messages', ['attach_count' => count($files)], ['id' => $id]);
        }
        return $id;
    }

    /**
     * @param array<string, string> $errors
     */
    private function validateMessage(string $message, array &$errors): void
    {
        $length = Str::length(mb_trim($message));
        $max = $this->settings->int(Setting::MaxMessageLength);
        if ($length === 0) {
            $errors['message'] = $this->t('validation.required');
        } elseif ($length > $max) {
            $errors['message'] = $this->t('validation.max_length', ['max' => $max]);
        }
    }

    /**
     * @param array<string, mixed> $args
     */
    private function t(string $key, array $args = []): string
    {
        return Runtime::translator()->get($key, $args);
    }
}
