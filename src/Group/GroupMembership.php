<?php

declare(strict_types=1);

namespace Inferno\Group;

use Inferno\Admin\PrivilegeGuard;
use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionHolders;
use Inferno\Support\Str;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;

/**
 * Getting into groups and out of them without an administrator deciding
 * each time: joining open groups, asking to join, invitations, and what the
 * members who lead a group decide.
 *
 * - Only ordinary groups can be joined or led: none of the board's own and
 *   none with a staff right, checked again at every step, so that nobody
 *   gains staff rights this way when a group is given some later.
 * - Such a membership is always an additional one. Who has the group as
 *   their main group neither leaves it nor is removed from it here.
 * - Nobody is put into a group without having asked or agreed. Only
 *   administrators do that, on the member's page in the Admin CP.
 * - What leaders decide is in the moderation log, with the group's name.
 */
final readonly class GroupMembership
{
    public const int NOTE_MAX = 500;
    public const int REASON_MAX = 300;

    /** Days until someone who was declined may ask again by themselves. */
    public const int WAIT_AFTER_DECLINE = 7;
    /** Days until someone who was removed may join or ask again by themselves. */
    public const int WAIT_AFTER_REMOVAL = 30;
    /** Days until someone who refused an invitation may be invited again. */
    public const int WAIT_AFTER_REFUSAL = 30;

    private const int DAY = 86400;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private UserRepository $users,
        private PrivilegeGuard $guard,
        private PermissionHolders $holders,
        private AlertService $alerts,
        private ModerationLog $log,
    ) {
    }

    public function standing(Visitor $visitor, Group $group): GroupStanding
    {
        return $this->standings($visitor, [$group])[$group->id] ?? new GroupStanding();
    }

    /**
     * What the visitor is to each of the groups and may do there.
     *
     * @param list<Group> $groups
     * @return array<int, GroupStanding> by group id
     */
    public function standings(Visitor $visitor, array $groups): array
    {
        // Looking at the board as another group sees it, an administrator's own groups do not count.
        $user = $visitor->viewingAs === null ? $visitor->user : null;
        if ($user === null || $groups === []) {
            return array_map(static fn (): GroupStanding => new GroupStanding(), array_column($groups, null, 'id'));
        }
        $ids = array_map(static fn (Group $group): int => $group->id, $groups);
        $rows = [];
        foreach ($this->db->select('SELECT group_id, state, reason, note, decided_at FROM group_requests WHERE user_id = ? AND group_id IN (?)', [$user->id, $ids]) as $row) {
            $rows[(int) $row['group_id']] = $row;
        }
        $led = $this->db->ints('SELECT group_id FROM group_leaders WHERE user_id = ? AND group_id IN (?)', [$user->id, $ids]);
        $ordinary = $this->guard->ordinaryGroups();
        $active = $user->state === UserState::Valid && !$user->isBanned;
        $managesMembers = $visitor->can(Permission::AdminMembers);

        $standings = [];
        foreach ($groups as $group) {
            $row = $rows[$group->id] ?? null;
            $state = $row !== null ? RequestState::tryFrom((string) $row['state']) : null;
            $isMember = in_array($group->id, $user->groupIds, true);
            $isMain = $group->id === $user->primaryGroupId;
            $isLeader = in_array($group->id, $led, true);
            $usable = $active && $group->access !== GroupAccess::Internal && isset($ordinary[$group->id]);
            $waitsUntil = $row !== null && $state !== null ? $this->waitsUntil($state, (int) $row['decided_at']) : 0;
            $mayEnter = $usable && !$isMember;
            $canJoin = $mayEnter && ($state === RequestState::Invited || $isLeader || ($group->access === GroupAccess::Open && $waitsUntil === 0));
            $standings[$group->id] = new GroupStanding(
                isMember: $isMember,
                isMainGroup: $isMain,
                isLeader: $isLeader,
                canManage: $usable && ($isLeader || $managesMembers),
                state: $isMember ? null : $state,
                reason: $isMember || $row === null ? '' : (string) ($state === RequestState::Invited ? $row['note'] : $row['reason']),
                waitsUntil: $isMember ? 0 : $waitsUntil,
                canJoin: $canJoin,
                canRequest: $mayEnter && !$canJoin && $group->access === GroupAccess::Request && $state !== RequestState::Requested && $waitsUntil === 0,
                canLeave: $usable && $isMember && !$isMain,
            );
        }
        return $standings;
    }

    /**
     * Joins an open group, accepts an invitation, or joins the group one leads.
     *
     * @return bool false when that is not possible, or no longer
     */
    public function join(Visitor $visitor, Group $group): bool
    {
        if (!$this->standing($visitor, $group)->canJoin) {
            return false;
        }
        $this->enter($visitor->id, $group);
        $this->answered($visitor->id, $group);
        return true;
    }

    /**
     * Asks the group's leaders to be let in; without leaders, who manages
     * members decides.
     *
     * @return bool false when that is not possible, or no longer
     */
    public function request(Visitor $visitor, Group $group, string $note): bool
    {
        $member = $visitor->requireMember();
        if (!$this->standing($visitor, $group)->canRequest) {
            return false;
        }
        $note = $this->text($note, self::NOTE_MAX, 'note', multiline: true);
        $this->db->transaction(function () use ($member, $group, $note): void {
            $this->store($group->id, $member->id, RequestState::Requested, note: $note);
            foreach ($this->decidersOf($group) as $userId) {
                $this->alerts->send($userId, $member->summary(), AlertType::GroupRequest, 'group', $group->id, ['group' => $group->originalTitle]);
            }
        });
        return true;
    }

    /** Takes back a request that nobody decided yet. */
    public function withdraw(Visitor $visitor, Group $group): bool
    {
        if ($this->db->delete('group_requests', ['group_id' => $group->id, 'user_id' => $visitor->requireMember()->id, 'state' => RequestState::Requested->value]) === 0) {
            return false;
        }
        $this->alerts->retract(AlertType::GroupRequest, 'group', $group->id, $visitor->id);
        return true;
    }

    /** Turns an invitation down. The leaders see no more of it than that it is gone. */
    public function refuse(Visitor $visitor, Group $group): bool
    {
        if (!$this->decide($group->id, $visitor->requireMember()->id, RequestState::Invited, RequestState::Refused, 0, '')) {
            return false;
        }
        $this->answered($visitor->id, $group);
        return true;
    }

    public function leave(Visitor $visitor, Group $group): bool
    {
        return $this->standing($visitor, $group)->canLeave && $this->users->removeFromGroup($visitor->id, $group->id);
    }

    /** Stops leading the group; only an administrator makes someone a leader again. */
    public function stepDown(Visitor $visitor, Group $group): bool
    {
        if (!$this->removeLeader($group, $visitor->requireMember()->id)) {
            return false;
        }
        $this->log->record($visitor, 'group_step_down', 'user', $visitor->id, $visitor->username, $visitor->id, ['group' => $group->originalTitle, 'group_id' => $group->id]);
        return true;
    }

    /**
     * Lets in a member who asked.
     *
     * @return bool false when the request is gone: withdrawn or decided by someone else
     */
    public function accept(Visitor $visitor, Group $group, User $member): bool
    {
        $this->requireManager($visitor, $group);
        $accepted = $this->db->transaction(function (Connection $db) use ($group, $member): bool {
            // Deleting first decides which of two leaders accepted.
            if (!$this->mayBeIn($member) || $db->delete('group_requests', ['group_id' => $group->id, 'user_id' => $member->id, 'state' => RequestState::Requested->value]) === 0) {
                return false;
            }
            $this->enter($member->id, $group);
            return true;
        });
        if ($accepted) {
            $this->alerts->retract(AlertType::GroupRequest, 'group', $group->id, $member->id);
            $this->alerts->send($member->id, null, AlertType::GroupAccepted, 'group', $group->id, ['group' => $group->originalTitle]);
            $this->record($visitor, 'group_accept', $group, $member);
        }
        return $accepted;
    }

    /** Turns down a member who asked, who is told so with the reason. */
    public function decline(Visitor $visitor, Group $group, User $member, string $reason): bool
    {
        $this->requireManager($visitor, $group);
        $reason = $this->text($reason, self::REASON_MAX, 'reason');
        if (!$this->decide($group->id, $member->id, RequestState::Requested, RequestState::Declined, $visitor->id, $reason)) {
            return false;
        }
        $this->alerts->retract(AlertType::GroupRequest, 'group', $group->id, $member->id);
        $this->alerts->send($member->id, null, AlertType::GroupDeclined, 'group', $group->id, ['group' => $group->originalTitle, 'reason' => $reason]);
        $this->record($visitor, 'group_decline', $group, $member, $reason);
        return true;
    }

    /**
     * Invites a member by name, who joins by accepting. Who has asked
     * already is let in at once.
     *
     * @return array{member: User, joined: bool}
     */
    public function invite(Visitor $visitor, Group $group, string $username, string $note): array
    {
        $this->requireManager($visitor, $group);
        // "@Name", as in a mention, names the same member.
        $username = ltrim(Str::squish(Str::clean($username, multiline: false)), '@');
        $input = ['username' => $username, 'note' => $note];
        $member = $username === '' ? null : $this->users->findByUsername($username);
        if ($member === null || !$this->mayBeIn($member)) {
            throw new ValidationException(['username' => Runtime::translator()->get('groups.invite_error_member')], $input);
        }
        if (in_array($group->id, $member->groupIds, true)) {
            throw new ValidationException(['username' => Runtime::translator()->get('groups.invite_error_already', ['name' => $member->username])], $input);
        }
        $note = $this->text($note, self::REASON_MAX, 'note', $input);
        $row = $this->db->first('SELECT state, decided_at FROM group_requests WHERE group_id = ? AND user_id = ?', [$group->id, $member->id]);
        $state = $row !== null ? RequestState::tryFrom((string) $row['state']) : null;
        if ($state === RequestState::Requested && $this->accept($visitor, $group, $member)) {
            return ['member' => $member, 'joined' => true];
        }
        if ($state === RequestState::Invited) {
            throw new ValidationException(['username' => Runtime::translator()->get('groups.invite_error_invited', ['name' => $member->username])], $input);
        }
        if ($state === RequestState::Refused && (int) ($row['decided_at'] ?? 0) + self::WAIT_AFTER_REFUSAL * self::DAY > $this->clock->timestamp()) {
            throw new ValidationException(['username' => Runtime::translator()->get('groups.invite_error_refused', ['name' => $member->username])], $input);
        }
        $this->store($group->id, $member->id, RequestState::Invited, note: $note, actorId: $visitor->id);
        $this->alerts->send($member->id, $visitor->requireMember()->summary(), AlertType::GroupInvite, 'group', $group->id, ['group' => $group->originalTitle]);
        $this->record($visitor, 'group_invite', $group, $member);
        return ['member' => $member, 'joined' => false];
    }

    /** Takes back an invitation that was not answered yet. */
    public function revoke(Visitor $visitor, Group $group, User $member): bool
    {
        $this->requireManager($visitor, $group);
        if ($this->db->delete('group_requests', ['group_id' => $group->id, 'user_id' => $member->id, 'state' => RequestState::Invited->value]) === 0) {
            return false;
        }
        $this->alerts->retract(AlertType::GroupInvite, 'group', $group->id, userId: $member->id);
        return true;
    }

    /** Whether the visitor may take this member out of the group: leaders cannot remove each other. */
    public function canRemove(Visitor $visitor, GroupStanding $standing, int $memberId, bool $isMainGroup, bool $isLeader): bool
    {
        return $standing->canManage && !$isMainGroup && $memberId !== $visitor->id && (!$isLeader || $visitor->can(Permission::AdminMembers));
    }

    /** Takes a member out of the group, who is told so with the reason. */
    public function remove(Visitor $visitor, Group $group, User $member, string $reason): bool
    {
        $standing = $this->requireManager($visitor, $group);
        $isLeader = $this->db->scalar('SELECT 1 FROM group_leaders WHERE group_id = ? AND user_id = ?', [$group->id, $member->id]) !== null;
        $this->require($this->canRemove($visitor, $standing, $member->id, $member->primaryGroupId === $group->id, $isLeader));
        $reason = $this->text($reason, self::REASON_MAX, 'reason');
        $removed = $this->db->transaction(function () use ($visitor, $group, $member, $reason): bool {
            if (!$this->users->removeFromGroup($member->id, $group->id)) {
                return false;
            }
            $this->store($group->id, $member->id, RequestState::Removed, actorId: $visitor->id, reason: $reason);
            return true;
        });
        if ($removed) {
            $this->alerts->send($member->id, null, AlertType::GroupRemoved, 'group', $group->id, ['group' => $group->originalTitle, 'reason' => $reason]);
            $this->record($visitor, 'group_remove', $group, $member, $reason);
        }
        return $removed;
    }

    /**
     * Makes a member a leader of the group (an administrator's decision; the
     * caller records it).
     *
     * @return bool false when they lead it already
     */
    public function addLeader(Group $group, User $member): bool
    {
        if (!$this->db->insertIgnore('group_leaders', ['group_id' => $group->id, 'user_id' => $member->id, 'created_at' => $this->clock->timestamp()], ['group_id', 'user_id'])) {
            return false;
        }
        $this->alerts->send($member->id, null, AlertType::GroupLeader, 'group', $group->id, ['group' => $group->originalTitle]);
        return true;
    }

    public function removeLeader(Group $group, int $userId): bool
    {
        return $this->db->delete('group_leaders', ['group_id' => $group->id, 'user_id' => $userId]) > 0;
    }

    /** Drops a group's requests and invitations once it is one that only administrators deal with. */
    public function close(int $groupId): void
    {
        $this->db->delete('group_requests', ['group_id' => $groupId]);
        foreach ([AlertType::GroupRequest, AlertType::GroupInvite] as $type) {
            $this->alerts->retract($type, 'group', $groupId);
        }
    }

    /** Forgets everything kept here about a group that is deleted; alerts about it would lead nowhere. */
    public function forget(int $groupId): void
    {
        $this->close($groupId);
        $this->db->delete('group_leaders', ['group_id' => $groupId]);
        // Links of the board that led into it still bring new members, without a group.
        $this->db->update('invitations', ['group_id' => 0], ['group_id' => $groupId]);
        foreach ([AlertType::GroupAccepted, AlertType::GroupDeclined, AlertType::GroupRemoved, AlertType::GroupLeader] as $type) {
            $this->alerts->retract($type, 'group', $groupId);
        }
    }

    /** Forgets answers that no longer keep anyone from anything. */
    public function prune(): int
    {
        $now = $this->clock->timestamp();
        $removed = 0;
        foreach ([
            [RequestState::Declined, self::WAIT_AFTER_DECLINE],
            [RequestState::Removed, self::WAIT_AFTER_REMOVAL],
            [RequestState::Refused, self::WAIT_AFTER_REFUSAL],
        ] as [$state, $days]) {
            $removed += $this->db->execute('DELETE FROM group_requests WHERE state = ? AND decided_at <= ?', [$state->value, $now - $days * self::DAY]);
        }
        return $removed;
    }

    /**
     * Who hears of a new request: the leaders who can decide, or whoever may
     * manage members while there are none.
     *
     * @return list<int>
     */
    private function decidersOf(Group $group): array
    {
        $leaders = $this->db->ints(
            'SELECT l.user_id FROM group_leaders l INNER JOIN users u ON u.id = l.user_id WHERE l.group_id = ? AND u.state = ? AND u.is_banned = ? ORDER BY l.user_id',
            [$group->id, UserState::Valid->value, false],
        );
        return $leaders !== [] ? $leaders : $this->holders->userIds(Permission::AdminMembers, limit: 50);
    }

    private function enter(int $userId, Group $group): void
    {
        $this->users->addToGroup($userId, $group->id);
        // Whoever invited, asked or declined before: that is settled now.
        $this->db->delete('group_requests', ['group_id' => $group->id, 'user_id' => $userId]);
    }

    /** An invitation that was answered, from wherever, no longer counts as news. */
    private function answered(int $userId, Group $group): void
    {
        $alert = $this->alerts->unviewed($userId, AlertType::GroupInvite, 'group', $group->id);
        if ($alert !== null) {
            $this->alerts->markViewed($userId, [$alert->id]);
        }
    }

    private function store(int $groupId, int $userId, RequestState $state, string $note = '', int $actorId = 0, string $reason = ''): void
    {
        $now = $this->clock->timestamp();
        $open = $state === RequestState::Requested || $state === RequestState::Invited;
        $this->db->upsert('group_requests', [
            'group_id' => $groupId,
            'user_id' => $userId,
            'state' => $state->value,
            'note' => $note,
            'reason' => $reason,
            'actor_user_id' => $actorId,
            'created_at' => $now,
            'decided_at' => $open ? 0 : $now,
        ], ['group_id', 'user_id']);
    }

    /** Answers an open request or invitation, unless it was answered or withdrawn meanwhile. */
    private function decide(int $groupId, int $userId, RequestState $from, RequestState $to, int $actorId, string $reason): bool
    {
        return $this->db->update(
            'group_requests',
            ['state' => $to->value, 'reason' => $reason, 'actor_user_id' => $actorId, 'decided_at' => $this->clock->timestamp()],
            ['group_id' => $groupId, 'user_id' => $userId, 'state' => $from->value],
        ) > 0;
    }

    /** Until when a member who was declined or removed waits, 0 when they need not. */
    private function waitsUntil(RequestState $state, int $decidedAt): int
    {
        $until = match ($state) {
            RequestState::Declined => $decidedAt + self::WAIT_AFTER_DECLINE * self::DAY,
            RequestState::Removed => $decidedAt + self::WAIT_AFTER_REMOVAL * self::DAY,
            default => 0,
        };
        return $until > $this->clock->timestamp() ? $until : 0;
    }

    private function mayBeIn(User $member): bool
    {
        return $member->state === UserState::Valid && !$member->isBanned;
    }

    private function requireManager(Visitor $visitor, Group $group): GroupStanding
    {
        $standing = $this->standing($visitor, $group);
        $this->require($standing->canManage);
        return $standing;
    }

    private function require(bool $allowed): void
    {
        if (!$allowed) {
            throw new ForbiddenException();
        }
    }

    private function record(Visitor $visitor, string $action, Group $group, User $member, string $reason = ''): void
    {
        $this->log->record($visitor, $action, 'user', $member->id, $member->username, $member->id, ['group' => $group->originalTitle, 'group_id' => $group->id, ...($reason !== '' ? ['reason' => $reason] : [])]);
    }

    /**
     * What someone wrote to go with a request or a decision.
     *
     * @param array<string, string> $input what else was entered, to show the form again
     */
    private function text(string $text, int $max, string $field, array $input = [], bool $multiline = false): string
    {
        $text = Str::clean($text, $multiline);
        $text = $multiline ? mb_trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? $text) : Str::squish($text);
        if (mb_strlen($text) > $max) {
            throw new ValidationException([$field => Runtime::translator()->get('validation.max_length', ['max' => $max])], [...$input, $field => $text]);
        }
        return $text;
    }
}
