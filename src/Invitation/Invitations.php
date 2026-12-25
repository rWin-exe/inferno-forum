<?php

declare(strict_types=1);

namespace Inferno\Invitation;

use Inferno\Admin\PrivilegeGuard;
use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionHolders;
use Inferno\Security\Keyring;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;

use function Inferno\View\absolute_route;

/**
 * Links that bring new members to the board.
 *
 * - Members whose group may invite people make personal invitations: for a
 *   few people and a few weeks at most, within a limit the board sets. They
 *   work only while the inviter is an active member who may still invite.
 * - Administrators make links of the board, for an event or a class: for any
 *   number of people, without an end, into a group, past the team's approval.
 * - The board writes to nobody: whoever invites passes the link on, so no
 *   address of someone who is not a member ends up here.
 * - The link is signed. Nobody finds one by trying, and a copy of the
 *   database alone does not contain any.
 */
final readonly class Invitations
{
    public const int NOTE_MAX = 500;
    public const int TITLE_MAX = 100;
    /** How long a personal invitation can last, in days. */
    public const array DAYS = ['1', '7', '14', '30'];
    /** How long a link of the board can last, in days; 0 until it is withdrawn. */
    public const array BOARD_DAYS = ['7', '30', '90', '365', '0'];
    /** People a single personal invitation can be for, whatever the limit allows. */
    public const int PEOPLE_MAX = 50;
    /** The days within which a member's invitations count against the limit. */
    public const int LIMIT_DAYS = 30;
    /** Days a personal invitation stays in its inviter's list after it ended. */
    private const int KEEP_DAYS = 90;
    /** Members named in a list with each invitation. */
    private const int NAMED = 12;

    private const int DAY = 86_400;
    /** Characters of the signature in a link: 132 bits. */
    private const int SIGNATURE_LENGTH = 22;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Keyring $keyring,
        private Settings $settings,
        private PermissionHolders $holders,
        private PrivilegeGuard $guard,
        private UserRepository $users,
        private AlertService $alerts,
    ) {
    }

    /**
     * How many more people the member may invite now, or null for no limit.
     * What counts are the places of invitations that still work and the
     * people who used the others, over the last LIMIT_DAYS days: withdrawing
     * an unused invitation gives its places back.
     */
    public function left(Visitor $visitor): ?int
    {
        $limit = $this->settings->int(Setting::InvitationLimit);
        if ($limit === 0 || $visitor->can(Permission::AdminMembers)) {
            return null;
        }
        $now = $this->clock->timestamp();
        $taken = (int) $this->db->scalar(
            'SELECT COALESCE(SUM(CASE WHEN revoked_at = 0 AND expires_at > ? THEN max_uses ELSE uses END), 0)
             FROM invitations WHERE created_by_user_id = ? AND for_board = ? AND created_at > ?',
            [$now, $visitor->id, false, $now - self::LIMIT_DAYS * self::DAY],
        );
        return max(0, $limit - $taken);
    }

    /**
     * Makes a personal invitation.
     *
     * @throws ValidationException when it is for more people than the limit leaves
     */
    public function invite(Visitor $visitor, string $note, int $days, int $people): Invitation
    {
        return $this->db->transaction(function (Connection $db) use ($visitor, $note, $days, $people): Invitation {
            // Two forms sent at once must not both take the last places.
            $db->scalar('SELECT id FROM users WHERE id = ?' . $db->dialect->lockRows(), [$visitor->id]);
            $left = $this->left($visitor);
            if ($left !== null && $people > $left) {
                throw new ValidationException(
                    ['people' => Runtime::translator()->get('invitations.over_limit', ['left' => $left])],
                    ['note' => $note, 'days' => (string) $days, 'people' => (string) $people],
                );
            }
            return $this->create($visitor, false, '', $note, $days, $people, 0, false);
        });
    }

    /**
     * Makes a link of the board. The caller checks that the visitor may manage
     * members and that the group is an ordinary one.
     *
     * @param int $days 0 for a link without an end
     * @param int $people 0 for any number
     */
    public function createLink(Visitor $visitor, string $title, string $note, int $days, int $people, int $groupId, bool $skipsApproval): Invitation
    {
        return $this->create($visitor, true, $title, $note, $days, $people, $groupId, $skipsApproval);
    }

    /** @return bool whether it still worked, or would have worked again */
    public function revoke(Invitation $invitation): bool
    {
        return $this->db->execute('UPDATE invitations SET revoked_at = ? WHERE id = ? AND revoked_at = 0', [$this->clock->timestamp(), $invitation->id]) > 0;
    }

    public function find(int $id): ?Invitation
    {
        $row = $this->db->first('SELECT * FROM invitations WHERE id = ?', [$id]);
        return $row === null ? null : Invitation::fromRow($row);
    }

    /** The invitation a link belongs to, whether it still works or not; null for a link nobody here gave out. */
    public function byCode(string $code): ?Invitation
    {
        if (preg_match('/^([1-9][0-9]{0,17})-[A-Za-z0-9_-]{' . self::SIGNATURE_LENGTH . '}$/D', $code, $match) !== 1) {
            return null;
        }
        $invitation = $this->find((int) $match[1]);
        return $invitation !== null && hash_equals($this->code($invitation), $code) ? $invitation : null;
    }

    /** What stands in the link after /invite/. */
    public function code(Invitation $invitation): string
    {
        $signature = $this->keyring->mac('invitation', $invitation->id . ':' . $invitation->secret);
        return $invitation->id . '-' . substr(sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), 0, self::SIGNATURE_LENGTH);
    }

    public function url(Invitation $invitation): string
    {
        return absolute_route('invite', ['code' => $this->code($invitation)]);
    }

    /** What the invited sees of the invitation behind this link. */
    public function open(string $code): ?OpenedInvitation
    {
        $invitation = $this->byCode($code);
        if ($invitation === null) {
            return null;
        }
        return new OpenedInvitation(
            $invitation,
            $this->states([$invitation])[$invitation->id],
            $invitation->forBoard ? null : $this->users->summaries([$invitation->createdBy])[$invitation->createdBy] ?? null,
            $invitation->groupId === 0 ? '' : $this->guard->ordinaryGroups()[$invitation->groupId] ?? '',
        );
    }

    /**
     * Takes one of the invitation's places for a new account and notes who
     * brought it. To be called in the transaction that creates the account,
     * which has to be given up when no place is left.
     */
    public function redeem(Invitation $invitation, User $member): bool
    {
        $now = $this->clock->timestamp();
        $taken = $this->db->execute(
            'UPDATE invitations SET uses = uses + 1
             WHERE id = ? AND revoked_at = 0 AND (expires_at = 0 OR expires_at > ?) AND (max_uses = 0 OR uses < max_uses)',
            [$invitation->id, $now],
        );
        if ($taken === 0) {
            return false;
        }
        $this->db->insert('invited_members', [
            'user_id' => $member->id,
            'invitation_id' => $invitation->id,
            'inviter_user_id' => $invitation->forBoard ? 0 : $invitation->createdBy,
            'skips_approval' => $invitation->skipsApproval,
            'created_at' => $now,
        ], idColumn: null);
        // Asked again at this moment: a group that was given a staff right meanwhile takes nobody in this way.
        if ($invitation->groupId > 0 && isset($this->guard->ordinaryGroups()[$invitation->groupId])) {
            $this->users->addToGroup($member->id, $invitation->groupId);
        }
        return true;
    }

    /** Whether the member came by an invitation that spares them the team's approval. */
    public function skipsApproval(int $userId): bool
    {
        return $this->db->scalar('SELECT 1 FROM invited_members WHERE user_id = ? AND skips_approval = ?', [$userId, true]) !== null;
    }

    /** A member's account became active: whoever invited them hears of it. */
    public function joined(User $member): void
    {
        $inviter = (int) $this->db->scalar('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$member->id]);
        if ($inviter > 0) {
            $this->alerts->send($inviter, $member->summary(), AlertType::Invited, 'user', $member->id);
        }
    }

    /**
     * How members came to the board: by whose invitation, or through which
     * link of the board. Members who came by themselves are left out.
     *
     * @param list<int> $userIds
     * @return array<int, InvitationOrigin> by member
     */
    public function origins(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT m.user_id, m.inviter_user_id, m.created_at, i.title FROM invited_members m LEFT JOIN invitations i ON i.id = m.invitation_id AND i.for_board = ? WHERE m.user_id IN (?)',
            [true, $userIds],
        );
        $inviters = $this->users->summaries(array_values(array_unique(array_filter(array_map(static fn (array $row): int => (int) $row['inviter_user_id'], $rows)))));
        $origins = [];
        foreach ($rows as $row) {
            $origins[(int) $row['user_id']] = new InvitationOrigin(
                $inviters[(int) $row['inviter_user_id']] ?? null,
                (string) ($row['title'] ?? ''),
                (int) $row['created_at'],
            );
        }
        return $origins;
    }

    /**
     * The active members a member invited, latest first.
     *
     * @return list<array{member: UserSummary, at: int, banned: bool, messages: int}>
     */
    public function invitedBy(int $userId, int $limit = 100): array
    {
        return array_map(static fn (array $row): array => [
            'member' => UserSummary::fromRow($row),
            'at' => (int) $row['invited_at'],
            'banned' => (bool) $row['is_banned'],
            'messages' => (int) $row['message_count'],
        ], $this->db->select(
            'SELECT u.id, u.username, u.avatar_version, g.style, u.is_banned, u.message_count, m.created_at AS invited_at
             FROM invited_members m INNER JOIN users u ON u.id = m.user_id LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE m.inviter_user_id = ? AND u.state = ? ORDER BY m.created_at DESC, u.id DESC LIMIT ' . max(1, $limit),
            [$userId, UserState::Valid->value],
        ));
    }

    /**
     * A member's own invitations: those that work first, then the ended ones.
     *
     * @return list<ListedInvitation>
     */
    public function of(int $userId): array
    {
        return $this->listed($this->db->select(
            'SELECT * FROM invitations WHERE created_by_user_id = ? AND for_board = ? ORDER BY created_at DESC, id DESC LIMIT 200',
            [$userId, false],
        ));
    }

    /**
     * The links of the board, or the invitations of its members, a page at a
     * time, latest first.
     *
     * @return list<ListedInvitation>
     */
    public function all(bool $forBoard, int $limit, int $offset = 0): array
    {
        return $this->listed($this->db->select(
            'SELECT * FROM invitations WHERE for_board = ? ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?',
            [$forBoard, max(1, $limit), max(0, $offset)],
        ), sort: false);
    }

    public function count(bool $forBoard): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM invitations WHERE for_board = ?', [$forBoard]);
    }

    /** The invitation as its giver sees it, with the link to pass on. */
    public function listedOne(Invitation $invitation): ListedInvitation
    {
        return $this->present([$invitation])[0];
    }

    /** Forgets personal invitations some time after they ended. Who came by them stays known. */
    public function prune(): int
    {
        $before = $this->clock->timestamp() - self::KEEP_DAYS * self::DAY;
        return $this->db->execute(
            'DELETE FROM invitations WHERE for_board = ? AND ((expires_at > 0 AND expires_at <= ?) OR (revoked_at > 0 AND revoked_at <= ?))',
            [false, $before, $before],
        );
    }

    private function create(Visitor $visitor, bool $forBoard, string $title, string $note, int $days, int $people, int $groupId, bool $skipsApproval): Invitation
    {
        $now = $this->clock->timestamp();
        $id = $this->db->insert('invitations', [
            'secret' => bin2hex(random_bytes(16)),
            'created_by_user_id' => $visitor->id,
            'for_board' => $forBoard,
            'title' => mb_substr(trim(Str::clean($title, multiline: false)), 0, self::TITLE_MAX),
            'note' => mb_substr(trim(Str::clean($note)), 0, self::NOTE_MAX),
            'group_id' => $groupId,
            'skips_approval' => $skipsApproval,
            'max_uses' => max(0, $people),
            'uses' => 0,
            'created_at' => $now,
            'expires_at' => $days > 0 ? $now + $days * self::DAY : 0,
            'revoked_at' => 0,
        ]);
        return $this->find($id) ?? throw new \LogicException('Invitation vanished after creation.');
    }

    /**
     * Whether each invitation lets someone in now. Personal ones also depend
     * on their inviter, looked up once for all of them.
     *
     * @param list<Invitation> $invitations
     * @return array<int, InvitationState> by invitation
     */
    private function states(array $invitations): array
    {
        $now = $this->clock->timestamp();
        $inviters = [];
        foreach ($invitations as $invitation) {
            if (!$invitation->forBoard && $invitation->state($now) === InvitationState::Open) {
                $inviters[$invitation->createdBy] = true;
            }
        }
        $may = $this->holders->among(array_keys($inviters), Permission::InvitePeople);
        $states = [];
        foreach ($invitations as $invitation) {
            $state = $invitation->state($now);
            $states[$invitation->id] = $state === InvitationState::Open && !$invitation->forBoard && !in_array($invitation->createdBy, $may, true)
                ? InvitationState::Suspended
                : $state;
        }
        return $states;
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     * @return list<ListedInvitation>
     */
    private function listed(array $rows, bool $sort = true): array
    {
        $listed = $this->present(array_map(Invitation::fromRow(...), $rows));
        if ($sort) {
            // Stable, so each part stays in the order it was read.
            usort($listed, static fn (ListedInvitation $a, ListedInvitation $b): int => ($a->state === InvitationState::Open ? 0 : 1) <=> ($b->state === InvitationState::Open ? 0 : 1));
        }
        return $listed;
    }

    /**
     * @param list<Invitation> $invitations
     * @return list<ListedInvitation>
     */
    private function present(array $invitations): array
    {
        if ($invitations === []) {
            return [];
        }
        $ids = array_map(static fn (Invitation $invitation): int => $invitation->id, $invitations);
        $states = $this->states($invitations);
        $creators = $this->users->summaries(array_values(array_unique(array_map(static fn (Invitation $invitation): int => $invitation->createdBy, $invitations))));
        $groups = $this->guard->ordinaryGroups();
        $counts = [];
        foreach ($this->db->select(
            'SELECT m.invitation_id, u.state, COUNT(*) AS n FROM invited_members m INNER JOIN users u ON u.id = m.user_id WHERE m.invitation_id IN (?) GROUP BY m.invitation_id, u.state',
            [$ids],
        ) as $row) {
            $counts[(int) $row['invitation_id']][(string) $row['state']] = (int) $row['n'];
        }
        $joined = [];
        foreach ($this->db->select(
            'SELECT x.invitation_id, x.id, x.username, x.avatar_version, x.style FROM (
                SELECT m.invitation_id, u.id, u.username, u.avatar_version, g.style, ROW_NUMBER() OVER (PARTITION BY m.invitation_id ORDER BY m.created_at DESC, u.id DESC) AS place
                FROM invited_members m INNER JOIN users u ON u.id = m.user_id LEFT JOIN user_groups g ON g.id = u.primary_group_id
                WHERE m.invitation_id IN (?) AND u.state = ?
             ) x WHERE x.place <= ? ORDER BY x.invitation_id, x.place',
            [$ids, UserState::Valid->value, self::NAMED],
        ) as $row) {
            $joined[(int) $row['invitation_id']][] = UserSummary::fromRow($row);
        }
        return array_map(fn (Invitation $invitation): ListedInvitation => new ListedInvitation(
            $invitation,
            $states[$invitation->id],
            $this->url($invitation),
            $creators[$invitation->createdBy] ?? null,
            $groups[$invitation->groupId] ?? '',
            $joined[$invitation->id] ?? [],
            $counts[$invitation->id][UserState::Valid->value] ?? 0,
            ($counts[$invitation->id][UserState::EmailPending->value] ?? 0) + ($counts[$invitation->id][UserState::Moderated->value] ?? 0),
        ), $invitations);
    }
}
