<?php

declare(strict_types=1);

namespace Inferno\Warning;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Moderation\BanService;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Support\Str;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\View\Runtime;

/**
 * Warnings: a reason, points and an expiry, from a prepared reason or the
 * moderator's own, with a message for the member, a note only staff see and
 * a note under the post. As a member's active points pass the steps the
 * administrators set up, their posts are held for approval or they are
 * banned; a restriction never shortens one they already have. A withdrawn
 * warning stays on record but no longer counts.
 */
final readonly class WarningService
{
    public const int MAX_POINTS = 100;
    public const int MAX_PUBLIC_NOTE = 300;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private UserRepository $users,
        private AlertService $alerts,
        private BanService $bans,
        private ModerationLog $log,
        private WarningRules $rules,
        private PostingHolds $holds,
    ) {
    }

    /** Why the visitor may not warn this member, or null. */
    public function refusal(Visitor $visitor, User $member): ?string
    {
        return match (true) {
            !$visitor->can(Permission::ModWarnMembers) => Runtime::translator()->get('errors.no_permission'),
            $member->id === $visitor->id || $member->isStaff => Runtime::translator()->get('warnings.refused_staff'),
            default => null,
        };
    }

    /**
     * @throws ValidationException|ForbiddenException
     */
    public function issue(Visitor $visitor, User $member, WarningInput $input, int $postId = 0, string $contentTitle = ''): WarningOutcome
    {
        $refusal = $this->refusal($visitor, $member);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        $t = Runtime::translator();
        $preset = null;
        if ($input->presetId !== 0) {
            $preset = $this->rules->preset($input->presetId) ?? throw new ValidationException(['preset' => $t->get('warnings.error_preset')]);
            [$reason, $points, $days] = [$preset->title, $preset->points, $preset->expiryDays];
        } else {
            $reason = Str::squish(Str::clean($input->reason, multiline: false));
            if ($reason === '' || mb_strlen($reason) > WarningRules::MAX_TITLE) {
                throw new ValidationException(['reason' => $t->get('warnings.error_reason')]);
            }
            $points = clamp($input->points, 0, self::MAX_POINTS);
            $days = clamp($input->days, 0, WarningRules::MAX_DAYS);
        }
        $message = $this->note($input->memberMessage, WarningRules::MAX_MESSAGE, 'member_message');
        if ($message === '' && $preset !== null) {
            $message = $preset->memberMessage;
        }
        $staffNote = $this->note($input->staffNote, WarningRules::MAX_MESSAGE, 'staff_note');
        $publicNote = $postId !== 0 ? Str::squish(Str::clean($input->publicNote, multiline: false)) : '';
        if (mb_strlen($publicNote) > self::MAX_PUBLIC_NOTE) {
            throw new ValidationException(['public_note' => $t->get('warnings.error_public_note', ['max' => self::MAX_PUBLIC_NOTE])]);
        }
        $now = $this->clock->timestamp();

        $outcome = $this->db->transaction(function (Connection $db) use ($visitor, $member, $preset, $reason, $points, $days, $message, $staffNote, $publicNote, $postId, $contentTitle, $now): WarningOutcome {
            // Taking the member's row first: two warnings given at once each count the other's points.
            $db->execute('UPDATE users SET warning_points = warning_points WHERE id = ?', [$member->id]);
            $before = $this->activePoints($member->id);
            $id = $db->insert('warnings', [
                'user_id' => $member->id,
                'post_id' => $postId,
                'content_title' => mb_substr($contentTitle, 0, 150),
                'warned_by_user_id' => $visitor->id,
                'warned_by_username' => $visitor->username,
                'points' => $points,
                'reason' => $reason,
                'expires_at' => $days === 0 ? 0 : $now + $days * 86_400,
                'expired' => false,
                'created_at' => $now,
                'preset_id' => $preset->id ?? 0,
                'member_message' => $message === '' ? null : $message,
                'staff_note' => $staffNote === '' ? null : $staffNote,
                'public_note' => $publicNote,
            ]);
            if ($publicNote !== '') {
                $db->update('posts', ['warning_note' => $publicNote], ['id' => $postId]);
            }
            $after = $this->recount($member->id);
            $this->log->record($visitor, 'member_warn', $postId !== 0 ? 'post' : 'user', $postId !== 0 ? $postId : $member->id, $contentTitle !== '' ? $contentTitle : $member->username, $member->id, ['reason' => $reason, 'points' => $points, 'warning_points' => $after]);
            return new WarningOutcome($id, $before, $after, $this->applySteps($visitor, $member, $before, $after));
        });

        $this->alerts->send($member->id, $visitor->user?->summary(), AlertType::Warning, 'warning', $outcome->warningId, ['title' => $reason]);
        return $outcome;
    }

    public function find(int $id): ?Warning
    {
        $row = $this->db->first('SELECT * FROM warnings WHERE id = ?', [$id]);
        return $row === null ? null : Warning::fromRow($row);
    }

    /**
     * @return list<Warning> newest first
     */
    public function forUser(int $userId): array
    {
        return array_map(Warning::fromRow(...), $this->db->select('SELECT * FROM warnings WHERE user_id = ? ORDER BY created_at DESC, id DESC', [$userId]));
    }

    /**
     * Takes a warning back: it stays on record, marked as withdrawn, and its
     * points stop counting. Restrictions it led to stay until they end or a
     * moderator lifts them, except holds that last only as long as the points.
     */
    public function withdraw(Visitor $visitor, Warning $warning): bool
    {
        if (!$visitor->can(Permission::ModWarnMembers)) {
            throw new ForbiddenException();
        }
        $member = $this->users->find($warning->userId);
        $withdrawn = $this->db->transaction(function (Connection $db) use ($visitor, $warning, $member): bool {
            $changed = $db->execute(
                'UPDATE warnings SET withdrawn_at = ?, withdrawn_by_user_id = ?, withdrawn_by_username = ? WHERE id = ? AND withdrawn_at = 0',
                [$this->clock->timestamp(), $visitor->id, $visitor->username, $warning->id],
            );
            if ($changed === 0) {
                return false;
            }
            if ($warning->publicNote !== '') {
                $this->showNoteUnder($warning->postId);
            }
            $after = $this->recount($warning->userId);
            $this->log->record($visitor, 'warning_withdraw', 'user', $warning->userId, $member->username ?? '', $warning->userId, ['reason' => $warning->reason, 'points' => $warning->points, 'warning_points' => $after]);
            return true;
        });
        if ($withdrawn && $member !== null) {
            $this->alerts->send($member->id, $visitor->user?->summary(), AlertType::WarningWithdrawn, 'warning', $warning->id, ['title' => $warning->reason]);
        }
        return $withdrawn;
    }

    /** Marks warnings past their expiry as expired and clears away ended holds; returns how many warnings expired. */
    public function expire(): int
    {
        $now = $this->clock->timestamp();
        $this->holds->prune();
        $userIds = array_map(intval(...), $this->db->column('SELECT DISTINCT user_id FROM warnings WHERE expired = 0 AND expires_at > 0 AND expires_at <= ?', [$now]));
        if ($userIds === []) {
            return 0;
        }
        $count = $this->db->execute('UPDATE warnings SET expired = 1 WHERE expired = 0 AND expires_at > 0 AND expires_at <= ?', [$now]);
        foreach ($userIds as $userId) {
            $this->recount($userId);
        }
        return $count;
    }

    /** Points of the member's warnings that have neither expired nor been withdrawn. */
    public function activePoints(int $userId): int
    {
        return (int) $this->db->scalar(
            'SELECT COALESCE(SUM(points), 0) FROM warnings WHERE user_id = ? AND expired = 0 AND withdrawn_at = 0 AND (expires_at = 0 OR expires_at > ?)',
            [$userId, $this->clock->timestamp()],
        );
    }

    /** Puts the latest note of the warnings about the post that still stand under it, or none. */
    private function showNoteUnder(int $postId): void
    {
        $note = $this->db->scalar("SELECT public_note FROM warnings WHERE post_id = ? AND public_note <> '' AND withdrawn_at = 0 ORDER BY id DESC LIMIT 1", [$postId]);
        $this->db->update('posts', ['warning_note' => (string) ($note ?? '')], ['id' => $postId]);
    }

    private function recount(int $userId): int
    {
        $points = $this->activePoints($userId);
        $this->users->update($userId, ['warning_points' => $points]);
        return $points;
    }

    /**
     * Restricts the member for each step their points just reached, unless a
     * restriction they already have lasts as long. A hold that lasts as long
     * as the points needs nothing stored.
     *
     * @return list<WarningStep> the steps that restricted the member
     */
    private function applySteps(Visitor $visitor, User $member, int $before, int $after): array
    {
        $applied = [];
        foreach ($this->rules->reached($before, $after) as $step) {
            $reason = Runtime::translator()->get('warnings.step_reason', ['points' => $step->points]);
            $details = ['warning_points' => $after];
            if (!$step->isBan()) {
                if ($step->whilePoints() || $this->holds->hold($visitor, $member, $step->lengthInDays(), $reason, $details)) {
                    $applied[] = $step;
                }
                continue;
            }
            $days = $step->lengthInDays();
            $until = $days === 0 ? 0 : $this->clock->timestamp() + $days * 86_400;
            $current = $this->bans->current($member->id);
            // A longer ban the member already has stays as it is.
            if ($current !== null && ($current['expires_at'] === 0 || ($until !== 0 && $current['expires_at'] >= $until))) {
                continue;
            }
            $this->bans->ban($visitor, $member, $days, $reason, $details);
            $applied[] = $step;
        }
        return $applied;
    }

    /** Multi-line text of up to $max characters. */
    private function note(string $text, int $max, string $field): string
    {
        $text = mb_trim(Str::clean($text));
        if (mb_strlen($text) > $max) {
            throw new ValidationException([$field => Runtime::translator()->get('warnings.error_note', ['max' => $max])]);
        }
        return $text;
    }
}
