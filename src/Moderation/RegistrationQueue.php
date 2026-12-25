<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\EarlyPost\EarlyOutcome;
use Inferno\EarlyPost\EarlyPost;
use Inferno\EarlyPost\EarlyPosts;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Invitation\InvitationOrigin;
use Inferno\Invitation\Invitations;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Privacy\AccountEraser;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\JoinNotifier;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\User\UserSummary;

use function Inferno\View\absolute_route;

/**
 * Registrations that wait for the team, where the board approves new members.
 *
 * Meanwhile the account browses as a guest. Approval makes it a member;
 * rejection deletes it, so that its name and address are free again. Either
 * way the applicant hears of it by e-mail, in their language. Approval comes
 * after the e-mail address is confirmed, so the team only sees addresses that
 * work.
 */
final readonly class RegistrationQueue
{
    public const int NOTE_MAX = 500;
    public const int REASON_MAX = 300;
    public const int PAGE = 100;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private UserRepository $users,
        private JoinNotifier $joins,
        private AccountEraser $eraser,
        private ModerationLog $log,
        private MemberAddresses $addresses,
        private JobQueue $queue,
        private LocaleNegotiator $locales,
        private Settings $settings,
        private Invitations $invitations,
        private EarlyPosts $early,
    ) {
    }

    /** Keeps what an applicant told the team, and from where they registered. */
    public function request(User $user, string $note, string $ip): void
    {
        $this->db->upsert('registration_requests', [
            'user_id' => $user->id,
            'note' => mb_substr(trim(Str::clean($note)), 0, self::NOTE_MAX),
            'ip' => $ip,
            'created_at' => $this->clock->timestamp(),
        ], ['user_id'], ['note', 'ip']);
    }

    public function count(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM users WHERE state = ?', [UserState::Moderated->value]);
    }

    /**
     * The waiting registrations, oldest first, with as much as the viewer may
     * see: the full address only for those who manage members, the addresses
     * the applicant used, and the accounts that share them, only for those
     * who may see IP addresses everywhere.
     *
     * What an applicant wrote before signing up is posted with the approval,
     * so whoever decides reads it here.
     *
     * @return list<array{member: UserSummary, id: int, email: string, note: string, provider: string, origin: InvitationOrigin|null, texts: list<EarlyPost>, registered_at: int, ips: list<string>, shared: list<array{member: UserSummary, ips: list<string>, last_at: int, banned: bool, state: string}>}>
     */
    public function pending(Visitor $visitor, int $limit = self::PAGE): array
    {
        $rows = $this->db->select(
            'SELECT u.id, u.email, u.created_at, r.note, r.ip,
                (SELECT p.name FROM user_identities i INNER JOIN auth_providers p ON p.id = i.provider_id WHERE i.user_id = u.id ORDER BY i.id LIMIT 1) AS provider
             FROM users u LEFT JOIN registration_requests r ON r.user_id = u.id
             WHERE u.state = ? ORDER BY u.created_at, u.id LIMIT ?',
            [UserState::Moderated->value, $limit],
        );
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $summaries = $this->users->summaries($ids);
        $origins = $this->invitations->origins($ids);
        $texts = $this->early->waitingForEach($ids);
        $fullAddress = $visitor->can(Permission::AdminMembers);
        $seeIps = $this->addresses->canView($visitor);

        $pending = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $email = (string) $row['email'];
            $ips = [];
            if ($seeIps) {
                $ips = array_values(array_unique(array_filter([
                    (string) ($row['ip'] ?? ''),
                    ...array_map(static fn (array $address): string => $address['ip'], $this->addresses->addresses($id)),
                ], static fn (string $ip): bool => $ip !== '')));
            }
            $pending[] = [
                'member' => $summaries[$id] ?? UserSummary::guest(''),
                'id' => $id,
                // The domain alone says most about a registration, and little about the person.
                'email' => $fullAddress ? $email : '…' . (string) strrchr($email, '@'),
                'note' => (string) ($row['note'] ?? ''),
                'provider' => (string) ($row['provider'] ?? ''),
                'origin' => $origins[$id] ?? null,
                'texts' => $texts[$id] ?? [],
                'registered_at' => (int) $row['created_at'],
                'ips' => $ips,
                'shared' => $ips === [] ? [] : $this->addresses->sharedWith($id, $ips),
            ];
        }
        return $pending;
    }

    /**
     * Makes a waiting account a member.
     *
     * @return User|null the member, or null when the registration no longer waits
     */
    public function approve(Visitor $moderator, int $userId): ?User
    {
        $changed = $this->db->transaction(function (Connection $db) use ($userId): int {
            $changed = $db->execute('UPDATE users SET state = ? WHERE id = ? AND state = ?', [UserState::Valid->value, $userId, UserState::Moderated->value]);
            if ($changed > 0) {
                $db->delete('registration_requests', ['user_id' => $userId]);
            }
            return $changed;
        });
        $member = $changed > 0 ? $this->users->find($userId) : null;
        if ($member === null) {
            return null;
        }
        $this->log->record($moderator, 'registration_approve', 'user', $member->id, $member->username, $member->id);
        $this->tellApproved($member, $this->joins->joined($member));
        return $member;
    }

    /**
     * An administrator made a waiting account active in the Admin control panel.
     *
     * @param EarlyOutcome $texts what became of what the applicant had written
     */
    public function approvedElsewhere(User $member, EarlyOutcome $texts): void
    {
        $this->db->delete('registration_requests', ['user_id' => $member->id]);
        $this->tellApproved($member, $texts);
    }

    /**
     * Turns a registration down: the account is deleted, and the applicant
     * learns why, if a reason is given.
     *
     * @return User|null the account as it was, or null when the registration no longer waits
     */
    public function reject(Visitor $moderator, int $userId, string $reason): ?User
    {
        $member = $this->users->find($userId);
        // Claimed first, so that two moderators deciding at once cannot both act.
        if ($member === null || $this->db->execute(
            'UPDATE users SET state = ? WHERE id = ? AND state = ?',
            [UserState::Disabled->value, $userId, UserState::Moderated->value],
        ) === 0) {
            return null;
        }
        $reason = mb_substr(trim(Str::clean($reason, multiline: false)), 0, self::REASON_MAX);
        // Erasing the account then takes its name and the reason out of the entry, as for any deleted account;
        // the applicant has the reason in the e-mail.
        $this->log->record($moderator, 'registration_reject', 'user', $member->id, $member->username, 0, $reason !== '' ? ['reason' => $reason] : []);
        $this->eraser->erase($member);
        $this->send($member, 'emails.registration_rejected_subject', 'registration_rejected', ['reason' => $reason]);
        return $member;
    }

    private function tellApproved(User $member, EarlyOutcome $texts): void
    {
        $latest = $texts->latest();
        $this->send($member, 'emails.registration_approved_subject', 'registration_approved', match (true) {
            $texts->failed > 0 => ['url' => absolute_route('early-posts'), 'wrote' => 'failed'],
            $latest !== null => ['url' => absolute_route('post', ['id' => $latest->post->id]), 'wrote' => $latest->isHeld ? 'held' : 'posted', 'title' => $latest->thread->title],
            default => ['url' => absolute_route('home'), 'wrote' => ''],
        });
    }

    /**
     * @param array<string, scalar> $data
     */
    private function send(User $member, string $subjectKey, string $template, array $data): void
    {
        $board = $this->settings->string(Setting::BoardTitle);
        SendMail::queue(
            $this->queue,
            $member->email,
            $member->username,
            $this->locales->forMember($member->locale),
            $subjectKey,
            ['board' => $board],
            $template,
            [...$data, 'name' => $member->username, 'board_name' => $board],
            timezone: $member->timezone,
        );
    }
}
