<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Api;

use Inferno\Alert\Alert;
use Inferno\Alert\AlertService;
use Inferno\Api\ApiContent;
use Inferno\Api\ApiGuard;
use Inferno\Api\ApiPresenter;
use Inferno\Api\ApiScope;
use Inferno\Api\Description\OpenApi;
use Inferno\Auth\Visitor;
use Inferno\Forum\Articles;
use Inferno\Forum\Fields\ThreadFieldFilter;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PostRepository;
use Inferno\Forum\PostingService;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\SuggestionFilter;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\ThreadSort;
use Inferno\Forum\ThreadType;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\Permission\Permission;
use Inferno\Reaction\Reaction;
use Inferno\Reaction\ReactionRepository;
use Inferno\Reaction\ReactionService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\Route;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Search\SearchAccess;
use Inferno\Search\SearchHit;
use Inferno\Search\SearchOrder;
use Inferno\Search\SearchQuery;
use Inferno\Search\SearchScope;
use Inferno\Search\SearchService;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\Validation\Field;
use Inferno\Validation\Validator;
use Inferno\View\Runtime;
use SortDirection;

use function Inferno\View\absolute_route;

/**
 * The REST API, version 1 (see docs/API.md). Every call acts as the member
 * the key belongs to, with that member's permissions: what the member could
 * not see or do on the website, the API does not show or do either.
 */
#[RouteGroup(prefix: '/api/v1', name: 'api.v1')]
final class V1Controller extends Controller
{
    /** Alerts marked as seen in one request, at most. */
    private const int MAX_ALERT_IDS = 100;

    public function __construct(
        private readonly ApiGuard $guard,
        private readonly NodeRepository $nodes,
        private readonly ThreadRepository $threads,
        private readonly PostRepository $posts,
        private readonly ForumPolicy $policy,
        private readonly PostingService $posting,
        private readonly TagService $tags,
        private readonly UserRepository $users,
        private readonly Settings $settings,
        private readonly PrefixRepository $prefixes,
        private readonly ThreadFieldRepository $fields,
        private readonly ThreadFieldValues $fieldValues,
        private readonly AlertService $alerts,
        private readonly ReactionRepository $reactions,
        private readonly ReactionService $reacting,
        private readonly SuggestionService $suggestions,
        private readonly Articles $articles,
        private readonly SearchAccess $searchAccess,
        private readonly SearchService $search,
        private readonly \Inferno\Forum\ForumRules $forumRules,
        private readonly ContentTranslations $translations,
        private readonly LanguageSections $languages,
        private readonly ApiContent $content,
    ) {
    }

    /** The description of this API for tools; it needs no key, as it says nothing about the board. */
    #[Get('/openapi.json', name: '.description')]
    public function description(): Response
    {
        return $this->json(OpenApi::document(substr(absolute_route('api.v1.me'), 0, -strlen('/me')), $this->settings->string(Setting::BoardTitle)));
    }

    #[Get('/me', name: '.me')]
    public function me(Request $request, Visitor $visitor): Response
    {
        $key = $this->guard->require($request, $visitor, ApiScope::Read);
        $user = $visitor->requireMember();
        return $this->json(['data' => ApiPresenter::member($user) + ['scopes' => array_map(static fn (ApiScope $s): string => $s->value, $key->scopes)]]);
    }

    #[Get('/forums', name: '.forums')]
    public function forums(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $tree = $this->nodes->tree()->visibleTo($visitor->permissions);
        return $this->json(['data' => array_map(fn (array $entry): array => ApiPresenter::forum($entry['node'], $this->languages->of($entry['node']->id)) + ['depth' => $entry['depth']], $tree->flatten())]);
    }

    #[Get('/forums/{id:int}', name: '.forum')]
    public function forum(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $node = $this->content->node($visitor, $id);
        return $this->json(['data' => ApiPresenter::forum($node, $this->languages->of($node->id)) + [
            'can_post_thread' => $this->policy->canPostThread($visitor, $node),
            'fields' => array_map(ApiPresenter::field(...), $this->fields->forNode($node->id)),
        ]]);
    }

    #[Get('/forums/{id:int}/threads', name: '.forum.threads')]
    public function forumThreads(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $node = $this->content->node($visitor, $id);
        if ($node->type !== NodeType::Forum || !$visitor->can(Permission::ViewThreads, $node->id)) {
            $this->notFound();
        }
        [$page, $perPage] = ApiPresenter::paging($request, $this->settings->int(Setting::ThreadsPerPage));
        $input = Validator::validate($request->query, [
            'sort' => Field::choice(array_map(static fn (ThreadSort $s): string => $s->value, ThreadSort::cases())),
            'dir' => Field::choice(['asc', 'desc']),
            'prefix_id' => Field::int()->min(0)->default(0),
            'unsolved' => Field::bool(),
            'status' => Field::choice(array_map(static fn (SuggestionFilter $f): string => $f->value, SuggestionFilter::cases())),
        ]);
        // Without a choice, the forum's own order, as on the website.
        $sort = ThreadSort::tryFrom($input->string('sort')) ?? ThreadSort::tryFrom($node->defaultSort) ?? ThreadSort::LastPost;
        $direction = match ($input->string('dir')) {
            'asc' => SortDirection::Ascending,
            'desc' => SortDirection::Descending,
            default => $sort->defaultDirection(),
        };
        $prefixId = $input->int('prefix_id');
        if ($prefixId > 0 && !$this->prefixes->isAvailable($prefixId, $node->id)) {
            throw new ValidationException(['prefix_id' => $this->t('api.prefix_not_offered')]);
        }
        $unsolved = $input->bool('unsolved') && $node->mode->hasQuestions();
        $suggestions = $node->mode->hasSuggestions() ? SuggestionFilter::tryFrom($input->string('status')) : null;
        // Where others' threads cannot be read, those the member started, as on the website.
        $author = $visitor->can(Permission::ViewOthersThreads, $node->id) ? 0 : $visitor->id;
        $result = $this->threads->forNode($node, $this->policy->visibleStates($visitor, $node->id), $sort, $direction, $page, $perPage, $visitor->id, 0, $prefixId, $unsolved, $author, $suggestions, ThreadFieldFilter::from($this->fields->forNode($node->id), $request->query));
        $threads = [...$result['stickies'], ...$result['threads']];
        $articles = $this->articles->of(array_values(array_filter($threads, static fn (Thread $t): bool => $t->isArticle())), $visitor->permissions);
        $answers = $this->fieldValues->ofThreads($threads);
        return $this->json([
            'data' => array_map(static fn (Thread $t): array => ApiPresenter::thread($t, voted: $t->hasVoted, article: $articles[$t->id] ?? null, fields: $answers[$t->id] ?? []), $threads),
            'meta' => ApiPresenter::meta($page, $perPage, $result['total']) + [
                'sort' => $sort->value,
                'dir' => $direction === SortDirection::Ascending ? 'asc' : 'desc',
            ],
        ]);
    }

    #[Get('/threads/{id:int}', name: '.thread')]
    public function thread(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $thread = $this->content->thread($visitor, $id);
        return $this->json(['data' => $this->content->showThread($visitor, $thread)]);
    }

    /** Votes for a suggestion; voting again changes nothing. */
    #[Route('/threads/{id:int}/vote', methods: ['PUT'], name: '.thread.vote', csrf: false)]
    public function vote(Request $request, Visitor $visitor, int $id): Response
    {
        return $this->castVote($request, $visitor, $id, true);
    }

    /** Takes the member's vote for a suggestion back. */
    #[Route('/threads/{id:int}/vote', methods: ['DELETE'], name: '.thread.vote.withdraw', csrf: false)]
    public function withdrawVote(Request $request, Visitor $visitor, int $id): Response
    {
        return $this->castVote($request, $visitor, $id, false);
    }

    /** Posts of a thread in order, in pages of the board's posts-per-page setting. */
    #[Get('/threads/{id:int}/posts', name: '.thread.posts')]
    public function threadPosts(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $thread = $this->content->thread($visitor, $id);
        $perPage = $this->settings->int(Setting::PostsPerPage);
        $page = $request->page();
        return $this->json([
            'data' => $this->content->showPosts($visitor, $this->posts->forThreadPage($thread, $page, $perPage, $this->policy->visibleStates($visitor, $thread->nodeId), $visitor->id)),
            'meta' => ApiPresenter::meta($page, $perPage, $thread->replyCount + 1),
        ]);
    }

    #[Get('/posts/{id:int}', name: '.post')]
    public function post(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        [$post] = $this->content->post($visitor, $id);
        return $this->json(['data' => $this->content->showPosts($visitor, [$post])[0]]);
    }

    /** The board's reactions, also retired ones, which posts can still carry. */
    #[Get('/reactions', name: '.reactions')]
    public function reactions(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $translator = Runtime::translator();
        return $this->json(['data' => array_values(array_map(
            static fn (Reaction $r): array => ApiPresenter::reaction($r, $r->name($translator)),
            $this->reactions->all(),
        ))]);
    }

    /** Gives a reaction, replacing the member's previous one; the same one again changes nothing. */
    #[Route('/posts/{id:int}/reaction', methods: ['PUT'], name: '.post.reaction', csrf: false)]
    public function setReaction(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Write);
        [$post, $thread] = $this->content->post($visitor, $id);
        $input = $this->validate($request, ['reaction_id' => Field::int()->required()->min(1)]);
        $reaction = $this->reactions->all()[$input->int('reaction_id')] ?? null;
        if ($reaction === null || !$reaction->isActive) {
            throw new ValidationException(['reaction_id' => $this->t('api.reaction_unavailable')]);
        }
        return $this->json(['data' => ApiPresenter::reactionState($post->id, $this->reacting->set($visitor, $post, $thread, $reaction->id))]);
    }

    /** Takes the member's reaction back; without one, nothing changes. */
    #[Route('/posts/{id:int}/reaction', methods: ['DELETE'], name: '.post.reaction.remove', csrf: false)]
    public function removeReaction(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Write);
        [$post, $thread] = $this->content->post($visitor, $id);
        return $this->json(['data' => ApiPresenter::reactionState($post->id, $this->reacting->remove($visitor, $post, $thread))]);
    }

    /**
     * The member's alerts, newest first, worded in the member's language.
     * Reading them changes nothing; POST /alerts/viewed marks them as seen.
     */
    #[Get('/alerts', name: '.alerts')]
    public function alerts(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $user = $visitor->requireMember();
        [$page, $perPage] = ApiPresenter::paging($request, 30);
        $translator = Runtime::translator();
        return $this->json([
            'data' => array_map(
                fn (Alert $a): array => ApiPresenter::alert($a, $a->text($translator, $this->translations)),
                $this->alerts->recent($user->id, $perPage, ($page - 1) * $perPage),
            ),
            'meta' => ApiPresenter::meta($page, $perPage, $this->alerts->count($user->id)) + ['unviewed' => $this->alerts->unviewedCount($user->id)],
        ]);
    }

    /** Marks the given alerts, or all of them with "all": true, as seen. */
    #[Post('/alerts/viewed', name: '.alerts.viewed', csrf: false)]
    public function alertsViewed(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Write);
        $user = $visitor->requireMember();
        $ids = $request->input('ids');
        if ($request->bool('all') && $ids === null) {
            $this->alerts->markAllViewed($user->id);
        } elseif (is_array($ids) && array_is_list($ids) && $ids !== [] && array_all($ids, static fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)))) {
            if (count($ids) > self::MAX_ALERT_IDS) {
                throw new ValidationException(['ids' => $this->t('api.alerts_too_many', ['max' => self::MAX_ALERT_IDS])]);
            }
            $this->alerts->markViewed($user->id, array_values(array_unique(Value::ints($ids))));
        } else {
            throw new ValidationException(['ids' => $this->t('api.alerts_choose')]);
        }
        return $this->json(['data' => ['unviewed' => $this->alerts->unviewedCount($user->id)]]);
    }

    /**
     * Full-text search, with the same reach and limit as the search page:
     * forums whose threads the member may read, 30 searches a minute shared
     * with the website.
     */
    #[Get('/search', name: '.search')]
    public function search(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $visitor->authorize(Permission::Search);
        $input = Validator::validate($request->query, [
            'q' => Field::text()->required()->max(200),
            'type' => Field::choice(array_column(SearchScope::cases(), 'value'))->default(SearchScope::Posts->value),
            'order' => Field::choice(array_map(static fn (SearchOrder $o): string => $o->value, SearchOrder::cases()))->default(SearchOrder::Relevance->value),
            'forum_id' => Field::int()->min(0)->default(0),
            'thread_id' => Field::int()->min(0)->default(0),
            'author_id' => Field::int()->min(0)->default(0),
        ]);
        [$page, $perPage] = ApiPresenter::paging($request, 20);
        $forumId = $input->int('forum_id');
        $threadId = $input->int('thread_id');
        $tree = $this->searchAccess->tree($visitor);
        // Unlike the search page, an unknown or hidden forum or thread is an error, not a wider search.
        if ($forumId > 0 && !in_array($forumId, array_map(static fn (array $e): int => $e['node']->id, $this->searchAccess->forums($visitor, $tree)), true)) {
            throw new ValidationException(['forum_id' => $this->t('api.search_forum_unknown')]);
        }
        ['nodeIds' => $nodeIds, 'thread' => $thread] = $this->searchAccess->scope($visitor, $forumId, $threadId, $tree);
        if ($threadId > 0 && $thread === null) {
            throw new ValidationException(['thread_id' => $this->t('api.search_thread_unknown')]);
        }

        $this->searchAccess->throttle($visitor, $request->ip());
        $results = $this->search->search(new SearchQuery(
            keywords: $input->string('q'),
            nodeIds: $nodeIds,
            authorId: $input->int('author_id'),
            scope: SearchScope::from($input->string('type')),
            order: SearchOrder::from($input->string('order')),
            page: $page,
            perPage: $perPage,
            threadId: $thread->id ?? 0,
        ));
        return $this->json([
            'data' => array_map(static fn (SearchHit $hit): array => ApiPresenter::searchHit($hit, $results->highlight), $results->hits),
            'meta' => ApiPresenter::meta($page, $perPage, min($results->total, SearchService::MAX_RESULTS)) + [
                'capped' => $results->capped,
                'terms' => $results->highlight,
            ],
        ]);
    }

    #[Get('/members/{id:int}', name: '.member')]
    public function member(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Read);
        $visitor->authorize(Permission::ViewProfiles);
        $member = $this->users->find($id);
        if ($member === null || $member->state !== UserState::Valid) {
            $this->notFound();
        }
        return $this->json(['data' => ApiPresenter::member($member)]);
    }

    #[Post('/forums/{id:int}/threads', name: '.thread.create', csrf: false)]
    public function createThread(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Write);
        $node = $this->content->node($visitor, $id);
        $input = $this->validate($request, [
            'title' => Field::text()->required()->min(3)->max(150),
            'message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength)),
            'prefix_id' => Field::int()->min(0)->default(0),
            'tags' => Field::text()->max(400),
        ]);
        $tags = $input->string('tags') !== '' && $this->policy->canTag($visitor, $node) ? $this->tags->parse($input->string('tags')) : [];
        $this->forumRules->confirm($visitor, $node, $request->bool('accept_rules'));
        $thread = $this->posting->createThread(
            $visitor,
            $node,
            $input->string('title'),
            $input->string('message'),
            '',
            null,
            $input->int('prefix_id'),
            ThreadType::tryFrom($request->string('type')) ?? ThreadType::Discussion,
            $tags,
            answers: $this->fieldValues->sent($node, $request->body),
        );
        return $this->json(['data' => $this->content->showThread($visitor, $thread)], 201);
    }

    #[Post('/threads/{id:int}/posts', name: '.reply', csrf: false)]
    public function reply(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Write);
        $thread = $this->content->thread($visitor, $id);
        $node = $this->nodes->find($thread->nodeId) ?? $this->notFound();
        $input = $this->validate($request, [
            'message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength)),
        ]);
        $this->forumRules->confirm($visitor, $node, $request->bool('accept_rules'));
        $post = $this->posting->reply($visitor, $thread, $node, $input->string('message'));
        return $this->json(['data' => $this->content->showPost($visitor, $post)], 201);
    }

    private function castVote(Request $request, Visitor $visitor, int $id, bool $support): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Write);
        $result = $this->suggestions->vote($visitor, $this->content->thread($visitor, $id), $support);
        return $this->json(['data' => ['thread_id' => $id, 'voted' => $result['voted'], 'votes' => $result['count'], 'votes_left' => $result['left']]]);
    }
}
