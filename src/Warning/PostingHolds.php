<?php

declare(strict_types=1);

namespace Inferno\Warning;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\User\User;

/**
 * Members whose new posts wait for approval because their warning points
 * reached a step: until a time, until a moderator lifts it, or for as long
 * as their points stay at a step that says so (that kind is not stored,
 * it is worked out from the points as they post).
 */
final readonly class PostingHolds
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private WarningRules $rules,
        private ModerationLog $log,
    ) {
    }

    /**
     * The member's stored hold, if it has not ended: when it ends (0: when lifted) and why.
     *
     * @return array{expires_at: int, reason: string, created_at: int}|null
     */
    public function stored(int $userId): ?array
    {
        $row = $this->db->first(
            'SELECT expires_at, reason, created_at FROM posting_holds WHERE user_id = ? AND (expires_at = 0 OR expires_at > ?)',
            [$userId, $this->clock->timestamp()],
        );
        return $row === null ? null : ['expires_at' => (int) $row['expires_at'], 'reason' => (string) $row['reason'], 'created_at' => (int) $row['created_at']];
    }

    /**
     * Why the member's posts wait for approval, if they do: a stored hold, or
     * the points at which a hold lasts as long as the points do.
     *
     * @return array{expires_at: int, reason: string, created_at: int}|array{points: int}|null
     */
    public function current(User $member): ?array
    {
        $stored = $this->stored($member->id);
        if ($stored !== null) {
            return $stored;
        }
        $from = $member->warningPoints > 0 ? $this->rules->holdWhilePointsFrom() : 0;
        return $from > 0 && $member->warningPoints >= $from ? ['points' => $from] : null;
    }

    public function isHeld(User $member): bool
    {
        return $this->current($member) !== null;
    }

    /**
     * Holds the member's posts for some days (0: until lifted); a longer hold
     * they already have stays as it is. Returns whether anything changed.
     *
     * @param array<string, scalar|null> $details for the moderation log
     */
    public function hold(Visitor $by, User $member, int $days, string $reason, array $details = []): bool
    {
        $now = $this->clock->timestamp();
        $days = max(0, $days);
        $until = $days === 0 ? 0 : $now + $days * 86_400;
        return $this->db->transaction(function (Connection $db) use ($by, $member, $days, $until, $reason, $details, $now): bool {
            $current = $this->stored($member->id);
            if ($current !== null && ($current['expires_at'] === 0 || ($until !== 0 && $current['expires_at'] >= $until))) {
                return false;
            }
            $db->upsert('posting_holds', [
                'user_id' => $member->id,
                'expires_at' => $until,
                'reason' => mb_substr($reason, 0, 255),
                'created_by_user_id' => $by->id,
                'created_at' => $now,
            ], ['user_id']);
            $this->log->record($by, 'member_hold', 'user', $member->id, $member->username, $member->id, ['days' => $days, ...$details]);
            return true;
        });
    }

    /**
     * Lifts a stored hold early. A hold that lasts as long as the points does
     * not end this way, only when warnings expire or are withdrawn.
     */
    public function lift(Visitor $visitor, User $member): bool
    {
        if (!$visitor->can(Permission::ModWarnMembers)) {
            throw new ForbiddenException();
        }
        return $this->db->transaction(function (Connection $db) use ($visitor, $member): bool {
            $active = $this->stored($member->id) !== null;
            // One that has ended goes too, without a log entry.
            $db->delete('posting_holds', ['user_id' => $member->id]);
            if ($active) {
                $this->log->record($visitor, 'member_hold_lift', 'user', $member->id, $member->username, $member->id);
            }
            return $active;
        });
    }

    /** Clears away holds that have ended; returns how many. */
    public function prune(): int
    {
        return $this->db->execute('DELETE FROM posting_holds WHERE expires_at > 0 AND expires_at <= ?', [$this->clock->timestamp()]);
    }
}
