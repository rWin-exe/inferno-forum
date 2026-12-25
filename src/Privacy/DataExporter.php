<?php

declare(strict_types=1);

namespace Inferno\Privacy;

use Inferno\Attachment\Attachment;
use Inferno\Attachment\AttachmentService;
use Inferno\Database\Connection;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\I18n\ContentTranslations;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\TemporaryFiles;
use Inferno\Support\Value;
use Inferno\User\AvatarService;
use Inferno\User\Birthday;
use Inferno\User\User;
use Inferno\View\Runtime;
use ZipArchive;

use function Inferno\View\absolute_route;

/**
 * A member's personal data as a ZIP archive: JSON files that other software
 * can read, the files they uploaded (up to a size limit) and a short guide.
 * Long lists are written in batches, so large accounts need little memory.
 */
final readonly class DataExporter
{
    /** Uploads beyond this total are listed but not included. */
    public const int MAX_FILE_BYTES = 50 * 1024 * 1024;

    private const int BATCH = 500;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private AttachmentService $attachments,
        private AvatarService $avatars,
        private ThreadFieldValues $threadFields,
        private ContentTranslations $translations,
    ) {
    }

    /**
     * Writes the archive to a temporary file and returns its path; the
     * caller sends and then removes it.
     */
    public function export(User $user): string
    {
        $temporary = new TemporaryFiles();
        $zip = new ZipArchive();
        try {
            $path = $temporary->create('inferno-export-');
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('The export archive could not be created.');
            }
            $zip->addFromString('account.json', self::json($this->account($user)));
            foreach ($this->lists() as $name => [$sql, $map]) {
                $part = $temporary->create('inferno-part-');
                $this->writeList($part, $sql, $user->id, $map);
                $zip->addFile($part, $name);
            }
            $zip->addFromString('ip_addresses.json', self::json($this->addresses($user->id)));
            $zip->addFromString('sessions.json', self::json(array_map(
                static fn (array $r): array => [
                    'ip' => (string) $r['ip'], 'browser' => (string) $r['user_agent'],
                    'started_at' => self::time((int) $r['created_at']), 'last_active_at' => self::time((int) $r['last_activity_at']),
                ],
                $this->db->select('SELECT ip, user_agent, created_at, last_activity_at FROM sessions WHERE user_id = ? ORDER BY created_at', [$user->id]),
            )));
            $request = $this->db->first('SELECT note, ip, created_at FROM registration_requests WHERE user_id = ?', [$user->id]);
            if ($request !== null) {
                $zip->addFromString('registration_request.json', self::json([
                    'note' => (string) $request['note'], 'ip' => (string) $request['ip'], 'sent_at' => self::time((int) $request['created_at']),
                ]));
            }
            $zip->addFromString('drafts.json', self::json(array_map(
                static fn (array $r): array => ['for' => (string) $r['draft_key'], 'message' => (string) $r['message'], 'saved_at' => self::time((int) $r['updated_at'])],
                $this->db->select('SELECT draft_key, message, updated_at FROM drafts WHERE user_id = ? ORDER BY draft_key', [$user->id]),
            )));
            $this->addUploads($zip, $user, $temporary);
            $avatar = $this->avatars->contents($user);
            if ($avatar !== null) {
                $zip->addFromString('avatar.webp', $avatar);
            }
            $zip->addFromString('README.txt', Runtime::translator()->get('privacy.export_readme', [
                'board' => $this->settings->string(Setting::BoardTitle),
                'name' => $user->username,
                'date' => gmdate('Y-m-d H:i', $this->clock->timestamp()) . ' UTC',
            ]));
            // Files are read when the archive is closed, so the parts are removed only afterwards.
            if (!$zip->close()) {
                throw new \RuntimeException('The export archive could not be written.');
            }
            $temporary->keep($path);
            return $path;
        } finally {
            // No half-made archive stays behind, and none is written from parts about to go.
            $temporary->remove($zip);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function account(User $user): array
    {
        $row = $this->db->first('SELECT * FROM users WHERE id = ?', [$user->id]) ?? [];
        return [
            'exported_at' => self::time($this->clock->timestamp()),
            'board' => $this->settings->string(Setting::BoardTitle),
            'account' => [
                'id' => $user->id,
                'username' => $user->username,
                'email' => (string) $row['email'],
                'email_verified_at' => self::time((int) ($row['email_verified_at'] ?? 0)),
                'email_confirmed_at' => self::time((int) ($row['email_confirmed_at'] ?? 0)),
                'joined_at' => self::time((int) $row['created_at']),
                'last_activity_at' => self::time((int) $row['last_activity_at']),
                'custom_title' => (string) $row['custom_title'],
                'about' => (string) ($row['about'] ?? ''),
                'signature' => (string) ($row['signature'] ?? ''),
                'location' => (string) ($row['location'] ?? ''),
                'website' => (string) ($row['website'] ?? ''),
                'birthday' => Birthday::fromRow($row)?->iso(),
                'timezone' => (string) ($row['timezone'] ?? ''),
                'timezone_follows_browser' => (bool) ($row['timezone_auto'] ?? false),
                'language' => (string) ($row['locale'] ?? ''),
                'language_follows_browser' => (bool) ($row['locale_auto'] ?? false),
                'languages_of_forums' => isset($row['forum_languages']) ? array_values(array_filter(explode(',', (string) $row['forum_languages']))) : 'as the interface',
                'theme' => (string) ($row['theme'] ?? ''),
                'show_online' => (bool) $row['show_online'],
                'watch_threads_you_reply_to' => (bool) $row['auto_watch'],
                'email_for_watched_content' => (bool) $row['email_on_watch'],
                'allow_conversations' => (string) $row['allow_conversations'],
                'notification_emails' => (string) ($row['email_frequency'] ?? 'instant'),
                'email_about_what_you_missed' => (bool) ($row['missed_email'] ?? false),
                'alerts_turned_off' => array_values(array_filter(explode(',', (string) ($row['alerts_off'] ?? '')))),
                'staff_emails' => array_values(array_filter(explode(',', (string) ($row['staff_emails'] ?? '')))),
                'two_step_verification' => (int) ($row['totp_enabled_at'] ?? 0) > 0,
                'groups' => array_map(strval(...), $this->db->column(
                    'SELECT g.title FROM user_groups g WHERE g.id = ? OR g.id IN (SELECT group_id FROM user_group_members WHERE user_id = ?) ORDER BY g.id',
                    [(int) $row['primary_group_id'], $user->id],
                )),
                'messages' => (int) $row['message_count'],
                'threads' => (int) $row['thread_count'],
                'reaction_score' => (int) $row['reaction_score'],
                'solutions' => (int) ($row['solution_count'] ?? 0),
                'mentions_by_others' => (int) ($row['mention_count'] ?? 0),
                'warning_points' => (int) ($row['warning_points'] ?? 0),
                'deletion_requested_at' => self::time((int) ($row['deletion_requested_at'] ?? 0)),
                'sign_in_alerts' => (bool) ($row['sign_in_alerts'] ?? true),
                'show_signatures' => (bool) ($row['show_signatures'] ?? true),
                'profile_posts_from' => (string) ($row['profile_posts_from'] ?? 'members'),
            ],
            'profile_fields' => array_map(static fn (array $f): array => [
                'field' => (string) $f['title'],
                'value' => (string) $f['value'],
            ], $this->db->select('SELECT f.title, v.value FROM user_field_values v INNER JOIN profile_fields f ON f.id = v.field_id WHERE v.user_id = ? ORDER BY f.display_order, f.id', [$user->id])),
            'conversation_folders' => array_map(fn (array $f): array => [
                'title' => (string) $f['title'],
                'created_at' => self::time((int) $f['created_at']),
                'conversation_ids' => $this->db->ints('SELECT conversation_id FROM conversation_participants WHERE user_id = ? AND folder_id = ? ORDER BY conversation_id', [$user->id, (int) $f['id']]),
            ], $this->db->select('SELECT id, title, created_at FROM conversation_folders WHERE user_id = ? ORDER BY id', [$user->id])),
            // At most 50 browsers, and few name changes: no lists of their own.
            'browsers' => array_map(static fn (array $b): array => [
                'browser' => (string) $b['user_agent'],
                'first_sign_in' => self::time((int) $b['created_at']),
                'latest_sign_in' => self::time((int) $b['last_used_at']),
            ], $this->db->select('SELECT user_agent, created_at, last_used_at FROM known_browsers WHERE user_id = ? ORDER BY created_at', [$user->id])),
            'former_usernames' => array_map(static fn (array $c): array => [
                'name' => (string) $c['old_name'],
                'changed_to' => (string) $c['new_name'],
                'changed_at' => self::time((int) $c['created_at']),
                'by_yourself' => (int) $c['changed_by_user_id'] === $user->id,
            ], $this->db->select('SELECT old_name, new_name, changed_by_user_id, created_at FROM username_changes WHERE user_id = ? ORDER BY id', [$user->id])),
        ];
    }

    /**
     * Every IP address the board keeps of the member, once each, with where
     * and when it was recorded: what they wrote, their sign-ins, what they
     * did as staff, and "who's online".
     *
     * @return list<array{ip: string, first_seen: string|null, last_seen: string|null, recorded_with: list<string>}>
     */
    private function addresses(int $userId): array
    {
        $sources = [
            'posts' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM posts WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'conversation_messages' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM conversation_messages WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'profile_posts' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM profile_posts WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'scheduled_threads' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM scheduled_threads WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'early_posts' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM early_posts WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'sign_ins' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM login_log WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'sessions' => 'SELECT ip, MIN(created_at) AS first_at, MAX(last_activity_at) AS last_at FROM sessions WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'moderation_log' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM moderation_log WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'admin_log' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM admin_log WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'registration' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM registration_requests WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'contact_messages' => 'SELECT ip, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM contact_messages WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
            'online' => 'SELECT ip, MIN(last_activity_at) AS first_at, MAX(last_activity_at) AS last_at FROM visitor_activity WHERE user_id = ? AND ip <> \'\' GROUP BY ip',
        ];
        $seen = [];
        foreach ($sources as $source => $sql) {
            foreach ($this->db->select($sql, [$userId]) as $row) {
                $ip = (string) $row['ip'];
                $entry = $seen[$ip] ?? ['first' => PHP_INT_MAX, 'last' => 0, 'where' => []];
                $seen[$ip] = [
                    'first' => min($entry['first'], (int) $row['first_at']),
                    'last' => max($entry['last'], (int) $row['last_at']),
                    'where' => [...$entry['where'], $source],
                ];
            }
        }
        uasort($seen, static fn (array $a, array $b): int => $a['first'] <=> $b['first']);
        $list = [];
        foreach ($seen as $ip => $entry) {
            $list[] = ['ip' => (string) $ip, 'first_seen' => self::time($entry['first']), 'last_seen' => self::time($entry['last']), 'recorded_with' => $entry['where']];
        }
        return $list;
    }

    /**
     * Each list: a query for one batch (after a given key, for the member)
     * and how a row is written.
     *
     * @return array<string, array{0: string, 1: \Closure(array<string, scalar|null>): array<string, mixed>}>
     */
    private function lists(): array
    {
        return [
            'threads.json' => self::listOf(
                'SELECT t.id, t.title, t.created_at, t.state, n.title AS forum, a.teaser, a.cover_alt FROM threads t LEFT JOIN nodes n ON n.id = t.node_id
                 LEFT JOIN articles a ON a.thread_id = t.id
                 WHERE t.user_id = ? AND t.id > ? ORDER BY t.id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'id' => (int) $r['id'], 'title' => (string) $r['title'], 'forum' => (string) ($r['forum'] ?? ''),
                    'created_at' => self::time((int) $r['created_at']), 'state' => (string) $r['state'], 'url' => absolute_route('thread', ['id' => (int) $r['id']]),
                ] + array_filter(['teaser' => (string) ($r['teaser'] ?? ''), 'cover_description' => (string) ($r['cover_alt'] ?? '')], static fn (string $text): bool => $text !== ''),
            ),
            'posts.json' => self::listOf(
                'SELECT p.id, p.thread_id, t.title AS thread_title, p.created_at, p.last_edit_at, p.state, p.message FROM posts p
                 LEFT JOIN threads t ON t.id = p.thread_id WHERE p.user_id = ? AND p.id > ? ORDER BY p.id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'id' => (int) $r['id'], 'thread_id' => (int) $r['thread_id'], 'thread_title' => (string) ($r['thread_title'] ?? ''),
                    'created_at' => self::time((int) $r['created_at']), 'edited_at' => self::time((int) $r['last_edit_at']),
                    'state' => (string) $r['state'], 'message' => (string) $r['message'], 'url' => absolute_route('post', ['id' => (int) $r['id']]),
                ],
            ),
            // What their threads say to the fields of their forums.
            'thread_fields.json' => self::listOf(
                'SELECT v.id, v.thread_id, v.value, f.title, f.unit, o.title AS choice FROM thread_field_values v
                 INNER JOIN threads t ON t.id = v.thread_id INNER JOIN thread_fields f ON f.id = v.field_id
                 LEFT JOIN thread_field_options o ON o.id = v.option_id
                 WHERE t.user_id = ? AND v.id > ? ORDER BY v.id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'thread_id' => (int) $r['thread_id'], 'field' => (string) $r['title'], 'answer' => (string) ($r['choice'] ?? $r['value']),
                ] + ((string) $r['unit'] !== '' ? ['unit' => (string) $r['unit']] : []),
            ),
            'scheduled_threads.json' => self::listOf(
                'SELECT s.id, s.title, s.message, s.field_values, s.publish_at, s.failure, s.created_at, n.title AS forum FROM scheduled_threads s
                 LEFT JOIN nodes n ON n.id = s.node_id WHERE s.user_id = ? AND s.id > ? ORDER BY s.id LIMIT ' . self::BATCH,
                fn (array $r): array => [
                    'title' => (string) $r['title'], 'forum' => (string) ($r['forum'] ?? ''), 'message' => (string) $r['message'],
                    ...$this->answers($r['field_values']),
                    'publish_at' => self::time((int) $r['publish_at']), 'written_at' => self::time((int) $r['created_at']),
                    'failed' => (string) $r['failure'] !== '' ? (string) $r['failure'] : null,
                ],
            ),
            // Written before signing in, waiting for the account or not posted.
            'early_posts.json' => self::listOf(
                'SELECT e.id, e.thread_id, e.title, e.message, e.field_values, e.failure, e.created_at, n.title AS forum FROM early_posts e
                 LEFT JOIN nodes n ON n.id = e.node_id WHERE e.user_id = ? AND e.id > ? ORDER BY e.id LIMIT ' . self::BATCH,
                fn (array $r): array => [
                    'reply_to_thread_id' => (int) $r['thread_id'] > 0 ? (int) $r['thread_id'] : null, 'title' => (string) $r['title'],
                    'forum' => (string) ($r['forum'] ?? ''), 'message' => (string) $r['message'], ...$this->answers($r['field_values']),
                    'written_at' => self::time((int) $r['created_at']), 'failed' => (string) $r['failure'] !== '' ? (string) $r['failure'] : null,
                ],
            ),
            'post_versions.json' => self::listOf(
                'SELECT id, post_id, message, created_at, replaced_at FROM post_revisions WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'post_id' => (int) $r['post_id'], 'message' => (string) $r['message'],
                    'written_at' => self::time((int) $r['created_at']), 'replaced_at' => self::time((int) $r['replaced_at']),
                ],
            ),
            'conversation_messages.json' => self::listOf(
                'SELECT m.id, m.conversation_id, c.title, m.created_at, m.message FROM conversation_messages m
                 LEFT JOIN conversations c ON c.id = m.conversation_id WHERE m.user_id = ? AND m.id > ? ORDER BY m.id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'conversation_id' => (int) $r['conversation_id'], 'conversation' => (string) ($r['title'] ?? ''),
                    'created_at' => self::time((int) $r['created_at']), 'message' => (string) $r['message'],
                ],
            ),
            'reactions.json' => self::listOf(
                'SELECT pr.post_id AS id, r.title, r.emoji, pr.created_at FROM post_reactions pr LEFT JOIN reactions r ON r.id = pr.reaction_id
                 WHERE pr.user_id = ? AND pr.post_id > ? ORDER BY pr.post_id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'post_id' => (int) $r['id'], 'reaction' => (string) ($r['title'] ?? ''), 'emoji' => (string) ($r['emoji'] ?? ''),
                    'created_at' => self::time((int) $r['created_at']),
                ],
            ),
            'helpful_votes.json' => self::listOf(
                'SELECT post_id AS id, created_at FROM post_votes WHERE user_id = ? AND post_id > ? ORDER BY post_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['post_id' => (int) $r['id'], 'created_at' => self::time((int) $r['created_at'])],
            ),
            'suggestion_votes.json' => self::listOf(
                'SELECT thread_id AS id, via_thread_id, created_at FROM thread_votes WHERE user_id = ? AND thread_id > ? ORDER BY thread_id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'thread_id' => (int) $r['id'],
                    // A vote for a duplicate counts for its original as well.
                    'passed_on_from' => (int) $r['via_thread_id'] === 0 ? null : (int) $r['via_thread_id'],
                    'created_at' => self::time((int) $r['created_at']),
                ],
            ),
            'bookmarks.json' => self::listOf(
                'SELECT post_id AS id, note, created_at FROM bookmarks WHERE user_id = ? AND post_id > ? ORDER BY post_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['post_id' => (int) $r['id'], 'note' => (string) $r['note'], 'created_at' => self::time((int) $r['created_at'])],
            ),
            'watched_threads.json' => self::listOf(
                'SELECT w.thread_id AS id, t.title, w.notify_email, w.created_at FROM thread_watches w LEFT JOIN threads t ON t.id = w.thread_id
                 WHERE w.user_id = ? AND w.thread_id > ? ORDER BY w.thread_id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'thread_id' => (int) $r['id'], 'title' => (string) ($r['title'] ?? ''), 'email' => (bool) $r['notify_email'],
                    'since' => self::time((int) $r['created_at']),
                ],
            ),
            'watched_forums.json' => self::listOf(
                'SELECT w.node_id AS id, n.title, w.notify_on, w.notify_email, w.include_children, w.created_at FROM node_watches w LEFT JOIN nodes n ON n.id = w.node_id
                 WHERE w.user_id = ? AND w.node_id > ? ORDER BY w.node_id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'forum' => (string) ($r['title'] ?? ''), 'notify_on' => (string) $r['notify_on'], 'email' => (bool) $r['notify_email'],
                    'with_subforums' => (bool) $r['include_children'], 'since' => self::time((int) $r['created_at']),
                ],
            ),
            'ignored_forums.json' => self::listOf(
                'SELECT i.node_id AS id, n.title, i.created_at FROM node_ignores i LEFT JOIN nodes n ON n.id = i.node_id
                 WHERE i.user_id = ? AND i.node_id > ? ORDER BY i.node_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['forum' => (string) ($r['title'] ?? ''), 'since' => self::time((int) $r['created_at'])],
            ),
            'followed_tags.json' => self::listOf(
                'SELECT w.tag_id AS id, t.name, w.created_at FROM tag_watches w LEFT JOIN tags t ON t.id = w.tag_id
                 WHERE w.user_id = ? AND w.tag_id > ? ORDER BY w.tag_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['tag' => (string) ($r['name'] ?? ''), 'since' => self::time((int) $r['created_at'])],
            ),
            'following.json' => self::listOf(
                'SELECT f.followed_user_id AS id, u.username, f.created_at FROM member_follows f LEFT JOIN users u ON u.id = f.followed_user_id
                 WHERE f.user_id = ? AND f.followed_user_id > ? ORDER BY f.followed_user_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['username' => (string) ($r['username'] ?? ''), 'since' => self::time((int) $r['created_at'])],
            ),
            'profile_posts.json' => self::listOf(
                'SELECT p.id, u.username AS profile_name, p.message, p.state, p.created_at FROM profile_posts p LEFT JOIN users u ON u.id = p.profile_user_id
                 WHERE p.user_id = ? AND p.id > ? ORDER BY p.id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'on_profile_of' => (string) ($r['profile_name'] ?? ''), 'message' => (string) $r['message'],
                    'deleted' => $r['state'] !== 'visible', 'posted_at' => self::time((int) $r['created_at']),
                ],
            ),
            'ignored_members.json' => self::listOf(
                'SELECT i.ignored_user_id AS id, u.username, i.created_at FROM user_ignores i LEFT JOIN users u ON u.id = i.ignored_user_id
                 WHERE i.user_id = ? AND i.ignored_user_id > ? ORDER BY i.ignored_user_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['username' => (string) ($r['username'] ?? ''), 'since' => self::time((int) $r['created_at'])],
            ),
            'poll_votes.json' => self::listOf(
                'SELECT v.option_id AS id, p.question, o.label, v.voted_at FROM poll_votes v
                 LEFT JOIN polls p ON p.thread_id = v.thread_id LEFT JOIN poll_options o ON o.id = v.option_id
                 WHERE v.user_id = ? AND v.option_id > ? ORDER BY v.option_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['question' => (string) ($r['question'] ?? ''), 'answer' => (string) ($r['label'] ?? ''), 'voted_at' => self::time((int) $r['voted_at'])],
            ),
            // What the member was told and what was shown under their post; never the team's own note.
            'warnings.json' => self::listOf(
                'SELECT id, reason, points, content_title, member_message, public_note, created_at, expires_at, withdrawn_at FROM warnings WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'reason' => (string) $r['reason'], 'points' => (int) $r['points'], 'about' => (string) $r['content_title'],
                    'message' => (string) ($r['member_message'] ?? ''), 'note_under_post' => (string) $r['public_note'],
                    'given_at' => self::time((int) $r['created_at']), 'expires_at' => self::time((int) $r['expires_at']),
                    'withdrawn_at' => self::time((int) $r['withdrawn_at']),
                ],
            ),
            'reply_bans.json' => self::listOf(
                'SELECT b.thread_id AS id, t.title, b.reason, b.expires_at, b.created_at FROM thread_reply_bans b LEFT JOIN threads t ON t.id = b.thread_id
                 WHERE b.user_id = ? AND b.thread_id > ? ORDER BY b.thread_id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'thread' => (string) ($r['title'] ?? ''), 'reason' => (string) $r['reason'],
                    'since' => self::time((int) $r['created_at']), 'until' => self::time((int) $r['expires_at']),
                ],
            ),
            'accepted_terms.json' => self::listOf(
                'SELECT id, kind, version, accepted_at, source FROM legal_acceptances WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['document' => (string) $r['kind'], 'version' => (int) $r['version'], 'accepted_at' => self::time((int) $r['accepted_at']), 'where' => (string) $r['source']],
            ),
            'accepted_forum_rules.json' => self::listOf(
                'SELECT a.node_id AS id, n.title, a.version, a.accepted_at FROM node_rule_acceptances a LEFT JOIN nodes n ON n.id = a.node_id
                 WHERE a.user_id = ? AND a.node_id > ? ORDER BY a.node_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['forum' => (string) ($r['title'] ?? ''), 'version' => (int) $r['version'], 'accepted_at' => self::time((int) $r['accepted_at'])],
            ),
            // Requests to join and invitations with their answers; who decided is not the member's to know.
            'group_requests.json' => self::listOf(
                'SELECT r.group_id AS id, g.title, r.state, r.note, r.reason, r.created_at, r.decided_at FROM group_requests r LEFT JOIN user_groups g ON g.id = r.group_id
                 WHERE r.user_id = ? AND r.group_id > ? ORDER BY r.group_id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'group' => (string) ($r['title'] ?? ''), 'state' => (string) $r['state'], 'note' => (string) $r['note'], 'reason' => (string) $r['reason'],
                    'since' => self::time((int) $r['created_at']), 'answered_at' => self::time((int) $r['decided_at']),
                ],
            ),
            'led_groups.json' => self::listOf(
                'SELECT l.group_id AS id, g.title, l.created_at FROM group_leaders l LEFT JOIN user_groups g ON g.id = l.group_id
                 WHERE l.user_id = ? AND l.group_id > ? ORDER BY l.group_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['group' => (string) ($r['title'] ?? ''), 'since' => self::time((int) $r['created_at'])],
            ),
            'saved_replies.json' => self::listOf(
                'SELECT id, title, message, is_shared, created_at FROM saved_replies WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['title' => (string) $r['title'], 'text' => (string) $r['message'], 'shared' => (bool) $r['is_shared'], 'created_at' => self::time((int) $r['created_at'])],
            ),
            'passkeys.json' => self::listOf(
                'SELECT id, name, created_at, last_used_at FROM passkeys WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['name' => (string) $r['name'], 'added_at' => self::time((int) $r['created_at']), 'last_used_at' => self::time((int) $r['last_used_at'])],
            ),
            // Never the key itself or its hash: only what tells the keys apart.
            'api_keys.json' => self::listOf(
                'SELECT id, name, key_prefix, scopes, self_service, created_at, last_used_at, expires_at, revoked_at FROM api_keys WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'name' => (string) $r['name'], 'starts_with' => (string) $r['key_prefix'], 'scopes' => array_values(array_filter(explode(',', (string) $r['scopes']))),
                    'made_by' => (bool) $r['self_service'] ? 'member' : 'team', 'created_at' => self::time((int) $r['created_at']),
                    'last_used_at' => self::time((int) $r['last_used_at']), 'expires_at' => self::time((int) $r['expires_at']), 'revoked_at' => self::time((int) $r['revoked_at']),
                ],
            ),
            'connected_accounts.json' => self::listOf(
                'SELECT i.id, p.name, i.subject, i.email, i.created_at, i.last_used_at FROM user_identities i LEFT JOIN auth_providers p ON p.id = i.provider_id
                 WHERE i.user_id = ? AND i.id > ? ORDER BY i.id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'provider' => (string) ($r['name'] ?? ''), 'identifier' => (string) $r['subject'], 'email' => (string) $r['email'],
                    'connected_at' => self::time((int) $r['created_at']), 'last_used_at' => self::time((int) $r['last_used_at']),
                ],
            ),
            'trophies.json' => self::listOf(
                'SELECT ut.trophy_id AS id, t.title, t.points, ut.awarded_at FROM user_trophies ut LEFT JOIN trophies t ON t.id = ut.trophy_id
                 WHERE ut.user_id = ? AND ut.trophy_id > ? ORDER BY ut.trophy_id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['trophy' => (string) ($r['title'] ?? ''), 'points' => (int) ($r['points'] ?? 0), 'awarded_at' => self::time((int) $r['awarded_at'])],
            ),
            // The words and the number of people, not the link itself: whoever has it can use it.
            'invitations.json' => self::listOf(
                'SELECT id, for_board, title, note, max_uses, uses, created_at, expires_at, revoked_at FROM invitations WHERE created_by_user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'title' => (string) $r['title'], 'note' => (string) $r['note'], 'for_the_board' => (bool) $r['for_board'],
                    'people' => (int) $r['max_uses'], 'used' => (int) $r['uses'], 'created_at' => self::time((int) $r['created_at']),
                    'expires_at' => self::time((int) $r['expires_at']), 'withdrawn_at' => self::time((int) $r['revoked_at']),
                ],
            ),
            'invited_members.json' => self::listOf(
                "SELECT m.user_id AS id, u.username, m.created_at FROM invited_members m INNER JOIN users u ON u.id = m.user_id
                 WHERE m.inviter_user_id = ? AND u.state = 'valid' AND m.user_id > ? ORDER BY m.user_id LIMIT " . self::BATCH,
                static fn (array $r): array => ['member' => (string) $r['username'], 'joined_at' => self::time((int) $r['created_at'])],
            ),
            'push_devices.json' => self::listOf(
                'SELECT id, device, created_at, last_sent_at FROM push_subscriptions WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => ['browser' => (string) $r['device'], 'added_at' => self::time((int) $r['created_at']), 'last_notified_at' => self::time((int) $r['last_sent_at'])],
            ),
            // With the replies the member was sent; the team's notes among themselves are not theirs.
            'contact_messages.json' => self::listOf(
                'SELECT id, subject, message, email, state, created_at, closed_at FROM contact_messages WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                fn (array $r): array => [
                    'subject' => Value::string($r['subject']), 'message' => Value::string($r['message']), 'replies_to' => Value::string($r['email']),
                    'sent_at' => self::time(Value::int($r['created_at'])), 'state' => Value::string($r['state']), 'closed_at' => self::time(Value::int($r['closed_at'])),
                    'replies' => array_map(static fn (array $reply): array => ['at' => self::time(Value::int($reply['created_at'])), 'text' => Value::string($reply['body'])], $this->db->select(
                        "SELECT body, created_at FROM contact_entries WHERE message_id = ? AND kind = 'reply' ORDER BY id",
                        [Value::int($r['id'])],
                    )),
                ],
            ),
            'emails.json' => self::listOf(
                'SELECT id, address, template, status, created_at FROM mail_log WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'at' => self::time((int) $r['created_at']), 'to' => (string) $r['address'], 'kind' => (string) $r['template'], 'status' => (string) $r['status'],
                ],
            ),
            'sign_ins.json' => self::listOf(
                'SELECT id, ip, user_agent, success, reason, created_at FROM login_log WHERE user_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
                static fn (array $r): array => [
                    'at' => self::time((int) $r['created_at']), 'ip' => (string) $r['ip'], 'browser' => (string) $r['user_agent'],
                    'success' => (bool) $r['success'], 'reason' => (string) $r['reason'],
                ],
            ),
        ];
    }

    /**
     * What a thread that is not posted yet says to the fields of its forum.
     *
     * @return array{fields?: array<string, string>}
     */
    private function answers(string|int|float|bool|null $json): array
    {
        // Named as in the other lists, which come straight from the database.
        $answers = $this->translations->originals(fn (): array => $this->threadFields->described(ThreadFieldValues::fromJson((string) $json)));
        return $answers === [] ? [] : ['fields' => $answers];
    }

    /**
     * One list of the archive: the query for a batch, and how each of its
     * rows (columns as the database returns them) is written.
     *
     * @param \Closure(array<string, scalar|null>): array<string, mixed> $map
     * @return array{0: string, 1: \Closure(array<string, scalar|null>): array<string, mixed>}
     */
    private static function listOf(string $sql, \Closure $map): array
    {
        return [$sql, $map];
    }

    /**
     * Writes one JSON list to the file $path, a batch at a time.
     *
     * @param \Closure(array<string, scalar|null>): array<string, mixed> $map
     */
    private function writeList(string $path, string $sql, int $userId, \Closure $map): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException("{$path} cannot be opened.");
        }
        fwrite($handle, "[\n");
        $first = true;
        $after = 0;
        do {
            $rows = $this->db->select($sql, [$userId, $after]);
            foreach ($rows as $row) {
                fwrite($handle, ($first ? '' : ",\n") . self::json($map($row)));
                $first = false;
                $after = (int) $row['id'];
            }
        } while (count($rows) === self::BATCH);
        fwrite($handle, "\n]\n");
        fclose($handle);
    }

    /**
     * The member's uploads, as files while they fit the limit, and as a list.
     * Files kept in a bucket are copied here first; the copies go with
     * $temporary once the archive is written.
     *
     * @throws \Inferno\Storage\StorageException when the bucket cannot be reached: an export is complete or not made
     */
    private function addUploads(ZipArchive $zip, User $user, TemporaryFiles $temporary): void
    {
        $list = [];
        $total = 0;
        foreach ($this->db->select('SELECT * FROM attachments WHERE user_id = ? AND content_id > 0 ORDER BY id', [$user->id]) as $row) {
            $attachment = Attachment::fromRow($row);
            $name = $attachment->id . '-' . preg_replace('/[^\w.\-]+/u', '_', $attachment->filename);
            $path = null;
            if ($total + $attachment->fileSize <= self::MAX_FILE_BYTES) {
                $path = $this->attachments->localPath($attachment);
                if ($path === null) {
                    $copy = $temporary->create('inferno-part-');
                    $path = $this->attachments->download($attachment, $copy) ? $copy : null;
                }
            }
            $included = $path !== null && is_file($path);
            if ($included) {
                $zip->addFile($path, 'uploads/' . $name);
                $total += $attachment->fileSize;
            }
            $list[] = [
                'file' => $included ? 'uploads/' . $name : null,
                'name' => (string) $row['filename'], 'size' => (int) $row['file_size'],
                'uploaded_at' => self::time((int) $row['created_at']),
                'attached_to' => (string) $row['content_type'] . ' ' . (int) $row['content_id'],
            ];
        }
        $zip->addFromString('uploads.json', self::json($list));
    }

    private static function time(int $timestamp): ?string
    {
        return $timestamp > 0 ? gmdate('Y-m-d\TH:i:s\Z', $timestamp) : null;
    }

    private static function json(mixed $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
