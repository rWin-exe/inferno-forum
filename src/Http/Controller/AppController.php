<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Appearance\AppearanceService;
use Inferno\Auth\SignInAlerts;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Language;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Paths;
use Inferno\Push\PushService;
use Inferno\Push\PushSubscriptions;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\View\Engine;

use function Inferno\View\asset;

/**
 * The board as an installable web app: the manifest, the service worker
 * with its offline page, and push subscriptions for each browser.
 */
final class AppController extends Controller
{
    public function __construct(
        private readonly Settings $settings,
        private readonly LocaleNegotiator $locales,
        private readonly PushService $push,
        private readonly PushSubscriptions $subscriptions,
        private readonly Paths $paths,
        private readonly Engine $view,
        private readonly AppearanceService $appearance,
        private readonly SignInAlerts $signIns,
        private readonly ContentTranslations $translations,
    ) {
    }

    #[Get('/manifest.webmanifest', name: 'manifest')]
    public function manifest(): Response
    {
        $title = $this->settings->string(Setting::BoardTitle);
        $look = $this->appearance->forPages();
        $icons = $look['icon'] !== null
            ? [
                ['src' => $look['icon']['192'], 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => $look['icon']['512'], 'sizes' => '512x512', 'type' => 'image/png'],
                ['src' => $look['icon']['maskable'], 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ]
            : [
                ['src' => asset('img/app-icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => asset('img/app-icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png'],
                ['src' => asset('img/app-icon-maskable.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
                ['src' => asset('img/favicon.svg'), 'sizes' => 'any', 'type' => 'image/svg+xml'],
            ];
        // The splash screen and title bar of the installed app; a manifest has one colour, so the board's default scheme picks it.
        $colour = $look['colours'][$this->appearance->defaultScheme() === 'dark' ? 'dark' : 'light'];
        $manifest = [
            'id' => $this->url('home'),
            'name' => $title,
            'short_name' => mb_strlen($title) <= 15 ? $title : mb_substr($title, 0, 14) . '…',
            'description' => $this->translations->text(Translatable::Setting, 0, Setting::BoardDescription->value, $this->settings->string(Setting::BoardDescription), $this->locales->defaultLocale()),
            'lang' => Language::tag($this->locales->defaultLocale()),
            'dir' => Language::direction($this->locales->defaultLocale()),
            'start_url' => $this->url('home'),
            'scope' => $this->url('home'),
            'display' => 'standalone',
            'background_color' => $colour,
            'theme_color' => $colour,
            'icons' => $icons,
            'shortcuts' => [
                ['name' => $this->t('common.whats_new'), 'url' => $this->url('whats-new')],
                ['name' => $this->t('common.search'), 'url' => $this->url('search')],
            ],
        ];
        return new Response(json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, [
            'Content-Type' => 'application/manifest+json; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * The service worker, from the root so it may serve every page. Its
     * version follows its own source and the stylesheet, so a new release
     * replaces the offline page cached with an older one.
     */
    #[Get('/sw.js', name: 'service-worker')]
    public function serviceWorker(): Response
    {
        $source = file_get_contents($this->paths->base('resources/js/sw.js'));
        if ($source === false) {
            throw new NotFoundException();
        }
        $look = $this->appearance->forPages();
        $version = substr(hash('xxh128', $source . asset('css/app.css') . asset('img/icons.svg') . $look['theme'] . json_encode($look['icon'])), 0, 12);
        $script = strtr($source, [
            '__VERSION__' => $version,
            '__OFFLINE_URL__' => $this->url('offline'),
            '__RENEW_URL__' => $this->url('push.renew'),
        ]);
        return new Response($script, 200, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }

    /**
     * What the service worker shows when a page cannot be loaded. It never
     * contains anything about the visitor: the worker keeps it for everyone
     * who uses the browser.
     */
    #[Get('/offline', name: 'offline')]
    public function offline(): Response
    {
        return new Response($this->view->render('offline', []), 200, ['Cache-Control' => 'no-store']);
    }

    /** Subscribes this browser (the result of PushManager.subscribe()). */
    #[Post('/account/push', name: 'push.subscribe', middleware: [RequireMember::class])]
    public function subscribe(Request $request, Visitor $visitor): Response
    {
        if (!$this->push->enabled()) {
            throw new NotFoundException();
        }
        $subscription = is_array($request->body['subscription'] ?? null) ? $request->body['subscription'] : [];
        $this->subscriptions->subscribe($visitor->id, $subscription, PushSubscriptions::device($request->userAgent()), $this->signIns->browserHash($visitor->id, $request));
        // The page reloads to show the device list, with this confirmation.
        $this->flash($this->t('push.turned_on'));
        return $this->json(['subscribed' => true]);
    }

    /** Removes a browser: this one (by its endpoint) or one from the device list (by id). */
    #[Post('/account/push/remove', name: 'push.remove', middleware: [RequireMember::class])]
    public function remove(Request $request, Visitor $visitor): Response
    {
        $endpoint = $request->string('endpoint');
        $removed = $endpoint !== ''
            ? $this->subscriptions->removeEndpoint($visitor->id, $endpoint)
            : $this->subscriptions->removeForUser($visitor->id, $request->int('id'));
        if ($request->wantsJson()) {
            $this->flash($this->t('push.turned_off'));
            return $this->json(['subscribed' => false, 'removed' => $removed]);
        }
        $this->flash($this->t('push.device_removed'));
        return $this->redirect($this->url('account.preferences', [], [], 'push'));
    }

    /**
     * The service worker reports a replaced subscription (pushsubscriptionchange).
     * The old endpoint, which only that browser knows, identifies it.
     */
    #[Post('/push/renew', name: 'push.renew', csrf: false)]
    public function renew(Request $request): Response
    {
        $subscription = is_array($request->body['subscription'] ?? null) ? $request->body['subscription'] : [];
        $renewed = $this->push->enabled() ? $this->subscriptions->renew($request->string('old_endpoint'), $subscription) : null;
        return $this->json(['renewed' => $renewed !== null], $renewed !== null ? 200 : 404);
    }
}
