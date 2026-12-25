<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\MemberAddresses;
use Inferno\Moderation\RegistrationBlocks;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * The addresses that may not register for now: who caused each block, why,
 * and until when. Whoever may ban members lifts them; whoever may also see
 * IP addresses adds them by hand.
 */
#[RouteGroup(prefix: '/mod/registration-blocks', name: 'mod.registration-blocks', middleware: [RequireMember::class])]
final class RegistrationBlockController extends Controller
{
    public function __construct(
        private readonly RegistrationBlocks $blocks,
        private readonly MemberAddresses $addresses,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ModBanMembers);
        return $this->render('mod/registration-blocks', [
            'blocks' => $this->blocks->active($visitor),
            'canAdd' => $this->addresses->canView($visitor),
            'defaultDays' => min(RegistrationBlocks::DEFAULT_DAYS, $this->blocks->maxDays()),
            'maxDays' => $this->blocks->maxDays(),
            'reasonMax' => RegistrationBlocks::REASON_MAX,
        ]);
    }

    #[Post('', name: '.add')]
    public function add(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ModBanMembers);
        if (!$this->addresses->canView($visitor)) {
            throw new ForbiddenException();
        }
        if ($this->blocks->add($visitor, $request->string('ip'), $request->int('days', RegistrationBlocks::DEFAULT_DAYS), $request->string('reason'))) {
            $this->flash($this->t('moderation.block_added'));
        } else {
            $this->flash($this->t('moderation.block_invalid'), 'error');
        }
        return $this->redirectTo('mod.registration-blocks');
    }

    #[Post('/{id:int}/lift', name: '.lift')]
    public function lift(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::ModBanMembers);
        $lifted = $this->blocks->lift($visitor, $id);
        $this->flash($this->t($lifted ? 'moderation.block_lifted' : 'moderation.block_gone'), $lifted ? 'success' : 'error');
        return $this->redirectTo('mod.registration-blocks');
    }
}
