<?php

declare(strict_types=1);

namespace Inferno\Link;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Formatter\PlainText;
use Inferno\Forum\Articles;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\Post;
use Inferno\Forum\PostRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\HttpException;
use Inferno\Kernel\Config;
use Inferno\Permission\Permission;
use Inferno\Routing\Router;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\User\IgnoreService;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;
use Uri\WhatWg\Url;

/**
 * Cards for links to the board's own threads, posts, forums and members.
 * They are made for each reader: whoever may not see a place, or ignores the
 * member who wrote there, sees the plain link.
 */
final readonly class BoardLinks
{
    private const int TEXT_LENGTH = 200;

    private string $host;
    private string $basePath;

    public function __construct(
        Config $config,
        private Router $router,
        private NodeRepository $nodes,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private ForumPolicy $policy,
        private Articles $articles,
        private IgnoreService $ignores,
        private Connection $db,
    ) {
        $url = Url::parse(Value::string($config->get('app.url')));
        $this->host = $url?->getAsciiHost() ?? '';
        $this->basePath = rtrim($url?->getPath() ?? '', '/');
    }

    /** Whether an address is on the board's own host. */
    public function isHere(string $link): bool
    {
        return $this->host !== '' && Url::parse($link)?->getAsciiHost() === $this->host;
    }

    /**
     * @param list<string> $links addresses on the board's host
     * @return array<string, LinkCard> by address; none for what the visitor may not see, and for other pages of the board
     */
    public function cards(Visitor $visitor, array $links): array
    {
        $targets = [];
        $ids = ['thread' => [], 'post' => [], 'forum' => [], 'member' => []];
        foreach ($links as $link) {
            $target = $this->target($link);
            if ($target !== null) {
                $targets[$link] = $target;
                $ids[$target[0]][] = $target[1];
            }
        }
        if ($targets === []) {
            return [];
        }
        $cards = [
            'forum' => $this->forums($visitor, $ids['forum']),
            'member' => $this->members($visitor, $ids['member']),
            ...$this->messages($visitor, $ids['thread'], $ids['post']),
        ];
        return array_filter(array_map(static fn (array $target): ?LinkCard => $cards[$target[0]][$target[1]] ?? null, $targets));
    }

    /**
     * What a link leads to.
     *
     * @return array{'thread'|'post'|'forum'|'member', int}|null
     */
    private function target(string $link): ?array
    {
        $url = Url::parse($link);
        $path = $url?->getPath() ?? '';
        if ($url === null || ($this->basePath !== '' && !str_starts_with($path, $this->basePath . '/'))) {
            return null;
        }
        try {
            $match = $this->router->match('GET', substr($path, strlen($this->basePath)));
        } catch (HttpException) {
            return null;
        }
        if ($match->name === 'thread' && preg_match('/^post-(\d{1,18})$/', $url->getFragment() ?? '', $m) === 1) {
            return ['post', (int) $m[1]];
        }
        $id = Value::int($match->parameters['id'] ?? 0);
        return in_array($match->name, ['thread', 'post', 'forum', 'member'], true) ? [$match->name, $id] : null;
    }

    /**
     * @param list<int> $threadIds
     * @param list<int> $postIds
     * @return array{thread: array<int, LinkCard>, post: array<int, LinkCard>}
     */
    private function messages(Visitor $visitor, array $threadIds, array $postIds): array
    {
        $posts = $this->postsById($postIds);
        $threads = [];
        foreach ($this->threads->findMany(array_values(array_unique([...$threadIds, ...array_map(static fn (Post $p): int => $p->threadId, array_values($posts))]))) as $thread) {
            if ($this->policy->canViewThread($visitor, $thread)) {
                $threads[$thread->id] = $thread;
            }
        }
        if ($threads === []) {
            return ['thread' => [], 'post' => []];
        }
        $wanted = array_intersect_key($threads, array_flip($threadIds));
        $openings = $this->postsById(array_values(array_map(static fn (Thread $t): int => $t->firstPostId, $wanted)));
        $articles = $this->articles->of(array_values(array_filter($threads, static fn (Thread $t): bool => $t->isArticle())), $visitor->permissions);
        $ignored = array_flip($this->ignores->ignoredIds($visitor->id));
        $forums = $this->nodes->tree();

        $cards = ['thread' => [], 'post' => []];
        foreach ($wanted as $id => $thread) {
            if (isset($ignored[$thread->userId])) {
                continue;
            }
            $opening = $openings[$thread->firstPostId] ?? null;
            $article = $articles[$id] ?? null;
            $cover = $article?->cover;
            $cards['thread'][$id] = new LinkCard(
                place: $this->text('links.thread_in', ['forum' => $forums->get($thread->nodeId)->title ?? '']),
                title: $thread->title,
                text: Str::limit(match (true) {
                    $article !== null => $article->summary(),
                    $opening !== null && $this->policy->canViewPost($visitor, $opening, $thread) => PlainText::forExcerpt($opening->messageHtml),
                    default => '',
                }, self::TEXT_LENGTH),
                image: $cover !== null ? $this->router->url($cover->hasThumbnail ? 'attachment.thumbnail' : 'attachment', ['id' => $cover->id]) : '',
                icon: $thread->isArticle() ? 'book' : 'messages',
                author: $thread->username,
                count: $this->text($thread->isArticle() ? 'articles.comments_count' : 'forum.replies_count', ['count' => $thread->replyCount]),
                time: $thread->createdAt,
            );
        }
        foreach ($posts as $id => $post) {
            $thread = $threads[$post->threadId] ?? null;
            if ($thread === null || isset($ignored[$post->userId]) || !$this->policy->canViewPost($visitor, $post, $thread)) {
                continue;
            }
            $cards['post'][$id] = new LinkCard(
                place: $this->text('links.post_in', ['forum' => $forums->get($thread->nodeId)->title ?? '']),
                title: $thread->title,
                text: Str::limit(PlainText::forExcerpt($post->messageHtml), self::TEXT_LENGTH),
                icon: 'message',
                author: $post->username,
                time: $post->createdAt,
            );
        }
        return $cards;
    }

    /**
     * @param list<int> $ids
     * @return array<int, Post>
     */
    private function postsById(array $ids): array
    {
        $posts = [];
        foreach ($ids === [] ? [] : $this->posts->findMany(array_values(array_unique($ids))) as $post) {
            $posts[$post->id] = $post;
        }
        return $posts;
    }

    /**
     * @param list<int> $ids
     * @return array<int, LinkCard>
     */
    private function forums(Visitor $visitor, array $ids): array
    {
        $cards = [];
        foreach ($ids as $id) {
            $node = $this->nodes->find($id);
            if ($node === null || $node->type !== NodeType::Forum || !$this->policy->canViewNode($visitor, $node)) {
                continue;
            }
            $cards[$id] = new LinkCard(
                place: $this->text('links.forum'),
                title: $node->title,
                text: Str::limit($node->description, self::TEXT_LENGTH),
                icon: 'folder',
                count: $visitor->can(Permission::ViewThreads, $id) ? $this->text('forum.threads_count', ['count' => $node->threadCount]) : '',
            );
        }
        return $cards;
    }

    /**
     * @param list<int> $ids
     * @return array<int, LinkCard>
     */
    private function members(Visitor $visitor, array $ids): array
    {
        if ($ids === [] || !$visitor->can(Permission::ViewProfiles)) {
            return [];
        }
        $cards = [];
        foreach ($this->db->select(
            "SELECT u.id, u.username, u.avatar_version, u.message_count, u.custom_title, g.style FROM users u
             LEFT JOIN user_groups g ON g.id = u.primary_group_id WHERE u.id IN (?) AND u.state = 'valid'",
            [array_values(array_unique($ids))],
        ) as $row) {
            $member = UserSummary::fromRow($row);
            $cards[$member->id] = new LinkCard(
                place: $this->text('links.member'),
                title: $member->username,
                text: (string) $row['custom_title'],
                icon: 'user',
                count: $this->text('links.messages', ['count' => (int) $row['message_count']]),
                member: $member,
            );
        }
        return $cards;
    }

    /**
     * @param array<string, string|int> $arguments
     */
    private function text(string $phrase, array $arguments = []): string
    {
        return Runtime::translator()->get($phrase, $arguments);
    }
}
