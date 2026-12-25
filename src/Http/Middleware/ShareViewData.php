<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Appearance\AppearanceService;
use Inferno\Auth\Visitor;
use Inferno\EarlyPost\EarlyPosts;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Language;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Environment;
use Inferno\Layout\Menu;
use Inferno\Layout\MenuPlace;
use Inferno\Legal\LegalService;
use Inferno\Moderation\BanService;
use Inferno\Notice\NoticeService;
use Inferno\Routing\Router;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;
use Inferno\System\TasksByVisits;
use Inferno\User\RegistrationMode;
use Inferno\User\SignUp;
use Inferno\User\UserState;
use Inferno\View\Engine;
use Inferno\View\Runtime;
use Override;

use function Inferno\View\asset;

/**
 * Shares the data every page template relies on (board info, flash
 * messages, client configuration), so it is defined even for error pages
 * rendered before routing.
 */
final readonly class ShareViewData implements Middleware
{
    /** Phrases for the times on a page, which the client-side code keeps current. */
    private const array TIME_PHRASES = [
        'time.just_now', 'time.minutes_ago', 'time.hours_ago', 'time.today_at', 'time.yesterday_at', 'time.weekday_at',
        'time.in_a_moment', 'time.in_minutes', 'time.in_hours', 'time.tomorrow_at',
    ];

    /** Phrases the client-side code needs. */
    private const array CLIENT_PHRASES = [
        ...self::TIME_PHRASES, 'common.link_copied', 'common.copied', 'common.loading',
        'posting.uploading', 'posting.uploaded', 'posting.waiting_for_upload', 'posting.nothing_to_preview', 'posting.draft_saved', 'posting.suggestions',
        'forum.new_replies_available', 'forum.new_replies_status', 'conversations.new_messages', 'conversations.new_messages_status', 'errors.server_error',
        'emoji.insert', 'emoji.search', 'emoji.none_found', 'emoji.suggestions',
        'embeds.notice', 'embeds.load', 'embeds.remember', 'embeds.title', 'embeds.image_notice', 'embeds.image_load', 'embeds.image_remember',
        'attachments.gif_play', 'attachments.gif_pause',
        'passkeys.cancelled',
        'posting.quote', 'posting.multi_quote', 'posting.quotes_collected', 'posting.quotes_full', 'posting.quotes_missing',
        'posting.quote_selection', 'posting.quote_unavailable', 'common.close', 'common.label_unread',
        'posting.sample_bold', 'posting.sample_italic', 'posting.sample_text', 'posting.sample_link', 'posting.sample_code', 'posting.sample_spoiler',
        'posting.characters_left', 'posting.characters_over',
    ];

    public function __construct(
        private Engine $view,
        private Settings $settings,
        private Translator $translator,
        private Router $router,
        private Environment $environment,
        private LocaleNegotiator $locales,
        private NoticeService $notices,
        private LegalService $legal,
        private AppearanceService $appearance,
        private Clock $clock,
        private BanService $bans,
        private Menu $menu,
        private \Inferno\Moderation\StaffWork $staffWork,
        private EarlyPosts $early,
        private ContentTranslations $translations,
        private TasksByVisits $tasks,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $visitor = $request->attribute('visitor');
        \assert($visitor instanceof Visitor);
        $session = $visitor->session;

        $this->view->share('board', [
            'title' => $this->settings->string(Setting::BoardTitle),
            'description' => $this->translations->setting(Setting::BoardDescription, $this->settings->string(Setting::BoardDescription)),
            'closed' => $this->settings->bool(Setting::BoardClosed),
            // Shown to the team while the board is closed, if still ahead.
            'reopens_at' => ($at = $this->settings->int(Setting::BoardReopensAt)) > $this->clock->timestamp() ? $at : null,
        ]);
        $this->view->share('locale', $this->translator->locale());
        $this->view->share('appearance', $this->appearance->forPages());
        if ($request->isEmbedded()) {
            // A frame on another website has no header, footer or notices, and its script only looks after the times.
            $this->view->share('jsConfig', $this->times($visitor, self::TIME_PHRASES));
            return $next->handle($request);
        }
        $this->view->share('languages', $this->locales->options());
        $this->view->share('boardNotices', $this->notices->forVisitor($visitor, $session, $request->path() === '/'));
        // A banned member learns until when, and why.
        $this->view->share('ownBan', $visitor->user?->isBanned === true ? $this->bans->current($visitor->id) : null);
        $this->view->share('legalDocuments', array_map(static fn (): bool => true, $this->legal->current()));
        $this->view->share('menus', [
            'main' => $this->menu->for($visitor, MenuPlace::Main),
            'footer' => $this->menu->for($visitor, MenuPlace::Footer),
        ]);
        // Work waiting for the team, for the badge in the header (counted at most once a minute).
        $this->view->share('staffWork', $visitor->isModerator() ? $this->staffWork->count($visitor) : null);
        $this->view->share('routeName', '');
        $this->view->share('routeVariant', '');
        $this->view->share('toast', $session->flashed('toast'));
        $this->view->share('notice', $session->flashed('notice'));
        $this->view->share('debug', $this->environment->exposesErrors());
        // Signing in or registering from a page comes back to it.
        $return = $this->returnTarget($request);
        $this->view->share('loginUrl', $this->router->url('login', [], ['return' => $return]));
        $this->view->share('registerUrl', $this->router->url('register', [], ['return' => $return]));
        // Where nobody can register, or only with an invitation that was not opened, no button leads there.
        $mode = RegistrationMode::of($this->settings);
        $this->view->share('registrationMode', $mode->value);
        $this->view->share('registrationOffered', $visitor->isGuest && ($mode === RegistrationMode::Open || ($mode === RegistrationMode::Invite && $session->has(SignUp::INVITATION))));

        // What someone wrote before signing in, while it still waits for that or for their account.
        $this->view->share('earlyWaiting', match (true) {
            $visitor->user === null => count($this->early->unclaimed(Value::ints($session->get(EarlyPosts::SESSION)))),
            in_array($visitor->user->state, [UserState::EmailPending, UserState::Moderated], true) => $this->early->countWaitingFor($visitor->id),
            default => 0,
        });

        $this->view->share('jsConfig', [
            ...$this->times($visitor, self::CLIENT_PHRASES),
            'user' => $visitor->id,
            'routes' => [
                'preview' => $this->router->url('preview'),
                'upload' => $this->router->url('attachment.upload'),
                // Guests write as well (EarlyWriting), but names are suggested to members only.
                'mentions' => $visitor->isGuest ? null : $this->router->url('members.suggest'),
                'tags' => $visitor->isGuest ? null : $this->router->url('tags.suggest'),
                'alertsPopup' => $this->router->url('alerts.popup'),
                'badges' => $this->router->url('badges'),
                'linkCards' => $this->router->url('link-cards'),
                'emoji' => $this->router->url('emoji'),
                'draft' => $this->router->url('draft.save'),
                'timezone' => $visitor->isGuest ? null : $this->router->url('account.timezone'),
                'serviceWorker' => $this->router->url('service-worker'),
                // Only where PHP cannot run the background tasks itself after the page was sent.
                'tasks' => !TasksByVisits::canFollowTheAnswer() && $this->tasks->isUpToThisVisit() ? $this->router->url('cron.visit') : null,
            ],
            'icons' => asset('img/icons.svg'),
            'pollSeconds' => 60,
            'maxImageSide' => $this->settings->int(Setting::MaxImageSide),
            'maxMessage' => $this->settings->int(Setting::MaxMessageLength),
        ]);

        return $next->handle($request);
    }

    /**
     * What the script needs to word the times on a page as the server does.
     *
     * @param list<string> $phrases the phrases it may use
     * @return array{locale: string, timezone: string, followsBrowser: bool, phrases: array<string, string>}
     */
    private function times(Visitor $visitor, array $phrases): array
    {
        return [
            'locale' => Language::tag($this->translator->locale()),
            'timezone' => Runtime::timezone()->getName(),
            // Guests, and members who chose no time zone, see the times in their browser's.
            'followsBrowser' => $visitor->user === null || $visitor->user->timezoneAuto,
            'phrases' => array_combine($phrases, array_map(fn (string $key): string => $this->translator->get($key), $phrases)),
        ];
    }

    /** The page to come back to after signing in, if there is one worth coming back to. */
    private function returnTarget(Request $request): ?string
    {
        $path = $request->path();
        if (!$request->isMethod('GET') || $path === '/' || preg_match('~^/(login|register|logout|password|auth|account/confirm)(/|$)~', $path) === 1) {
            return null;
        }
        $target = $request->target();
        return strlen($target) <= 500 ? $target : $path;
    }
}
