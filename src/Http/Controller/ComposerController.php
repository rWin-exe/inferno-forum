<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\EarlyPost\EarlyWriting;
use Inferno\Forum\DraftService;
use Inferno\Forum\PostingService;
use Inferno\Http\Controller;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Link\LinkCards;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Time\Duration;

use function Inferno\View\message_html;

final class ComposerController extends Controller
{
    /** Previews within a minute, for a member and for all guests of one network. */
    private const int PREVIEWS = 60;
    private const int GUEST_PREVIEWS = 30;

    public function __construct(
        private readonly PostingService $posting,
        private readonly DraftService $drafts,
        private readonly RateLimiter $limiter,
        private readonly EarlyWriting $early,
        private readonly LinkCards $cards,
    ) {
    }

    /** Server-side preview, guaranteeing parity with the saved rendering. */
    #[Post('/api/preview', name: 'preview')]
    public function preview(Request $request, Visitor $visitor): Response
    {
        // Guests preview as well where they can write before they sign up.
        if ($visitor->isGuest && !$this->early->isOffered($visitor)) {
            throw new LoginRequiredException();
        }
        $wait = $visitor->isGuest
            ? $this->limiter->hit(RateLimiter::bucket('preview-guest', IpAddress::subnet($request->ip())), self::GUEST_PREVIEWS, Duration::fromMinutes(1))
            : $this->limiter->hit(RateLimiter::bucket('preview', (string) $visitor->id), self::PREVIEWS, Duration::fromMinutes(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $message = $request->string('message');
        if (trim($message) === '') {
            return $this->json(['html' => '']);
        }
        $formatted = $visitor->isGuest
            ? $this->posting->previewEarly($message)
            : $this->posting->preview($visitor, $message, preg_replace('/[^a-z0-9-]/', '', $request->string('attachment_key')) ?? '', max(0, $request->int('post_id')));
        // Links show the cards that are known already; the page of a new one is read once its message is posted.
        $html = message_html($formatted->html)->html;
        $filled = $this->cards->fill($visitor, [$html], [false]);
        return $this->json(['html' => $filled[0] ?? $html]);
    }

    #[Post('/api/drafts', name: 'draft.save', middleware: [RequireMember::class])]
    public function saveDraft(Request $request, Visitor $visitor): Response
    {
        $key = $request->string('key');
        if (!DraftService::validKey($key)) {
            return $this->json(['saved' => false], 422);
        }
        // Autosaving every few seconds while typing stays well below this.
        $wait = $this->limiter->hit(RateLimiter::bucket('draft', (string) $visitor->id), 240, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $title = mb_substr($request->string('title'), 0, 150);
        $files = $request->string('attachment_key');
        $this->drafts->save(
            $visitor->id,
            $key,
            $request->string('message'),
            $title !== '' ? ['title' => $title] : [],
            preg_match('/^[a-z0-9-]{1,64}$/', $files) === 1 ? $files : '',
        );
        return $this->json(['saved' => true]);
    }
}
