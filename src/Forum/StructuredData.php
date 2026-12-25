<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Formatter\PlainText;
use Inferno\Support\Str;
use Inferno\View\Runtime;

use function Inferno\View\absolute_route;

/**
 * schema.org data for search engines: a thread as a DiscussionForumPosting
 * (or an Article) with its replies on the page as comments, and the
 * breadcrumb trail.
 */
final class StructuredData
{
    /**
     * @param list<Post> $posts the posts shown on this page
     * @param list<array{title: string, url: string}> $crumbs
     * @param list<string> $keywords the thread's tags
     * @param ?Article $article what an article shows beyond its text
     * @return array<string, mixed>
     */
    public static function thread(Thread $thread, ?Post $first, array $posts, array $crumbs, string $url, array $keywords = [], ?Article $article = null): array
    {
        $posting = [
            '@type' => $article !== null ? 'Article' : 'DiscussionForumPosting',
            '@id' => $url,
            'url' => $url,
            'headline' => $thread->title,
            'datePublished' => gmdate(DATE_ATOM, $thread->createdAt),
            'author' => self::person($thread->userId, $thread->username),
            'text' => $first !== null ? Str::limit(PlainText::forExcerpt($first->messageHtml), 2000) : '',
            'interactionStatistic' => self::counter('CommentAction', $thread->replyCount),
        ];
        if ($article !== null) {
            unset($posting['text']);
            $posting += [
                'description' => $article->summary(),
                'commentCount' => $thread->replyCount,
                'wordCount' => $article->words,
                'timeRequired' => 'PT' . $article->minutes() . 'M',
            ];
            if ($article->cover !== null) {
                $posting['image'] = [
                    '@type' => 'ImageObject',
                    'url' => absolute_route('attachment', ['id' => $article->cover->id]),
                    'width' => $article->cover->width,
                    'height' => $article->cover->height,
                ];
            }
        }
        if ($thread->isSuggestion()) {
            $posting['interactionStatistic'] = [$posting['interactionStatistic'], self::counter('LikeAction', $thread->voteCount)];
        }
        if ($first !== null && $first->lastEditAt > 0) {
            $posting['dateModified'] = gmdate(DATE_ATOM, $first->lastEditAt);
        }
        if ($keywords !== []) {
            $posting['keywords'] = $keywords;
        }
        $comments = [];
        foreach ($posts as $post) {
            if ($post->id === $thread->firstPostId || $post->state !== ContentState::Visible) {
                continue;
            }
            $comments[] = [
                '@type' => 'Comment',
                'url' => absolute_route('post', ['id' => $post->id]),
                'datePublished' => gmdate(DATE_ATOM, $post->createdAt),
                'author' => self::person($post->userId, $post->username),
                'text' => Str::limit(PlainText::forExcerpt($post->messageHtml), 1000),
            ];
        }
        if ($comments !== []) {
            $posting['comment'] = $comments;
        }

        $origin = Runtime::address()->origin;
        $trail = [...$crumbs, ['title' => $thread->title, 'url' => $url]];
        $breadcrumbs = [
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(static fn (array $crumb, int $i): array => [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $crumb['title'],
                'item' => str_starts_with($crumb['url'], 'http') ? $crumb['url'] : $origin . $crumb['url'],
            ], $trail, array_keys($trail)),
        ];
        return ['@context' => 'https://schema.org', '@graph' => [$posting, $breadcrumbs]];
    }

    /**
     * @return array<string, string|int>
     */
    private static function counter(string $action, int $count): array
    {
        return ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/' . $action, 'userInteractionCount' => $count];
    }

    /**
     * @return array<string, string>
     */
    private static function person(int $userId, string $name): array
    {
        $person = ['@type' => 'Person', 'name' => $name];
        if ($userId > 0) {
            $person['url'] = absolute_route('member', ['id' => $userId, 'slug' => Str::slug($name)]);
        }
        return $person;
    }
}
