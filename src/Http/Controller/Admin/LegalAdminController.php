<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Legal\LegalKind;
use Inferno\Legal\LegalService;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * Publishing new versions of the terms and the privacy policy.
 */
#[RouteGroup(prefix: '/admin/legal', name: 'admin.legal', middleware: [RequireAdmin::class])]
final class LegalAdminController extends Controller
{
    public function __construct(
        private readonly LegalService $legal,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $documents = [];
        foreach (LegalKind::cases() as $kind) {
            $documents[$kind->value] = ['kind' => $kind, 'current' => $this->legal->find($kind), 'history' => $this->legal->history($kind), 'accepted' => $this->legal->acceptanceCounts($kind)];
        }
        return $this->render('admin/legal', ['section' => 'legal', 'documents' => $documents]);
    }

    #[Post('/{kind:alpha}', name: '.publish')]
    public function publish(Request $request, Visitor $visitor, string $kind): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $legalKind = LegalKind::tryFrom($kind) ?? $this->notFound();
        $document = $this->legal->publish($visitor, $legalKind, $request->string($legalKind->value . '_body'), $request->bool('require_acceptance'), $request->string($legalKind->value . '_note'));
        $this->log->record($visitor, 'legal_publish', 'legal', $document->id, ['kind' => $legalKind->value, 'version' => $document->version, 'required' => $document->requiresAcceptance]);
        $this->flash($this->t('legal.published', ['version' => $document->version]));
        return $this->redirectTo('admin.legal');
    }
}
