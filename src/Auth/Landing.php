<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\EarlyPost\EarlyOutcome;
use Inferno\EarlyPost\EarlyPost;
use Inferno\EarlyPost\EarlyPosts;
use Inferno\EarlyPost\EarlyPublisher;
use Inferno\Forum\ForumPolicy;
use Inferno\Http\LocalUrl;
use Inferno\Http\Request;
use Inferno\I18n\Translator;
use Inferno\Kernel\BoardAddress;
use Inferno\Routing\Router;
use Inferno\Session\Session;
use Inferno\Support\Value;
use Inferno\User\User;

/**
 * The step from guest to member, whichever way someone signs in: the session
 * becomes theirs, what they wrote before is posted, and they go on to it, or
 * to the page they came from.
 */
final readonly class Landing
{
    /** The page a visitor was on, or headed for, when they had to sign in. */
    public const string INTENDED = 'intended_url';

    public function __construct(
        private Authenticator $auth,
        private EarlyPosts $early,
        private EarlyPublisher $publisher,
        private ForumPolicy $policy,
        private Router $router,
        private Translator $translator,
        private BoardAddress $address,
    ) {
    }

    /**
     * Signs a member in.
     *
     * @param string $message what the next page tells them first
     * @param bool $onward whether they may go back to where they came from:
     *        not a new member who cannot take part yet
     * @param bool $report whether the sign-in can set off an alert (Authenticator::login())
     * @param EarlyOutcome|null $before what this request posted for them already
     * @return string the address of the next page
     */
    public function signIn(
        Session $session,
        User $user,
        Request $request,
        string $message,
        bool $remember = false,
        bool $onward = true,
        bool $report = true,
        ?EarlyOutcome $before = null,
    ): string {
        $written = Value::ints($session->pull(EarlyPosts::SESSION));
        $intended = Value::string($session->pull(self::INTENDED));
        $this->auth->login($session, $user, $remember, $request, $report);
        $this->early->claim($user->id, $written);
        return $this->arrive($session, $user, $message, $onward ? $intended : '', $before);
    }

    /**
     * Posts what waited for a member who is here now, for example because they
     * have just accepted the board's documents.
     *
     * @param string $target where they go if there is nothing to show them
     * @return string the address of the next page
     */
    public function arrive(Session $session, User $user, string $message, string $target = '', ?EarlyOutcome $before = null): string
    {
        $outcome = $this->publisher->publishFor($user->id);
        return $this->show($session, $before === null ? $outcome : $outcome->after($before), $message, $target);
    }

    /**
     * Tells the member on the next page what became of what they wrote, and
     * finds that page.
     */
    public function show(Session $session, EarlyOutcome $outcome, string $message, string $target = ''): string
    {
        $this->tell($session, $outcome, $message);
        $latest = $outcome->latest();
        $waiting = array_last($outcome->waiting);
        return match (true) {
            $outcome->failed > 0 => $this->router->url('early-posts'),
            $latest !== null => $this->router->url('post', ['id' => $latest->post->id]),
            $waiting !== null => $this->placeOf($waiting),
            default => LocalUrl::from($target, $this->address->path) ?: $this->router->url('home'),
        };
    }

    /**
     * The same for someone who opened a link from an e-mail in a browser
     * where the member is not signed in: they see the post if it is open to
     * them, and sign in to read why one failed.
     */
    public function showElsewhere(Visitor $reader, EarlyOutcome $outcome, string $message): string
    {
        $this->tell($reader->session, $outcome, $message);
        if ($outcome->failed > 0 && $reader->isGuest) {
            $reader->session->set(self::INTENDED, $this->router->url('early-posts'));
            return $this->router->url('login');
        }
        $latest = $outcome->latest();
        return $latest !== null && $this->policy->canViewPost($reader, $latest->post, $latest->thread)
            ? $this->router->url('post', ['id' => $latest->post->id])
            : $this->router->url('home');
    }

    private function tell(Session $session, EarlyOutcome $outcome, string $message): void
    {
        $session->flash('toast', [
            'type' => $outcome->failed > 0 ? 'error' : 'success',
            'message' => $outcome->isEmpty() ? $message : $message . ' ' . $this->describe($outcome),
        ]);
    }

    private function describe(EarlyOutcome $outcome): string
    {
        $sentences = [];
        $posted = count($outcome->posted);
        $latest = $outcome->latest();
        if ($posted === 1 && $latest !== null) {
            $sentences[] = $this->translator->get(match (true) {
                $latest->isThread => $latest->isHeld ? 'posting.thread_created_moderated' : 'posting.thread_created',
                default => $latest->isHeld ? 'posting.reply_moderated' : 'posting.reply_posted',
            });
        } elseif ($posted > 1) {
            $sentences[] = $this->translator->get('early.posted_many', ['count' => $posted]);
            if ($outcome->held() > 0) {
                $sentences[] = $this->translator->get('early.held_many', ['count' => $outcome->held()]);
            }
        }
        if ($outcome->failed > 0) {
            $sentences[] = $this->translator->get('early.failed', ['count' => $outcome->failed]);
        }
        if ($outcome->waiting !== []) {
            $sentences[] = $this->translator->get($outcome->documents ? 'early.waits_for_documents' : 'early.waits_for_account');
        }
        return implode(' ', $sentences);
    }

    /** The page the text belongs to: guests see it, and so do members whose account is not active yet. */
    private function placeOf(EarlyPost $early): string
    {
        return $early->isReply()
            ? $this->router->url('thread', ['id' => $early->threadId])
            : $this->router->url('forum', ['id' => $early->nodeId]);
    }
}
