<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Database\Connection;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Moderation\MemberNotes;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\TitleLadder;

/**
 * Writes what the team of the old forum knew and decided: warnings and notes
 * about members, reports nobody has dealt with yet, the titles members got by
 * their posts, and the names and mail domains nobody could register with.
 *
 * A run that goes on where another stopped writes nothing twice.
 */
final readonly class ModerationWriter
{
    /** Whoever is gone from the old forum. */
    public const string FORMER = 'Former member';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private TitleLadder $ladder,
        private Translator $translator,
        private LocaleNegotiator $locales,
    ) {
    }

    /**
     * A phrase in the board's language, for what the team reads later.
     *
     * @param array<string, string|int> $arguments
     */
    public function phrase(string $key, array $arguments): string
    {
        $before = $this->translator->locale();
        $this->translator->setLocale($this->locales->defaultLocale());
        try {
            return trim($this->translator->get($key, $arguments));
        } finally {
            $this->translator->setLocale($before);
        }
    }

    /**
     * Why something was reported, for the reasons other software offers by
     * name: spam, off_topic, inappropriate, rules, wrong_forum or illegal;
     * "" for any other.
     */
    public function reason(string $kind): string
    {
        return $this->phrase('moderation.import_reason', ['reason' => $kind]);
    }

    /**
     * A warning, as part of the member's history. It has no points: every
     * forum counts them on a scale of its own, and here they would hold a
     * member's posts or ban them at once. What it counted there belongs into
     * the note for the team.
     *
     * @param string $reason what the member read; one of several lines, or a long one, is kept whole as the message to them
     * @param int $expiresAt 0 when it had no end
     */
    public function warning(
        int $userId,
        string $reason,
        int $createdAt,
        int $byUserId = 0,
        string $byUsername = '',
        int $expiresAt = 0,
        int $postId = 0,
        string $memberMessage = '',
        string $staffNote = '',
        int $withdrawnAt = 0,
        string $withdrawnBy = '',
    ): bool {
        $text = trim(Str::clean($reason));
        $short = mb_substr(Str::squish($text), 0, 255);
        $short = $short !== '' ? $short : '—';
        if ($this->db->scalar('SELECT 1 FROM warnings WHERE user_id = ? AND created_at = ? AND reason = ?', [$userId, $createdAt, $short]) !== null) {
            return false;
        }
        $message = trim(Str::clean($memberMessage));
        if ($message === '' && $text !== '' && $text !== $short) {
            $message = $text;
        }
        $now = $this->clock->timestamp();
        $this->db->insert('warnings', [
            'user_id' => $userId,
            'post_id' => $postId,
            'content_title' => $postId === 0 ? '' : mb_substr((string) $this->db->scalar('SELECT t.title FROM posts p INNER JOIN threads t ON t.id = p.thread_id WHERE p.id = ?', [$postId]), 0, 150),
            'points' => 0,
            'reason' => $short,
            'member_message' => $message !== '' ? mb_substr($message, 0, 5000) : null,
            'staff_note' => trim($staffNote) !== '' ? mb_substr(trim(Str::clean($staffNote)), 0, 5000) : null,
            'warned_by_user_id' => $byUserId,
            'warned_by_username' => mb_substr($byUsername !== '' ? $byUsername : self::FORMER, 0, 50),
            'created_at' => $createdAt,
            'expires_at' => $expiresAt,
            'expired' => $expiresAt > 0 && $expiresAt <= $now,
            'withdrawn_at' => $withdrawnAt,
            'withdrawn_by_username' => $withdrawnAt > 0 ? mb_substr($withdrawnBy !== '' ? $withdrawnBy : self::FORMER, 0, 50) : '',
        ]);
        return true;
    }

    /**
     * Whoever could not write in the old forum, or only with approval: their
     * posts wait for approval here, until the same time (0: until the team
     * lifts it).
     */
    public function hold(int $userId, int $expiresAt, string $reason): bool
    {
        $now = $this->clock->timestamp();
        return ($expiresAt === 0 || $expiresAt > $now) && $this->db->insertIgnore('posting_holds', [
            'user_id' => $userId, 'expires_at' => $expiresAt, 'reason' => mb_substr(Str::squish(Str::clean($reason, multiline: false)), 0, 255), 'created_at' => $now,
        ], ['user_id']);
    }

    /** What the team had noted about a member, which only the team reads. */
    public function note(int $userId, string $body, int $createdAt, int $byUserId = 0, string $byUsername = ''): bool
    {
        $body = mb_substr(trim(Str::clean($body)), 0, MemberNotes::MAX_LENGTH);
        if ($body === '' || $this->db->scalar('SELECT 1 FROM member_notes WHERE user_id = ? AND body = ?', [$userId, $body]) !== null) {
            return false;
        }
        $this->db->insert('member_notes', [
            'user_id' => $userId,
            'author_user_id' => $byUserId,
            'author_username' => mb_substr($byUsername !== '' ? $byUsername : self::FORMER, 0, 50),
            'body' => $body,
            'created_at' => $createdAt > 0 ? $createdAt : $this->clock->timestamp(),
        ]);
        return true;
    }

    /**
     * Reports of a post that still wait for the team, all in one case, as
     * the board keeps them.
     *
     * @param list<array{user: int, name: string, reason: string, at: int}> $reports
     * @param string $asItWas the post as it was reported, where the old forum kept that
     */
    public function reportedPost(int $postId, array $reports, string $asItWas = ''): bool
    {
        $post = $this->db->first('SELECT p.user_id, p.username, p.message, t.title, t.node_id FROM posts p INNER JOIN threads t ON t.id = p.thread_id WHERE p.id = ?', [$postId]);
        return $post !== null && $this->report('post', $postId, (int) $post['user_id'], (string) $post['username'], (string) $post['title'], (int) $post['node_id'], $reports, '', [
            'message' => trim($asItWas) !== '' ? trim($asItWas) : (string) $post['message'],
        ]);
    }

    /**
     * Reports of a member that still wait for the team.
     *
     * @param list<array{user: int, name: string, reason: string, at: int}> $reports
     */
    public function reportedMember(int $userId, array $reports): bool
    {
        $name = $this->db->scalar('SELECT username FROM users WHERE id = ?', [$userId]);
        return $name !== null && $this->report('user', $userId, $userId, (string) $name, (string) $name, 0, $reports, 'other', []);
    }

    /**
     * @param list<array{user: int, name: string, reason: string, at: int}> $reports
     * @param array<string, string> $snapshot
     */
    private function report(string $type, int $contentId, int $memberId, string $member, string $title, int $nodeId, array $reports, string $subject, array $snapshot): bool
    {
        if ($reports === [] || $this->db->scalar('SELECT 1 FROM reports WHERE content_type = ? AND content_id = ?', [$type, $contentId]) !== null) {
            return false;
        }
        $times = array_column($reports, 'at');
        $id = $this->db->insert('reports', [
            'content_type' => $type, 'content_id' => $contentId, 'content_user_id' => $memberId, 'content_username' => mb_substr($member, 0, 50),
            'content_title' => mb_substr($title, 0, 150), 'node_id' => $nodeId, 'state' => 'open', 'report_count' => count($reports),
            'first_report_at' => min($times), 'last_report_at' => max($times),
        ]);
        foreach ($reports as $report) {
            $this->db->insert('report_comments', [
                'report_id' => $id, 'user_id' => $report['user'], 'username' => mb_substr($report['name'] !== '' ? $report['name'] : self::FORMER, 0, 50),
                'message' => mb_substr(trim(Str::clean($report['reason'])), 0, 2000), 'is_report' => true, 'subject' => $subject,
                'snapshot' => $snapshot === [] ? null : json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'created_at' => $report['at'],
            ]);
        }
        return true;
    }

    /**
     * Titles members got by the number of their posts. A ladder the
     * administrators have set up here already stays as it is.
     *
     * @param array<int, string> $titles messages => title
     */
    public function titles(array $titles): int
    {
        if ($this->ladder->steps() !== []) {
            return 0;
        }
        ksort($titles);
        $steps = [];
        foreach ($titles as $messages => $title) {
            $title = mb_substr(Str::squish(Str::clean($title, multiline: false)), 0, TitleLadder::TITLE_MAX);
            if ($title !== '' && $messages >= 0 && $messages <= TitleLadder::MAX_MESSAGES) {
                $steps[] = ['min_messages' => $messages, 'title' => $title];
            }
        }
        $steps = array_slice($steps, 0, TitleLadder::MAX_STEPS);
        $this->ladder->replace($steps);
        return count($steps);
    }

    /**
     * Names nobody may register with, next to those reserved here already.
     *
     * @param list<string> $names
     */
    public function reserveNames(array $names): int
    {
        return $this->addLines(Setting::ReservedUsernames, $names);
    }

    /**
     * Mail domains nobody may register with ("example.com", or "*.example.com"
     * for everything below it as well).
     *
     * @param list<string> $domains
     */
    public function blockDomains(array $domains): int
    {
        return $this->addLines(Setting::BlockedEmailDomains, array_map(strtolower(...), $domains));
    }

    /**
     * @param list<string> $lines
     */
    private function addLines(Setting $setting, array $lines): int
    {
        $before = $this->settings->lines($setting);
        $known = array_fill_keys(array_map(mb_strtolower(...), $before), true);
        $added = [];
        foreach ($lines as $line) {
            $line = Str::squish(Str::clean($line, multiline: false));
            if ($line !== '' && !isset($known[mb_strtolower($line)])) {
                $known[mb_strtolower($line)] = true;
                $added[] = $line;
            }
        }
        if ($added !== []) {
            $this->settings->save([$setting->value => implode("\n", [...$before, ...$added])]);
        }
        return count($added);
    }
}
