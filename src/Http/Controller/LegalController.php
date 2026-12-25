<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Landing;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Legal\LegalKind;
use Inferno\Legal\LegalService;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;

/**
 * The terms and the privacy policy, readable by everyone, and the page on
 * which members accept a new version.
 */
final class LegalController extends Controller
{
    public function __construct(
        private readonly LegalService $legal,
        private readonly Landing $landing,
    ) {
    }

    #[Get('/help/terms', name: 'legal.terms')]
    #[CacheForGuests]
    public function terms(Request $request, Visitor $visitor): Response
    {
        return $this->document(LegalKind::Terms, $request, $visitor);
    }

    #[Get('/help/privacy', name: 'legal.privacy')]
    #[CacheForGuests]
    public function privacy(Request $request, Visitor $visitor): Response
    {
        return $this->document(LegalKind::Privacy, $request, $visitor);
    }

    #[Get('/legal/accept', name: 'legal.accept', middleware: [RequireMember::class])]
    public function acceptForm(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $pending = $this->legal->pendingFor($user);
        if ($pending === []) {
            return $this->safeRedirect($request->string('return'), $this->url('home'));
        }
        return $this->render('legal/accept', [
            'documents' => array_map(fn (LegalKind $kind): ?\Inferno\Legal\LegalDocument => $this->legal->find($kind), $pending),
            'firstTime' => array_all($pending, static fn (LegalKind $kind): bool => $user->acceptedVersion($kind) === 0),
            'return' => $request->string('return'),
            'current' => $this->legal->current(),
        ]);
    }

    #[Post('/legal/accept', name: 'legal.accept.submit', middleware: [RequireMember::class])]
    public function accept(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        if (!$request->bool('accept')) {
            throw new ValidationException(['accept' => $this->t('legal.accept_required')]);
        }
        // A version published while the member was reading is shown to them first.
        if (!$this->legal->shownAreCurrent($request->input('legal_version'))) {
            throw new ValidationException(['accept' => $this->t('legal.changed_meanwhile')]);
        }
        $this->legal->accept($user, 'prompt');
        // What they wrote before signing in may have waited for this.
        return $this->redirect($this->landing->arrive($visitor->session, $user, $this->t('legal.accepted'), $request->string('return')));
    }

    /**
     * The current version, or an earlier one (?version=), with the list of
     * all versions and, for a member, when they accepted the one shown.
     */
    private function document(LegalKind $kind, Request $request, Visitor $visitor): Response
    {
        $current = $this->legal->find($kind) ?? $this->notFound();
        $asked = $request->int('version');
        $document = $asked > 0 && $asked !== $current->version ? ($this->legal->version($kind, $asked) ?? $this->notFound()) : $current;
        return $this->render('legal/document', [
            'document' => $document,
            'current' => $current,
            'versions' => $this->legal->history($kind, 100),
            'acceptedAt' => $visitor->isGuest ? 0 : $this->legal->acceptedAt($visitor->id, $kind, $document->version),
        ]);
    }
}
