<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Alert\Alert;
use Inferno\Alert\AlertService;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\View\Runtime;

final class AlertController extends Controller
{
    private const int PER_PAGE = 30;

    public function __construct(
        private readonly AlertService $alerts,
        private readonly ContentTranslations $translations,
    ) {
    }

    #[Get('/alerts', name: 'alerts', middleware: [RequireMember::class])]
    public function index(Request $request, Visitor $visitor): Response
    {
        $page = $request->page();
        $alerts = $this->alerts->recent($visitor->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $total = $this->alerts->count($visitor->id);
        $this->alerts->markAllViewed($visitor->id);
        return $this->render('alerts/index', [
            'alerts' => $this->present($alerts),
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    /** Dropdown content; opening it marks alerts as seen. */
    #[Get('/alerts/popup', name: 'alerts.popup', middleware: [RequireMember::class])]
    public function popup(Visitor $visitor): Response
    {
        $alerts = $this->alerts->recent($visitor->id, 12);
        $this->alerts->markAllViewed($visitor->id);
        return $this->render('alerts/_popup', ['alerts' => $this->present($alerts)]);
    }

    #[Get('/alerts/{id:int}/go', name: 'alert.go', middleware: [RequireMember::class])]
    public function go(Visitor $visitor, int $id): Response
    {
        $alert = array_find($this->alerts->recent($visitor->id, 200), static fn (Alert $a): bool => $a->id === $id);
        if ($alert === null) {
            $this->notFound();
        }
        $this->alerts->markRead($visitor->id, $alert->id);
        return $this->redirect($this->targetUrl($alert));
    }

    /** Lightweight counters for polling (no session write, no rendering). */
    #[Get('/api/badges', name: 'badges')]
    public function badges(Visitor $visitor): Response
    {
        $response = $this->json([
            'alerts' => $visitor->user->alertsUnread ?? 0,
            'conversations' => $visitor->user->conversationsUnread ?? 0,
        ]);
        return $response;
    }

    #[Post('/alerts/read-all', name: 'alerts.read-all', middleware: [RequireMember::class])]
    public function readAll(Visitor $visitor): Response
    {
        $this->alerts->markAllViewed($visitor->id);
        return $this->redirectTo('alerts');
    }

    /**
     * @param list<Alert> $alerts
     * @return list<array{alert: Alert, url: string, text: string}>
     */
    private function present(array $alerts): array
    {
        return array_map(fn (Alert $alert): array => [
            'alert' => $alert,
            'url' => $this->url('alert.go', ['id' => $alert->id]),
            'text' => $alert->text(Runtime::translator(), $this->translations),
        ], $alerts);
    }

    private function targetUrl(Alert $alert): string
    {
        [$route, $parameters, $query] = $alert->target();
        return $this->url($route, $parameters, $query);
    }
}
