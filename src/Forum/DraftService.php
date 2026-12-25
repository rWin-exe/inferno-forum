<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;

/**
 * Server-side composer drafts ("thread:123" for replies, "node:5" for new
 * threads, "reply:42" for a new thread that answers a post), so unfinished
 * messages survive closed tabs and device switches, with the files uploaded
 * for them.
 */
final readonly class DraftService
{
    /** Drafts nobody touched for this long are deleted (background task). */
    public const int KEEP_DAYS = 60;
    /** Per member; saving another drops the one touched longest ago. */
    public const int MAX_PER_MEMBER = 50;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
    ) {
    }

    /**
     * @return array{message: string, extra: array<string, mixed>, attachment_key: string}|null attachment_key: what
     *         the draft's uploads wait under, '' without any
     */
    public function get(int $userId, string $key): ?array
    {
        if ($userId === 0 || !self::validKey($key)) {
            return null;
        }
        $row = $this->db->first('SELECT message, extra, attachment_key FROM drafts WHERE user_id = ? AND draft_key = ?', [$userId, $key]);
        if ($row === null) {
            return null;
        }
        return [
            'message' => (string) $row['message'],
            'extra' => Value::map(json_decode((string) ($row['extra'] ?? '{}'), true)),
            'attachment_key' => (string) $row['attachment_key'],
        ];
    }

    /**
     * @param array<string, scalar> $extra
     */
    public function save(int $userId, string $key, string $message, array $extra = [], string $attachmentKey = ''): void
    {
        if ($userId === 0 || !self::validKey($key)) {
            return;
        }
        if (trim($message) === '' && $extra === [] && $attachmentKey === '') {
            $this->delete($userId, $key);
            return;
        }
        $this->db->upsert('drafts', [
            'user_id' => $userId,
            'draft_key' => $key,
            // No longer than a post may be.
            'message' => mb_substr($message, 0, max(1, $this->settings->int(Setting::MaxMessageLength))),
            'extra' => $extra === [] ? null : json_encode($extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'attachment_key' => $attachmentKey,
            'updated_at' => $this->clock->timestamp(),
        ], ['user_id', 'draft_key']);
        $old = array_slice($this->db->strings(
            'SELECT draft_key FROM drafts WHERE user_id = ? ORDER BY updated_at DESC, draft_key',
            [$userId],
        ), self::MAX_PER_MEMBER);
        if ($old !== []) {
            $this->db->execute('DELETE FROM drafts WHERE user_id = ? AND draft_key IN (?)', [$userId, $old]);
        }
    }

    public function delete(int $userId, string $key): void
    {
        $this->db->delete('drafts', ['user_id' => $userId, 'draft_key' => $key]);
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/^(thread|node|reply|conversation|conversation-new):\d{1,10}$/', $key) === 1;
    }
}
