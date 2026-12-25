<?php

declare(strict_types=1);

namespace Inferno\Conversation;

use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\View\Runtime;

/**
 * Folders members sort their conversations into. A conversation stands in
 * one folder of each participant, or in none: then it is in their inbox.
 * It stays where it is when somebody writes in it, and shows up under
 * "Unread" from there.
 */
final readonly class ConversationFolders
{
    public const int MAX = 20;
    public const int TITLE_LENGTH = 50;
    /** The inbox: the conversations in no folder. */
    public const int INBOX = 0;

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /**
     * @return list<ConversationFolder> by title
     */
    public function all(int $userId): array
    {
        $rows = $this->db->select('SELECT id, title FROM conversation_folders WHERE user_id = ?', [$userId]);
        if ($rows === []) {
            return [];
        }
        $counts = $this->db->keyed(
            'SELECT folder_id, COUNT(*) AS n, SUM(CASE WHEN is_unread = 1 THEN 1 ELSE 0 END) AS unread FROM conversation_participants
             WHERE user_id = ? AND state = ? AND folder_id > 0 GROUP BY folder_id',
            [$userId, ParticipantState::Active->value],
        );
        $folders = array_map(static fn (array $row): ConversationFolder => new ConversationFolder(
            (int) $row['id'],
            (string) $row['title'],
            (int) ($counts[(int) $row['id']]['n'] ?? 0),
            (int) ($counts[(int) $row['id']]['unread'] ?? 0),
        ), $rows);
        usort($folders, static fn (ConversationFolder $a, ConversationFolder $b): int => strnatcmp(mb_strtolower($a->title), mb_strtolower($b->title)));
        return $folders;
    }

    public function find(int $userId, int $id): ?ConversationFolder
    {
        return array_find($this->all($userId), static fn (ConversationFolder $folder): bool => $folder->id === $id);
    }

    /** @throws ValidationException (field "title") */
    public function create(int $userId, string $title): int
    {
        $title = $this->checked($userId, $title, 0);
        if (count($this->all($userId)) >= self::MAX) {
            throw new ValidationException(['title' => $this->t('conversations.folder_too_many', ['max' => self::MAX])]);
        }
        return $this->db->insert('conversation_folders', ['user_id' => $userId, 'title' => $title, 'created_at' => $this->clock->timestamp()]);
    }

    /** @throws ValidationException (field "title") */
    public function rename(int $userId, ConversationFolder $folder, string $title): void
    {
        $this->db->update('conversation_folders', ['title' => $this->checked($userId, $title, $folder->id)], ['id' => $folder->id, 'user_id' => $userId]);
    }

    /** Its conversations go back to the inbox. */
    public function delete(int $userId, ConversationFolder $folder): void
    {
        $this->db->transaction(static function (Connection $db) use ($userId, $folder): void {
            $db->update('conversation_participants', ['folder_id' => self::INBOX], ['user_id' => $userId, 'folder_id' => $folder->id]);
            $db->delete('conversation_folders', ['id' => $folder->id, 'user_id' => $userId]);
        });
    }

    /**
     * Puts the member's conversations into one of their folders, or back into
     * the inbox (0).
     *
     * @param list<int> $conversationIds those the member does not take part in are left out
     */
    public function move(int $userId, array $conversationIds, int $folderId): void
    {
        if ($conversationIds !== []) {
            $this->db->execute(
                'UPDATE conversation_participants SET folder_id = ? WHERE user_id = ? AND conversation_id IN (?)',
                [$folderId, $userId, $conversationIds],
            );
        }
    }

    /** @throws ValidationException */
    private function checked(int $userId, string $title, int $ownId): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        $error = match (true) {
            $title === '' => $this->t('validation.required'),
            mb_strlen($title) > self::TITLE_LENGTH => $this->t('validation.max_length', ['max' => self::TITLE_LENGTH]),
            array_any($this->all($userId), static fn (ConversationFolder $f): bool => $f->id !== $ownId && mb_strtolower($f->title) === mb_strtolower($title)) => $this->t('conversations.folder_exists'),
            default => null,
        };
        return $error === null ? $title : throw new ValidationException(['title' => $error]);
    }

    /** @param array<string, scalar> $args */
    private function t(string $key, array $args = []): string
    {
        return Runtime::translator()->get($key, $args);
    }
}
