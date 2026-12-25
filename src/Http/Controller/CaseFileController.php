<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Invitation\Invitations;
use Inferno\Moderation\BanService;
use Inferno\Moderation\CaseFile;
use Inferno\Moderation\MemberAddresses;
use Inferno\Moderation\MemberNotes;
use Inferno\Moderation\ModerationLog;
use Inferno\Moderation\ProfileCleanup;
use Inferno\Moderation\SpamCleaner;
use Inferno\Permission\Permission;
use Inferno\Profile\ProfileFieldService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Security\RateLimiter;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UsernameHistory;
use Inferno\Validation\Field;
use Inferno\Warning\PostingHolds;
use Inferno\Warning\WarningService;
use Time\Duration;

/**
 * A member's case file: what staff know about them, notes to keep, and a
 * ban or its end, all in one place.
 */
#[RouteGroup(prefix: '/mod/members', name: 'mod.member', middleware: [RequireMember::class])]
final class CaseFileController extends Controller
{
    /** How long a ban made here can be, in days; 0 is until lifted. */
    public const array BAN_DAYS = [1, 3, 7, 14, 30, 90, 365, 0];

    public function __construct(
        private readonly CaseFile $caseFile,
        private readonly MemberNotes $notes,
        private readonly MemberAddresses $addresses,
        private readonly BanService $bans,
        private readonly UserRepository $users,
        private readonly UsernameHistory $names,
        private readonly WarningService $warnings,
        private readonly SpamCleaner $spam,
        private readonly RateLimiter $limiter,
        private readonly ProfileCleanup $cleanup,
        private readonly ProfileFieldService $fields,
        private readonly PostingHolds $holds,
        private readonly ModerationLog $log,
        private readonly Invitations $invitations,
    ) {
    }

    #[Get('/{id:int}', name: '')]
    public function show(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->member($visitor, $id);
        $sections = $this->caseFile->sections($visitor);
        $section = in_array($request->string('show'), $sections, true) ? $request->string('show') : 'all';
        $page = $request->page();
        $timeline = $this->caseFile->timeline($visitor, $member, $section, $page);
        $ban = $this->bans->current($member->id);
        $showAddresses = $this->addresses->canView($visitor);
        $addresses = $showAddresses ? $this->addresses->addresses($member->id) : [];

        return $this->render('mod/case-file', [
            'member' => $member,
            'summary' => $this->caseFile->summary($visitor, $member),
            'sections' => $sections,
            'section' => $section,
            'entries' => $timeline['entries'],
            'page' => $page,
            'pages' => max(1, (int) ceil($timeline['total'] / CaseFile::PER_PAGE)),
            'ban' => $ban,
            'bannedBy' => $ban === null || $ban['banned_by_user_id'] === 0 ? null : $this->users->summaries([$ban['banned_by_user_id']])[$ban['banned_by_user_id']] ?? null,
            'canBan' => $this->bans->refusal($visitor, $member) === null,
            'banDays' => self::BAN_DAYS,
            'canWarn' => $this->warnings->refusal($visitor, $member) === null,
            // Whether the member's posts wait for approval because of warning points.
            'hold' => $this->holds->current($member),
            'canLiftHold' => $visitor->can(Permission::ModWarnMembers),
            'canClean' => $this->spam->refusal($visitor, $member) === null,
            'cleanupParts' => $this->cleanup->refusal($visitor, $member) === null ? $this->cleanup->filled($member) : null,
            'profileFields' => $this->fields->visibleValues($visitor, $member->id),
            'formerNames' => $this->names->forUser($member->id),
            'origin' => $this->invitations->origins([$member->id])[$member->id] ?? null,
            'invited' => $this->invitations->invitedBy($member->id),
            'showAddresses' => $showAddresses,
            'addresses' => $addresses,
            'sharedWith' => $showAddresses ? $this->addresses->sharedWith($member->id, array_column($addresses, 'ip')) : [],
            'maxNote' => MemberNotes::MAX_LENGTH,
        ]);
    }

    #[Post('/{id:int}/notes', name: '.note')]
    public function addNote(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->member($visitor, $id);
        $input = $this->validate($request, ['note' => Field::textarea()->required()->max(MemberNotes::MAX_LENGTH)]);
        $this->throttle($visitor);
        if ($this->notes->add($visitor, $member->id, $input->string('note')) === null) {
            throw new ValidationException(['note' => $this->t('validation.required')]);
        }
        $this->flash($this->t('case_file.note_added'));
        return $this->redirectTo('mod.member', ['id' => $member->id], fragment: 'timeline');
    }

    #[Post('/{id:int}/notes/{note:int}/delete', name: '.note.delete')]
    public function deleteNote(Visitor $visitor, int $id, int $note): Response
    {
        $member = $this->member($visitor, $id);
        $found = $this->notes->find($note);
        if ($found === null || $found->userId !== $member->id) {
            $this->notFound();
        }
        if (!$this->notes->canDelete($visitor, $found)) {
            throw new ForbiddenException();
        }
        $this->notes->delete($found);
        if ($found->authorId !== $visitor->id) {
            $this->log->record($visitor, 'member_note_delete', 'user', $member->id, $member->username, $member->id);
        }
        $this->flash($this->t('case_file.note_deleted'));
        return $this->redirectTo('mod.member', ['id' => $member->id], fragment: 'timeline');
    }

    #[Post('/{id:int}/ban', name: '.ban')]
    public function ban(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->member($visitor, $id);
        $refusal = $this->bans->refusal($visitor, $member);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        $this->throttle($visitor);
        if ($request->bool('lift')) {
            if ($this->bans->lift($visitor, $member)) {
                $this->flash($this->t('moderation.unbanned'));
            }
            return $this->redirectTo('mod.member', ['id' => $member->id]);
        }
        $input = $this->validate($request, [
            'days' => Field::choice(array_map(strval(...), self::BAN_DAYS))->required(),
            'reason' => Field::text()->required()->max(255),
        ]);
        $this->bans->ban($visitor, $member, (int) $input->string('days'), $input->string('reason'));
        $this->flash($this->t('moderation.banned'));
        return $this->redirectTo('mod.member', ['id' => $member->id]);
    }

    private function member(Visitor $visitor, int $id): User
    {
        $member = $this->users->find($id) ?? $this->notFound();
        $refusal = $this->caseFile->refusal($visitor, $member);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        return $member;
    }

    private function throttle(Visitor $visitor): void
    {
        $wait = $this->limiter->hit(RateLimiter::bucket('case-file', (string) $visitor->id), 60, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
    }
}
