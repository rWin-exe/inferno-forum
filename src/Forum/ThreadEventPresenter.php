<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Forum\Fields\FieldChange;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Permission\Permission;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\User\IgnoreService;
use Inferno\User\UserRepository;
use Inferno\View\SafeHtml;

use function Inferno\View\e;
use function Inferno\View\route;
use function Inferno\View\t;
use function Inferno\View\t_html;
use function Inferno\View\user_link;

/**
 * Tells thread events as one reader may see them: the moderator's name
 * only where the board shows it, forums and threads only where the reader
 * may go, an earlier title only to moderators, and posts the reader could
 * not see neither counted nor mentioned. Members who answered a post with
 * a new thread are always named, except to readers who ignore them; so are
 * authors who changed what their own thread says.
 */
final readonly class ThreadEventPresenter
{
    private const array ICONS = [
        'lock' => 'lock',
        'unlock' => 'unlock',
        'stick' => 'pin',
        'unstick' => 'pin',
        'sink' => 'chevrons-down',
        'unsink' => 'chevrons-up',
        'feature' => 'star',
        'unfeature' => 'star',
        'move' => 'move',
        'rename' => 'edit',
        'merge' => 'git-merge',
        'posts_in' => 'corner-down-right',
        'posts_out' => 'move',
        'split' => 'split',
        'branch' => 'split',
        'status' => 'lightbulb',
        'details' => 'list',
    ];

    /** Events that point to another thread through data.thread_id. */
    private const array LINKED = ['posts_in', 'posts_out', 'split', 'branch', 'status'];

    /** Events members cause by posting rather than moderating. */
    private const array MEMBER_EVENTS = ['branch'];

    /** How much of a changed answer an event repeats. */
    private const int ANSWER_LENGTH = 80;

    public function __construct(
        private ForumPolicy $policy,
        private NodeRepository $nodes,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private UserRepository $users,
        private IgnoreService $ignores,
        private Settings $settings,
        private ThreadFieldRepository $fields,
    ) {
    }

    /**
     * @param list<ThreadEvent> $events
     * @return list<ThreadEventView>
     */
    public function present(Visitor $visitor, Thread $thread, array $events): array
    {
        if ($events === []) {
            return [];
        }
        $moderator = $this->policy->canModerate($visitor, $thread->nodeId);
        $ownWord = static fn (ThreadEvent $e): bool => $e->event === 'details' && $e->userId === $thread->userId;
        // Moderators are named where the board says so; members who answered in a new thread always are.
        $named = $moderator || $this->settings->bool(Setting::ThreadEventNames)
            ? $events
            : array_filter($events, static fn (ThreadEvent $e): bool => in_array($e->event, self::MEMBER_EVENTS, true) || $ownWord($e));
        $actors = $this->users->summaries(array_values(array_map(static fn (ThreadEvent $e): int => $e->userId, $named)));
        $ignored = array_fill_keys($this->ignores->ignoredIds($visitor->id), true);

        $linked = array_values(array_unique(array_map(
            static fn (ThreadEvent $e): int => $e->int('thread_id'),
            array_filter($events, static fn (ThreadEvent $e): bool => in_array($e->event, self::LINKED, true)),
        )));
        $others = [];
        foreach ($this->threads->findMany($linked) as $other) {
            $others[$other->id] = $this->policy->canViewThread($visitor, $other) ? $other : null;
        }

        // The posts here that members answered with new threads, where the reader may see them.
        $answered = [];
        $answeredIds = array_values(array_unique(array_map(
            static fn (ThreadEvent $e): int => $e->int('post_id'),
            array_filter($events, static fn (ThreadEvent $e): bool => $e->event === 'branch'),
        )));
        foreach ($this->posts->findMany($answeredIds) as $id => $post) {
            if ($post->threadId === $thread->id && $this->policy->canViewPost($visitor, $post, $thread)) {
                $answered[$id] = $post;
            }
        }

        $views = [];
        foreach ($events as $event) {
            $byMember = in_array($event->event, self::MEMBER_EVENTS, true);
            // Readers who ignore a member do not hear of their threads here either.
            if ($byMember && isset($ignored[$event->userId])) {
                continue;
            }
            $actor = match (true) {
                isset($actors[$event->userId]) => user_link($actors[$event->userId]),
                $byMember => self::plainName(t('privacy.deleted_member')),
                $ownWord($event) => self::plainName($thread->username),
                default => t('thread_events.someone'),
            };
            $told = $event->event === 'details' ? $this->details($thread, $event) : $this->tell($visitor, $event, $moderator, $others, $answered);
            if ($told === null) {
                continue;
            }
            [$key, $arguments] = $told;
            $views[] = new ThreadEventView(
                id: $event->id,
                icon: ($event->event === 'status' ? SuggestionStatus::tryFrom($event->string('status'))?->icon() : null) ?? self::ICONS[$event->event] ?? 'info',
                text: t_html('thread_events.' . $key, ['actor' => $actor, ...$arguments]),
                createdAt: $event->createdAt,
                postMark: $event->postMark,
                scheduled: $event->scheduled,
                atStart: $event->event === 'split',
            );
        }
        return $views;
    }

    /**
     * How a thread that answers a post began, told before its first post
     * where the reader may see that post.
     */
    public function origin(Visitor $visitor, Thread $thread): ?ThreadEventView
    {
        $post = $thread->replyToPostId > 0 ? $this->posts->find($thread->replyToPostId) : null;
        $source = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $source === null || $source->id === $thread->id || !$this->policy->canViewPost($visitor, $post, $source)) {
            return null;
        }
        $starter = $this->users->summaries([$thread->userId])[$thread->userId] ?? null;
        return new ThreadEventView(
            id: 0,
            icon: 'split',
            text: t_html('thread_events.reply_origin', [
                'actor' => $starter !== null ? user_link($starter) : self::plainName($thread->username),
                'post' => $this->postLink($post),
                'thread' => $this->threadLink($source),
            ]),
            createdAt: $thread->createdAt,
            postMark: 0,
            scheduled: false,
            atStart: true,
        );
    }

    /**
     * Places the events of a page among its posts: each before the first
     * post written after it, the latest after the last post.
     *
     * @param list<ThreadEventView> $views oldest first
     * @param list<int> $posts the ids of the posts on the page, in order
     * @return array{array<int, list<ThreadEventView>>, list<ThreadEventView>} events before each post, and after the last
     */
    public static function arrange(array $views, array $posts): array
    {
        $before = [];
        $after = [];
        $count = count($posts);
        foreach ($views as $view) {
            if ($view->atStart && $count > 0) {
                $before[$posts[0]][] = $view;
            }
        }
        $i = 0;
        foreach ($views as $view) {
            if ($view->atStart && $count > 0) {
                continue;
            }
            while ($i < $count && $posts[$i] <= $view->postMark) {
                $i++;
            }
            if ($i < $count) {
                $before[$posts[$i]][] = $view;
            } else {
                $after[] = $view;
            }
        }
        return [$before, $after];
    }

    /**
     * The phrase and its arguments, or null when the reader is not to see it.
     *
     * @param array<int, Thread|null> $others linked threads that exist, null where the reader may not see them
     * @param array<int, Post> $answered posts here that members answered with new threads, where the reader may see them
     * @return array{string, array<string, mixed>}|null
     */
    private function tell(Visitor $visitor, ThreadEvent $event, bool $moderator, array $others, array $answered): ?array
    {
        return match ($event->event) {
            'lock', 'unlock', 'stick', 'unstick', 'sink', 'unsink', 'feature', 'unfeature' => [$event->event, []],
            'move' => $this->move($visitor, $event),
            'rename' => $moderator && $event->string('old') !== ''
                ? ['rename', ['old' => $event->string('old'), 'new' => $event->string('new')]]
                : ['rename_hidden', ['new' => $event->string('new')]],
            'merge' => $this->merge($visitor, $event, $moderator),
            'posts_in', 'posts_out', 'split' => $this->postsMoved($visitor, $event, $moderator, $others),
            'branch' => $this->branch($event, $others, $answered),
            'status' => $this->status($visitor, $event, $others),
            default => null,
        };
    }

    /**
     * @return array{string, array<string, mixed>}
     */
    private function move(Visitor $visitor, ThreadEvent $event): array
    {
        $from = $this->forumLink($visitor, $event->int('from'));
        $to = $this->forumLink($visitor, $event->int('to'));
        $key = match (true) {
            $from !== null && $to !== null => 'move',
            $to !== null => 'move_to',
            $from !== null => 'move_from',
            default => 'move_hidden',
        };
        return [$key, ['from' => $from ?? '', 'to' => $to ?? '']];
    }

    /**
     * Threads merged into this one: readers learn of those they could see,
     * and their titles where they may browse the forum they came from.
     *
     * @return array{string, array<string, mixed>}|null
     */
    private function merge(Visitor $visitor, ThreadEvent $event, bool $moderator): ?array
    {
        $sources = is_array($event->data['threads'] ?? null) ? $event->data['threads'] : [];
        $counted = 0;
        $titles = [];
        foreach ($sources as $source) {
            if (!is_array($source) || (!$moderator && ($source['visible'] ?? false) !== true)) {
                continue;
            }
            $counted++;
            $title = $source['title'] ?? null;
            $nodeId = $source['node_id'] ?? 0;
            if (is_string($title) && is_int($nodeId) && $this->canBrowse($visitor, $nodeId)) {
                $titles[] = e(t('thread_events.quoted', ['title' => $title]));
            }
        }
        if ($counted === 0) {
            return null;
        }
        return $titles === []
            ? ['merge_hidden', ['count' => $counted]]
            : ['merge', ['count' => $counted, 'titles' => new SafeHtml(implode(e(t('thread_events.separator')), $titles))]];
    }

    /**
     * Posts moved in or out, or the thread split off another one.
     *
     * @param array<int, Thread|null> $others
     * @return array{string, array<string, mixed>}|null
     */
    private function postsMoved(Visitor $visitor, ThreadEvent $event, bool $moderator, array $others): ?array
    {
        $count = $moderator ? $event->int('count') : $event->int('visible');
        if ($count === 0 && $event->event !== 'split') {
            return null;
        }
        $base = $event->event === 'posts_out' && ($event->data['new'] ?? false) === true ? 'split_out' : $event->event;
        $thread = $this->other($visitor, $event, $others);
        return $thread === null
            ? [$base . '_hidden', ['count' => $count]]
            : [$base, ['count' => $count, 'thread' => $thread]];
    }

    /**
     * The other thread an event names: linked where the reader may see it,
     * or its title of the time where it no longer exists and the reader may
     * browse its forum.
     *
     * @param array<int, Thread|null> $others
     */
    private function other(Visitor $visitor, ThreadEvent $event, array $others): ?SafeHtml
    {
        $otherId = $event->int('thread_id');
        if (array_key_exists($otherId, $others)) {
            $other = $others[$otherId];
            return $other === null ? null : $this->threadLink($other);
        }
        return ($event->data['open'] ?? false) === true && $event->string('title') !== '' && $this->canBrowse($visitor, $event->int('node_id'))
            ? new SafeHtml(e(t('thread_events.quoted', ['title' => $event->string('title')])))
            : null;
    }

    /**
     * What the team said about a suggestion, with the original of a duplicate.
     *
     * @param array<int, Thread|null> $others
     * @return array{string, array<string, mixed>}|null
     */
    private function status(Visitor $visitor, ThreadEvent $event, array $others): ?array
    {
        $status = SuggestionStatus::tryFrom($event->string('status'));
        if ($status === null) {
            return null;
        }
        $original = $status === SuggestionStatus::Duplicate ? $this->other($visitor, $event, $others) : null;
        return $original === null
            ? ($status === SuggestionStatus::Duplicate ? ['status_duplicate', []] : ['status', ['status' => t('suggestions.status_' . $status->value)]])
            : ['status_duplicate_of', ['thread' => $original]];
    }

    /**
     * What the thread says otherwise than before, as far as its forum still
     * asks for it.
     *
     * @return array{string, array<string, mixed>}|null
     */
    private function details(Thread $thread, ThreadEvent $event): ?array
    {
        $fields = array_column($this->fields->forNode($thread->nodeId), null, 'id');
        $told = [];
        foreach (Value::array($event->data['changes'] ?? null) as $data) {
            $change = FieldChange::fromArray($data, $fields);
            $from = Str::limit($change?->before() ?? '', self::ANSWER_LENGTH);
            $to = Str::limit($change?->after() ?? '', self::ANSWER_LENGTH);
            if ($change === null || ($from === '' && $to === '')) {
                continue;
            }
            $key = match ('') {
                $from => 'details_added',
                $to => 'details_removed',
                default => 'details_changed',
            };
            $told[] = t('thread_events.' . $key, ['field' => $change->field->title, 'from' => $from, 'to' => $to]);
        }
        return $told === [] ? null : ['details', ['changes' => implode(' · ', $told)]];
    }

    /**
     * A member answered a post here with a new thread: told only where the
     * reader may see that thread, naming the post where they may see it.
     *
     * @param array<int, Thread|null> $others
     * @param array<int, Post> $answered
     * @return array{string, array<string, mixed>}|null
     */
    private function branch(ThreadEvent $event, array $others, array $answered): ?array
    {
        $other = $others[$event->int('thread_id')] ?? null;
        if ($other === null) {
            return null;
        }
        $post = $answered[$event->int('post_id')] ?? null;
        return $post === null
            ? ['branch_thread', ['thread' => $this->threadLink($other)]]
            : ['branch', ['thread' => $this->threadLink($other), 'post' => $this->postLink($post)]];
    }

    private function threadLink(Thread $thread): SafeHtml
    {
        return new SafeHtml(
            '<a href="' . e(route('thread', ['id' => $thread->id, 'slug' => $thread->slug()])) . '">'
            . e(t('thread_events.quoted', ['title' => $thread->title])) . '</a>',
        );
    }

    private function postLink(Post $post): SafeHtml
    {
        return new SafeHtml('<a href="' . e(route('post', ['id' => $post->id])) . '">' . e(t('thread_events.post_by', ['name' => $post->username])) . '</a>');
    }

    /** A name that leads nowhere, for members whose account is gone. */
    private static function plainName(string $name): SafeHtml
    {
        return new SafeHtml('<span class="username username--guest">' . e($name) . '</span>');
    }

    private function forumLink(Visitor $visitor, int $nodeId): ?SafeHtml
    {
        $node = $nodeId > 0 ? $this->nodes->find($nodeId) : null;
        if ($node === null || !$this->policy->canViewNode($visitor, $node)) {
            return null;
        }
        return new SafeHtml('<a href="' . e(route('forum', ['id' => $node->id, 'slug' => $node->slug])) . '">' . e($node->title) . '</a>');
    }

    /** Whether the reader may see the threads of a forum, all of them. */
    private function canBrowse(Visitor $visitor, int $nodeId): bool
    {
        return $nodeId > 0 && $visitor->can(Permission::ViewNode, $nodeId) && $visitor->can(Permission::ViewThreads, $nodeId)
            && $visitor->can(Permission::ViewOthersThreads, $nodeId);
    }
}
