<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Response;
use Inferno\Invitation\Invitations;
use Inferno\Routing\Attribute\Get;
use Inferno\User\SignUp;

/**
 * Where an invitation's link leads: the invitation is kept in the session
 * and the invited goes on to the registration page, which shows who invites
 * them, or why the invitation does not work any more.
 */
final class InvitationController extends Controller
{
    public function __construct(private readonly Invitations $invitations)
    {
    }

    #[Get('/invite/{code:token}', name: 'invite')]
    public function open(Visitor $visitor, string $code): Response
    {
        $invitation = $this->invitations->byCode($code) ?? throw new NotFoundException($this->t('invitations.unknown'));
        if (!$visitor->isGuest) {
            $this->flash($this->t($invitation->createdBy === $visitor->id ? 'invitations.your_own' : 'invitations.for_others'), 'error');
            return $this->redirectTo('home');
        }
        $visitor->session->set(SignUp::INVITATION, $code);
        return $this->redirectTo('register');
    }
}
