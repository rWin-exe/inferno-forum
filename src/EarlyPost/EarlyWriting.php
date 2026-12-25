<?php

declare(strict_types=1);

namespace Inferno\EarlyPost;

use Inferno\Auth\SignInAlerts;
use Inferno\Auth\Visitor;
use Inferno\Formatter\PlainText;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\ForumRules;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\Node;
use Inferno\Forum\PostingService;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadType;
use Inferno\Http\Cookie;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Request;
use Inferno\Permission\PermissionService;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\User\SignUp;
use Inferno\User\UserState;
use Inferno\View\Runtime;
use Time\Duration;

/**
 * Writing before registering: guests write a reply or a thread where a new
 * member could, and it is posted once they have signed up or in. The form
 * says so before they write. Until then the text is kept for their session
 * alone (EarlyPosts), for a day at most.
 *
 * What a member sends after their session has ended is kept the same way,
 * also while the board takes no new members, so that nobody loses a text to
 * a sign-in that ran out.
 */
final readonly class EarlyWriting
{
    /** Texts one guest can have waiting. */
    private const int MAX_KEPT = 5;
    /** Texts taken in from one network within an hour, each time a guest changes theirs included. */
    private const int PER_HOUR = 20;
    /** How much of a text its excerpt is made from, and how long that is. */
    private const int EXCERPT_FROM = 4000;
    private const int EXCERPT_LENGTH = 240;

    public function __construct(
        private Settings $settings,
        private SignUp $signUp,
        private PermissionService $permissions,
        private ForumPolicy $policy,
        private PostingService $posting,
        private TagService $tags,
        private EarlyPosts $early,
        private RateLimiter $limiter,
        private MessageRenderer $renderer,
        private ThreadFieldValues $fields,
    ) {
    }

    /** Whether the board invites this visitor to write first: guests who could make an account. */
    public function isOffered(Visitor $visitor): bool
    {
        return $visitor->isGuest && $this->settings->bool(Setting::WriteFirst)
            && $this->signUp->isOpenTo($this->signUp->invitation($visitor));
    }

    public function offersReply(Visitor $visitor, Thread $thread, Node $node): bool
    {
        return $this->isOffered($visitor) && $this->takesReply($visitor, $thread, $node);
    }

    public function offersThread(Visitor $visitor, Node $node): bool
    {
        return $this->isOffered($visitor) && $this->takesThread($visitor, $node);
    }

    /** Whether a guest's thread could be tagged once they are a member. */
    public function offersTags(Node $node): bool
    {
        return $this->policy->couldTag($this->permissions->forNewMembers(), $node);
    }

    /**
     * What the guest has written so far, in that order.
     *
     * @return list<EarlyPost>
     */
    public function kept(Visitor $visitor): array
    {
        return $visitor->isGuest ? $this->early->unclaimed(Value::ints($visitor->session->get(EarlyPosts::SESSION))) : [];
    }

    /**
     * The same for the pages where they sign up or in (early/_kept).
     *
     * @param UserState $first what the account they would get there waits for
     * @param bool $approval whether the team decides about it
     * @return array{kept: list<array{early: EarlyPost, excerpt: string}>, keptEditable: bool, confirms: bool, approves: bool}
     */
    public function card(Visitor $visitor, UserState $first = UserState::Valid, bool $approval = false): array
    {
        return [
            'kept' => array_map(fn (EarlyPost $early): array => ['early' => $early, 'excerpt' => $this->excerpt($early)], $this->kept($visitor)),
            // A member's text whose session ended can also wait where guests cannot write.
            'keptEditable' => $this->isOffered($visitor),
            'confirms' => $first === UserState::EmailPending,
            'approves' => $approval,
        ];
    }

    /** How it begins, without the marks that format it. */
    private function excerpt(EarlyPost $early): string
    {
        $start = mb_substr($early->message, 0, self::EXCERPT_FROM);
        $text = PlainText::forExcerpt($this->renderer->render($start, allowImages: false)->html);
        // Nothing but a quote or a spoiler, say: then as it was typed.
        return Str::limit(Str::squish($text !== '' ? $text : $start), self::EXCERPT_LENGTH);
    }

    /** What they have written for this thread, or as a new thread in this forum. */
    public function keptFor(Visitor $visitor, int $nodeId, int $threadId = 0): ?EarlyPost
    {
        return array_find($this->kept($visitor), static fn (EarlyPost $early): bool => $early->isFor($nodeId, $threadId));
    }

    public function discard(Visitor $visitor, int $id): bool
    {
        $ids = Value::ints($visitor->session->get(EarlyPosts::SESSION));
        if (!$visitor->isGuest || !in_array($id, $ids, true)) {
            return false;
        }
        $this->remember($visitor, array_values(array_diff($ids, [$id])));
        return $this->early->discard([$id]) > 0;
    }

    /**
     * Keeps a guest's reply.
     *
     * @param Thread|null $thread null when there is no such thread: refused just as one the guest may not see
     * @throws LoginRequiredException where guests cannot write first
     * @throws ValidationException
     */
    public function keepReply(Request $request, Visitor $visitor, ?Thread $thread, ?Node $node): void
    {
        if ($thread === null || $node === null || !$this->takesReply($visitor, $thread, $node)) {
            throw new LoginRequiredException();
        }
        $errors = [];
        $message = $this->check($request, $node, null, $errors)[1];
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->store($request, $visitor, $node, $thread, $thread->title, $message);
    }

    /**
     * Keeps a guest's new thread.
     *
     * @throws LoginRequiredException where guests cannot write first
     * @throws ValidationException
     */
    public function keepThread(Request $request, Visitor $visitor, ?Node $node): void
    {
        // A poll, a time to publish and an answer to another thread's post are for members: kept without them, it would not be what they wrote.
        $forMembers = trim($request->string('poll_question')) !== '' || trim($request->string('publish_at')) !== '' || $request->int('reply_to') > 0;
        if ($node === null || $forMembers || !$this->takesThread($visitor, $node)) {
            throw new LoginRequiredException();
        }
        $errors = [];
        [$title, $message] = $this->check($request, $node, $request->string('title'), $errors);
        $prefixId = $request->int('prefix_id');
        try {
            $this->posting->checkPrefix($node, $prefixId);
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        $tags = [];
        try {
            $tags = $this->offersTags($node) ? $this->tags->parse($request->string('tags')) : [];
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        $answers = [];
        try {
            $answers = $this->fields->check($node, $this->fields->sent($node, $request->body));
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $type = $node->mode->typeFor(ThreadType::tryFrom($request->string('thread_type')) ?? ThreadType::Discussion);
        $this->store($request, $visitor, $node, null, $title, $message, $prefixId, $type, $tags, $answers);
    }

    /**
     * Where the guest goes next to have it posted: "register" or "login".
     * Without a choice (the form sent from the keyboard), those whose browser
     * an account has been used with sign in.
     */
    public function nextStep(Request $request, Visitor $visitor): string
    {
        $choice = $request->string('next');
        return match (true) {
            !self::isFromGuest($request), !$this->signUp->isOpenTo($this->signUp->invitation($visitor)) => 'login',
            in_array($choice, ['login', 'register'], true) => $choice,
            $request->cookie(Cookie::nameFor($request, SignInAlerts::COOKIE)) !== null => 'login',
            default => 'register',
        };
    }

    /** Whether the form was a guest's own, not one a member had open when their session ended. */
    private static function isFromGuest(Request $request): bool
    {
        return $request->bool('early');
    }

    private function takesReply(Visitor $visitor, Thread $thread, Node $node): bool
    {
        return $visitor->isGuest && $this->settings->bool(Setting::WriteFirst)
            && $this->policy->canViewThread($visitor, $thread)
            && $this->policy->couldReply($this->permissions->forNewMembers(), $thread, $node);
    }

    private function takesThread(Visitor $visitor, Node $node): bool
    {
        return $visitor->isGuest && $this->settings->bool(Setting::WriteFirst)
            && $this->policy->canViewNode($visitor, $node)
            && $this->policy->couldPostThread($this->permissions->forNewMembers(), $node);
    }

    /**
     * Checks what can be checked before the board knows the author. A form a
     * member had open gets by with its length: their text is worth keeping
     * even if they have to change it before it can be posted.
     *
     * @param array<string, string> $errors field => message, added to
     * @return array{string, string} the title and the message as they would be stored
     */
    private function check(Request $request, Node $node, ?string $title, array &$errors): array
    {
        if ($request->string('website') !== '') {
            // Only a program fills in the field nobody sees.
            throw new ValidationException(['message' => Runtime::translator()->get('validation.invalid')]);
        }
        $fromGuest = self::isFromGuest($request);
        $checked = ['', ''];
        try {
            $checked = $this->posting->validateEarly($title, $request->string('message'), words: $fromGuest);
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        if ($fromGuest && ForumRules::wantConsent($node) && !$request->bool('accept_rules')) {
            $errors += ForumRules::consentMissing($node)->errors;
        }
        return $checked;
    }

    /**
     * @param list<string> $tags
     * @param array<int, string|list<int>> $answers from ThreadFieldValues::check()
     */
    private function store(
        Request $request,
        Visitor $visitor,
        Node $node,
        ?Thread $thread,
        string $title,
        string $message,
        int $prefixId = 0,
        ThreadType $type = ThreadType::Discussion,
        array $tags = [],
        array $answers = [],
    ): void {
        $threadId = $thread->id ?? 0;
        $others = [];
        $replaced = [];
        foreach ($this->kept($visitor) as $early) {
            // Sending again replaces what they wrote for the same place.
            if ($early->isFor($node->id, $threadId)) {
                $replaced[] = $early->id;
            } else {
                $others[] = $early->id;
            }
        }
        if (count($others) >= self::MAX_KEPT) {
            throw new ValidationException(['message' => Runtime::translator()->get('early.too_many', ['max' => self::MAX_KEPT])]);
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('early', IpAddress::subnet($visitor->ip)), self::PER_HOUR, Duration::fromHours(1));
        if ($wait !== null || !$this->early->hasRoomFor($message)) {
            throw new ValidationException(['message' => Runtime::translator()->get('early.cannot_keep')]);
        }
        $id = $this->early->keep(
            nodeId: $node->id,
            threadId: $threadId,
            title: $title,
            message: $message,
            prefixId: $prefixId,
            type: $type,
            tags: $tags,
            answers: $answers,
            // A guest's form asks for consent where the forum wants it, and check() has seen it.
            rulesVersion: self::isFromGuest($request) && ForumRules::wantConsent($node) ? $node->rulesVersion : 0,
            // Files a member uploaded before their session ended; posting takes only the author's own.
            attachmentKey: preg_match('/^[a-z0-9-]{1,64}$/', $request->string('attachment_key')) === 1 ? $request->string('attachment_key') : '',
            ip: $visitor->ip,
        );
        $this->early->discard($replaced);
        $this->remember($visitor, [...$others, $id]);
    }

    /**
     * @param list<int> $ids
     */
    private function remember(Visitor $visitor, array $ids): void
    {
        if ($ids === []) {
            $visitor->session->remove(EarlyPosts::SESSION);
        } else {
            $visitor->session->set(EarlyPosts::SESSION, $ids);
        }
    }
}
