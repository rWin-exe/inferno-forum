<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Attachment\Attachment;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Formatter\PlainText;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionSet;
use Inferno\Security\ContentFilter;
use Inferno\Support\Str;
use Inferno\View\Runtime;
use Inferno\View\SafeHtml;

/**
 * Threads that are read like articles: their cover image, teaser and reading
 * time, for the cards in article forums and for the page of the article.
 *
 * Length and opening words are worked out when they are first asked for and
 * kept until the text changes, however it does (an edit, an earlier version
 * put back, a merge): nothing has to report a change here.
 */
final readonly class Articles
{
    public const int TEASER_LENGTH = 300;
    public const int ALT_LENGTH = 200;

    /** How much of the text stands in for a teaser. */
    private const int OPENING_LENGTH = 240;

    public function __construct(
        private Connection $db,
        private AttachmentService $attachments,
        private PostRepository $posts,
        private ForumPolicy $policy,
        private ContentFilter $filter,
        private ModerationLog $log,
    ) {
    }

    /**
     * What these threads show as articles, by thread. Covers are left out
     * where the reader may not see attachments.
     *
     * @param list<Thread> $threads
     * @return array<int, Article>
     */
    public function of(array $threads, PermissionSet $reader): array
    {
        if ($threads === []) {
            return [];
        }
        $kept = $this->upToDate($threads);
        $withFiles = [];
        foreach ($threads as $thread) {
            if ((int) ($kept[$thread->id]['cover_id'] ?? 0) !== Article::NO_COVER && $reader->has(Permission::ViewAttachments, $thread->nodeId)) {
                $withFiles[] = $thread->firstPostId;
            }
        }
        $files = $this->attachments->forContent('post', $withFiles);
        $articles = [];
        foreach ($threads as $thread) {
            $row = $kept[$thread->id] ?? [];
            $choice = (int) ($row['cover_id'] ?? Article::FIRST_IMAGE);
            $articles[$thread->id] = new Article(
                cover: self::cover($choice, $files[$thread->firstPostId] ?? []),
                coverAlt: (string) ($row['cover_alt'] ?? ''),
                coverChoice: $choice,
                teaser: (string) ($row['teaser'] ?? ''),
                opening: (string) ($row['opening'] ?? ''),
                words: (int) ($row['words'] ?? 0),
            );
        }
        return $articles;
    }

    /**
     * An article with everything its own page shows around the text. The
     * cover stands above it unless the text shows the same image already, and
     * as a still where it would move on its own.
     *
     * @return array{article: Article, cover: ?Attachment, still: bool, html: SafeHtml, contents: list<array{id: string, depth: int, text: string}>}|null
     */
    public function page(Visitor $visitor, Thread $thread, ?Post $first): ?array
    {
        if ($first === null || !$thread->isArticle()) {
            return null;
        }
        $article = $this->of([$thread], $visitor->permissions)[$thread->id];
        $text = ArticleText::withContents($first->html()->html);
        $cover = $article->cover;
        if ($cover !== null && preg_match('~<img\b[^>]*/attachments/' . $cover->id . '\b~', $first->messageHtml) === 1) {
            $cover = null;
        }
        return [
            'article' => $article,
            'cover' => $cover,
            'still' => $cover !== null && $cover->hasThumbnail && $cover->animated,
            'html' => new SafeHtml($text['html']),
            'contents' => $text['contents'],
        ];
    }

    /**
     * The images attached to the article, from which its cover is chosen.
     *
     * @return list<Attachment>
     */
    public function images(Thread $thread): array
    {
        return array_values(array_filter(
            $this->attachments->forContent('post', [$thread->firstPostId])[$thread->firstPostId] ?? [],
            static fn (Attachment $file): bool => $file->isImage,
        ));
    }

    /**
     * Sets the cover image and the teaser.
     *
     * @param int $cover an attached image's id, Article::FIRST_IMAGE or Article::NO_COVER
     */
    public function describe(Visitor $visitor, Thread $thread, int $cover, string $coverAlt, string $teaser): void
    {
        if (!$this->policy->canDescribeArticle($visitor, $thread, $this->posts->find($thread->firstPostId))) {
            throw new ForbiddenException();
        }
        if ($cover !== Article::NO_COVER && $cover !== Article::FIRST_IMAGE
            && !array_any($this->images($thread), static fn (Attachment $image): bool => $image->id === $cover)) {
            throw new ValidationException(['cover' => Runtime::translator()->get('articles.cover_missing')]);
        }
        $teaser = Str::squish(Str::clean($teaser));
        $coverAlt = Str::squish(Str::clean($coverAlt));
        foreach (['teaser' => $teaser, 'cover_alt' => $coverAlt] as $field => $text) {
            if (!$visitor->can(Permission::BypassModeration, $thread->nodeId) && ($word = $this->filter->match($text)) !== null) {
                throw new ValidationException([$field => Runtime::translator()->get('posting.filtered', ['word' => $word])]);
            }
        }
        $this->db->upsert('articles', [
            'thread_id' => $thread->id,
            'cover_id' => $cover,
            'cover_alt' => $coverAlt,
            'teaser' => $teaser !== '' ? $teaser : null,
        ], ['thread_id']);
        if ($thread->userId !== $visitor->id) {
            $this->log->record($visitor, 'article_describe', 'thread', $thread->id, $thread->title, $thread->userId);
        }
    }

    /**
     * The teasers authors wrote themselves, for feeds.
     *
     * @param list<int> $threadIds
     * @return array<int, string> by thread
     */
    public function teasers(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $teasers = [];
        foreach ($this->db->select(
            "SELECT a.thread_id, a.teaser FROM articles a INNER JOIN threads t ON t.id = a.thread_id
             WHERE a.thread_id IN (?) AND a.teaser IS NOT NULL AND t.thread_type = 'article'",
            [$threadIds],
        ) as $row) {
            $teasers[(int) $row['thread_id']] = (string) $row['teaser'];
        }
        return $teasers;
    }

    /**
     * The thread went into another: its cover and teaser go along if the
     * other now begins with its text, otherwise they are gone with it.
     */
    public function carry(Thread $thread, int $successorId): void
    {
        $opensWith = (int) $this->db->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$successorId]);
        if ($opensWith === $thread->firstPostId && (int) $this->db->scalar('SELECT COUNT(*) FROM articles WHERE thread_id = ?', [$thread->id]) > 0) {
            $this->db->delete('articles', ['thread_id' => $successorId]);
            $this->db->update('articles', ['thread_id' => $successorId], ['thread_id' => $thread->id]);
            return;
        }
        $this->db->delete('articles', ['thread_id' => $thread->id]);
    }

    /**
     * The rows of these threads, worked out anew where the text has changed.
     *
     * @param list<Thread> $threads
     * @return array<array-key, array<string, scalar|null>> by thread
     */
    private function upToDate(array $threads): array
    {
        $kept = $this->db->keyed(
            'SELECT thread_id, cover_id, cover_alt, teaser, opening, words, counted_for FROM articles WHERE thread_id IN (?)',
            [array_map(static fn (Thread $t): int => $t->id, $threads)],
        );
        $versions = [];
        foreach ($this->db->select(
            'SELECT id, edit_count, render_version FROM posts WHERE id IN (?)',
            [array_map(static fn (Thread $t): int => $t->firstPostId, $threads)],
        ) as $post) {
            $versions[(int) $post['id']] = $post['id'] . '.' . $post['edit_count'] . '.' . $post['render_version'];
        }
        $outdated = [];
        foreach ($threads as $thread) {
            $version = $versions[$thread->firstPostId] ?? '';
            if ($version !== '' && (string) ($kept[$thread->id]['counted_for'] ?? '') !== $version) {
                $outdated[$thread->firstPostId] = $thread->id;
            }
        }
        if ($outdated === []) {
            return $kept;
        }
        foreach ($this->db->select('SELECT id, message_html FROM posts WHERE id IN (?)', [array_keys($outdated)]) as $post) {
            $threadId = $outdated[(int) $post['id']];
            $counted = [
                'opening' => PlainText::opening((string) $post['message_html'], self::OPENING_LENGTH),
                'words' => ArticleText::words((string) $post['message_html']),
                'counted_for' => $versions[(int) $post['id']],
            ];
            $this->db->upsert('articles', ['thread_id' => $threadId, ...$counted], ['thread_id']);
            $kept[$threadId] = [...($kept[$threadId] ?? []), ...$counted];
        }
        return $kept;
    }

    /** @param list<Attachment> $files the files attached to the opening post */
    private static function cover(int $choice, array $files): ?Attachment
    {
        $images = array_filter($files, static fn (Attachment $file): bool => $file->isImage);
        // The chosen image may be gone by now: then the first one stands in for it.
        return array_find($images, static fn (Attachment $file): bool => $file->id === $choice) ?? array_first($images);
    }
}
