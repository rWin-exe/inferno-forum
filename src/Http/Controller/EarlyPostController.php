<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Alert\AlertService;
use Inferno\Auth\Visitor;
use Inferno\EarlyPost\EarlyPost;
use Inferno\EarlyPost\EarlyPosts;
use Inferno\EarlyPost\EarlyPublisher;
use Inferno\EarlyPost\EarlyWriting;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\Thread;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\View\Engine;

/**
 * What someone wrote before signing in: a member's texts that still wait for
 * the account or could not be posted, with the reason. Guests see theirs on
 * the pages for signing up and in, and can discard them here as well.
 */
#[RouteGroup(prefix: '/early-posts', name: 'early-posts')]
final class EarlyPostController extends Controller
{
    public function __construct(
        private readonly EarlyPosts $early,
        private readonly EarlyPublisher $publisher,
        private readonly EarlyWriting $writing,
        private readonly AlertService $alerts,
        private readonly Engine $view,
    ) {
    }

    #[Get('', name: '', middleware: [RequireMember::class])]
    public function index(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $texts = $this->early->of($user->id);
        $viewed = $this->alerts->markContentViewed($user->id, 'early_post', array_map(static fn (EarlyPost $early): int => $early->id, $texts));
        if ($viewed > 0) {
            // The header badge was loaded with the member before this request changed it.
            $this->view->share('alertsUnread', max(0, $user->alertsUnread - $viewed));
        }
        return $this->render('early/index', [
            'texts' => array_map(fn (EarlyPost $early): array => [
                'early' => $early,
                // Whether they could post it by hand now.
                'isOpen' => $early->hasFailed() && $this->publisher->isOpenTo($visitor, $early),
            ], $texts),
            'days' => EarlyPosts::KEEP_DAYS,
        ]);
    }

    /** Puts a text that was not posted into the editor it was meant for. */
    #[Post('/{id:int}/edit', name: '.edit', middleware: [RequireMember::class])]
    public function edit(Visitor $visitor, int $id): Response
    {
        $early = $this->early->find($visitor->id, $id);
        if ($early === null || !$early->hasFailed()) {
            $this->notFound();
        }
        try {
            $place = $this->publisher->moveToDraft($visitor, $early);
        } catch (ValidationException $e) {
            $this->flash($e->getMessage(), 'error');
            return $this->redirectTo('early-posts');
        }
        if ($place === null) {
            // Closed or gone since the page was shown, which now says so.
            return $this->redirectTo('early-posts');
        }
        $this->flash($this->t('early.opened'));
        if ($place instanceof Thread) {
            return $this->redirectTo('thread', ['id' => $place->id, 'slug' => $place->slug()], fragment: 'reply');
        }
        // A draft keeps the title and the text: what else was chosen is in the form this once.
        $this->session()->flash('old', [
            'thread_type' => $early->type->value, 'prefix_id' => $early->prefixId, 'tags' => implode(', ', $early->tags),
            ...ThreadFieldValues::toInput($early->answers),
        ]);
        return $this->redirectTo('thread.create', ['id' => $place->id]);
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Request $request, Visitor $visitor, int $id): Response
    {
        if ($visitor->isGuest ? $this->writing->discard($visitor, $id) : $this->early->delete($visitor->id, $id)) {
            $this->flash($this->t('early.deleted'));
        }
        return $visitor->isGuest
            ? $this->safeRedirect($request->string('return'), $this->url('login'))
            : $this->redirectTo('early-posts');
    }
}
