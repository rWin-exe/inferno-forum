<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Webhook\Webhook;
use Inferno\Webhook\WebhookEvent;
use Inferno\Webhook\Webhooks;
use Inferno\Webhook\WebhookService;
use Inferno\Webhook\WebhookTarget;
use Uri\WhatWg\Url;

/**
 * Webhooks send board content to other servers, so like API keys they are
 * managed by full administrators only.
 */
#[RouteGroup(prefix: '/admin/webhooks', name: 'admin.webhooks', middleware: [RequireAdmin::class])]
final class WebhookController extends Controller
{
    public function __construct(
        private readonly Webhooks $webhooks,
        private readonly WebhookService $service,
        private readonly WebhookTarget $target,
        private readonly PrivilegeGuard $privileges,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $this->authorize($visitor);
        return $this->listPage(null);
    }

    #[Post('', name: '.create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $this->authorize($visitor);
        [$url, $events, $active] = $this->input($request);
        [$secret, $id] = $this->webhooks->create($url, $events, $active, $visitor->id);
        $this->log->record($visitor, 'webhook_create', 'webhook', $id, label: self::where($url));
        return $this->listPage($secret);
    }

    #[Get('/{id:int}', name: '.edit')]
    public function edit(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        return $this->editPage($this->webhooks->find($id) ?? $this->notFound(), null);
    }

    #[Post('/{id:int}', name: '.update')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $webhook = $this->webhooks->find($id) ?? $this->notFound();
        [$url, $events, $active] = $this->input($request);
        $before = $this->log->snapshot('webhooks', $webhook->id);
        $this->webhooks->update($webhook->id, $url, $events, $active);
        $after = $this->log->snapshot('webhooks', $webhook->id);
        // The address itself may carry a token: the log keeps only where it points.
        $changes = array_map(
            static fn (array $change): array => $change['field'] === 'url' ? Changes::one('url', self::where((string) ($before['url'] ?? '')), self::where($url)) : $change,
            Changes::between($before, $after, ['url', 'events', 'is_active']),
        );
        $this->log->record($visitor, 'webhook_update', 'webhook', $webhook->id, changes: $changes, label: self::where($url));
        $this->flash($this->t('webhooks.saved'));
        return $this->redirectTo('admin.webhooks.edit', ['id' => $webhook->id]);
    }

    #[Post('/{id:int}/test', name: '.test')]
    public function test(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $webhook = $this->webhooks->find($id) ?? $this->notFound();
        $this->service->ping($webhook);
        $this->flash($this->t('webhooks.test_sent'));
        return $this->redirectTo('admin.webhooks.edit', ['id' => $webhook->id]);
    }

    #[Post('/{id:int}/secret', name: '.secret')]
    public function secret(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $webhook = $this->webhooks->find($id) ?? $this->notFound();
        $secret = $this->webhooks->regenerateSecret($webhook->id);
        $this->log->record($visitor, 'webhook_secret', 'webhook', $webhook->id, changes: [Changes::one('secret', null, null)], label: self::where($webhook->url));
        return $this->editPage($webhook, $secret);
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $webhook = $this->webhooks->find($id) ?? $this->notFound();
        $this->webhooks->delete($webhook->id);
        $this->log->record($visitor, 'webhook_delete', 'webhook', $webhook->id, label: self::where($webhook->url));
        $this->flash($this->t('webhooks.deleted'));
        return $this->redirectTo('admin.webhooks');
    }

    private function listPage(?string $secret): Response
    {
        $webhooks = $this->webhooks->all();
        return $this->render('admin/webhooks/index', [
            'section' => 'webhooks',
            'webhooks' => $webhooks,
            'latest' => array_combine(
                array_map(static fn (Webhook $w): int => $w->id, $webhooks),
                array_map(fn (Webhook $w): ?array => $this->webhooks->deliveries($w->id, 1)[0] ?? null, $webhooks),
            ),
            'events' => WebhookEvent::subscribable(),
            'secret' => $secret,
        ]);
    }

    private function editPage(Webhook $webhook, ?string $secret): Response
    {
        return $this->render('admin/webhooks/edit', [
            'section' => 'webhooks',
            'webhook' => $webhook,
            'events' => WebhookEvent::subscribable(),
            'deliveries' => $this->webhooks->deliveries($webhook->id, 25),
            'secret' => $secret,
            'turnOffAfter' => \Inferno\Webhook\Webhooks::TURN_OFF_AFTER,
        ]);
    }

    /**
     * @return array{0: string, 1: list<WebhookEvent>, 2: bool}
     */
    private function input(Request $request): array
    {
        $url = trim($request->string('url'));
        $events = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): ?WebhookEvent => is_string($value) ? WebhookEvent::tryFrom($value) : null,
            is_array($request->body['events'] ?? null) ? $request->body['events'] : [],
        ), static fn (?WebhookEvent $e): bool => $e !== null && $e !== WebhookEvent::Ping), SORT_REGULAR));
        $errors = [];
        if (!$this->target->isValidUrl($url)) {
            $errors['url'] = $this->t('webhooks.url_invalid');
        }
        if ($events === []) {
            $errors['events'] = $this->t('webhooks.events_required');
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return [$url, $events, $request->bool('is_active')];
    }

    private function authorize(Visitor $visitor): void
    {
        $visitor->authorize(Permission::AdminSettings);
        if (!$this->privileges->isFullAdministrator($visitor)) {
            throw new ForbiddenException($this->t('webhooks.full_admins'));
        }
    }

    /** Where a webhook delivers, without the path: webhook addresses often carry a token there. */
    private static function where(string $url): string
    {
        $parsed = Url::parse($url);
        if ($parsed === null) {
            return '';
        }
        $port = $parsed->getPort();
        return $parsed->getScheme() . '://' . $parsed->getUnicodeHost() . ($port !== null ? ':' . $port : '') . '/…';
    }
}
