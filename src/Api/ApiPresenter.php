<?php

declare(strict_types=1);

namespace Inferno\Api;

use Inferno\Alert\Alert;
use Inferno\EarlyPost\EarlyPost;
use Inferno\Forum\Article;
use Inferno\Forum\Fields\FieldType;
use Inferno\Forum\Fields\FieldValue;
use Inferno\Forum\Fields\ThreadField;
use Inferno\Forum\Node;
use Inferno\Forum\Post;
use Inferno\Forum\Tag;
use Inferno\Forum\Thread;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Language;
use Inferno\Reaction\Reaction;
use Inferno\Search\SearchHit;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\User\User;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;
use Inferno\Warning\Warning;
use Inferno\Warning\WarningPreset;

use function Inferno\View\absolute_route;
use function Inferno\View\avatar_url;

/**
 * The JSON shape of API objects. Times are ISO 8601 in UTC, links are
 * absolute, and post HTML is the board's own sanitised rendering.
 */
final class ApiPresenter
{
    private const int MAX_PER_PAGE = 100;

    /**
     * @param string $language what its members write in, '' for a forum for everyone
     * @return array<string, mixed>
     */
    public static function forum(Node $node, string $language): array
    {
        return [
            'id' => $node->id,
            'parent_id' => $node->parentId,
            'type' => $node->type->value,
            'title' => $node->title,
            'description' => $node->description,
            'language' => $language === '' ? null : Language::tag($language),
            'thread_count' => $node->threadCount,
            'post_count' => $node->postCount,
            'last_post_at' => self::time($node->lastPostAt),
            'url' => absolute_route('forum', ['id' => $node->id, 'slug' => $node->slug]),
        ];
    }

    /**
     * What a forum asks about its threads: how a new thread answers, and how
     * the list of threads is filtered.
     *
     * @return array<string, mixed>
     */
    public static function field(ThreadField $field): array
    {
        return [
            'id' => $field->id,
            'name' => $field->inputName(),
            'title' => $field->title,
            'description' => $field->description,
            'type' => $field->type->value,
            'unit' => $field->unit,
            'decimals' => $field->type === FieldType::Number ? $field->decimals : null,
            'max_length' => $field->type === FieldType::Text ? $field->maxLength : null,
            'required' => $field->isRequired,
            'filter' => $field->isFilterable ? $field->filterName() : null,
            'options' => array_map(
                static fn (int $id, string $title): array => ['id' => $id, 'title' => $title],
                array_keys($field->options),
                array_values($field->options),
            ),
        ];
    }

    /**
     * @param list<Tag> $tags
     * @param ?bool $voted whether the key's member voted for the suggestion; null where there is no such member
     * @param ?Article $article what an article shows beyond its text, as far as the reader may see it
     * @param list<FieldValue> $fields what it says to the fields of its forum
     * @return array<string, mixed>
     */
    public static function thread(Thread $thread, array $tags = [], ?bool $voted = null, ?Article $article = null, array $fields = []): array
    {
        return [
            'id' => $thread->id,
            'forum_id' => $thread->nodeId,
            'title' => $thread->title,
            'author' => ['id' => $thread->userId, 'username' => $thread->username],
            'created_at' => self::time($thread->createdAt),
            'reply_count' => $thread->replyCount,
            'view_count' => $thread->viewCount,
            'state' => $thread->state->value,
            'type' => $thread->type->value,
            'is_sticky' => $thread->isSticky,
            'is_locked' => $thread->isLocked,
            'is_sunk' => $thread->isSunk,
            'is_solved' => $thread->isSolved(),
            'suggestion' => $thread->isSuggestion()
                ? ['status' => $thread->suggestionStatus->value, 'votes' => $thread->voteCount] + ($voted !== null ? ['voted' => $voted] : [])
                : null,
            'article' => $thread->isArticle() && $article !== null ? [
                'teaser' => $article->summary(),
                'words' => $article->words,
                'reading_minutes' => $article->minutes(),
                'cover' => $article->cover !== null ? [
                    'url' => absolute_route('attachment', ['id' => $article->cover->id]),
                    'width' => $article->cover->width,
                    'height' => $article->cover->height,
                    'description' => $article->coverAlt,
                ] : null,
            ] : null,
            'has_poll' => $thread->hasPoll,
            'prefix_id' => $thread->prefixId,
            'tags' => array_map(static fn (Tag $tag): string => $tag->name, $tags),
            'fields' => array_map(static fn (FieldValue $value): array => [
                'id' => $value->field->id,
                'title' => $value->field->title,
                'value' => $value->plain(),
                'text' => $value->text(),
            ], $fields),
            'first_post_id' => $thread->firstPostId,
            'last_post' => ['id' => $thread->lastPostId, 'at' => self::time($thread->lastPostAt), 'username' => $thread->lastPostUsername],
            'url' => absolute_route('thread', ['id' => $thread->id, 'slug' => $thread->slug()]),
        ];
    }

    /**
     * @param ?int $ownReactionId the reaction the key's member gave the post, if any
     * @return array<string, mixed>
     */
    public static function post(Post $post, ?int $ownReactionId = null): array
    {
        return [
            'id' => $post->id,
            'thread_id' => $post->threadId,
            'position' => $post->position,
            'author' => [
                'id' => $post->userId,
                'username' => $post->username,
                'avatar_url' => $post->author !== null && $post->author->id > 0 ? avatar_url($post->author, 'lg') : null,
            ],
            'created_at' => self::time($post->createdAt),
            'edited_at' => self::time($post->lastEditAt),
            'state' => $post->state->value,
            'message' => $post->message,
            'html' => $post->html()->html,
            'reaction_score' => $post->reactionScore,
            'reactions' => self::reactionCounts($post->reactionCounts),
            'own_reaction_id' => $ownReactionId,
            'url' => absolute_route('post', ['id' => $post->id]),
        ];
    }

    /**
     * The member's reaction on a post after a change, with the post's counts.
     *
     * @param array{reaction_id: ?int, counts: array<int, int>, score: int} $state
     * @return array<string, mixed>
     */
    public static function reactionState(int $postId, array $state): array
    {
        return [
            'post_id' => $postId,
            'own_reaction_id' => $state['reaction_id'],
            'reactions' => self::reactionCounts($state['counts']),
            'reaction_score' => $state['score'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function reaction(Reaction $reaction, string $name): array
    {
        return [
            'id' => $reaction->id,
            'name' => $name,
            'emoji' => $reaction->emoji,
            'score' => $reaction->score,
            'is_active' => $reaction->isActive,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function alert(Alert $alert, string $text): array
    {
        [$route, $parameters, $query] = $alert->target();
        return [
            'id' => $alert->id,
            'type' => $alert->type->value,
            'content' => ['type' => $alert->contentType, 'id' => $alert->contentId],
            'actor' => $alert->actor !== null ? ['id' => $alert->actor->id, 'username' => $alert->actor->username] : null,
            'others' => $alert->others,
            'text' => $text,
            'created_at' => self::time($alert->createdAt),
            'viewed_at' => self::time($alert->viewedAt),
            'read_at' => self::time($alert->readAt),
            'url' => absolute_route($route, $parameters, $query),
        ];
    }

    /**
     * @param list<string> $terms the words the search matched, to place the excerpt
     * @return array<string, mixed>
     */
    public static function searchHit(SearchHit $hit, array $terms): array
    {
        return [
            'post_id' => $hit->postId,
            'thread_id' => $hit->threadId,
            'forum_id' => $hit->nodeId,
            'thread_title' => $hit->threadTitle,
            'is_first_post' => $hit->isFirstPost,
            'excerpt' => Str::excerpt($hit->body, $terms),
            'author' => ['id' => $hit->author->id, 'username' => $hit->author->username],
            'created_at' => self::time($hit->createdAt),
            'url' => absolute_route('post', ['id' => $hit->postId]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function member(User|UserSummary $member): array
    {
        $user = $member instanceof User ? $member : null;
        return [
            'id' => $member->id,
            'username' => $member->username,
            'title' => $user !== null ? $user->title : '',
            'avatar_url' => avatar_url($member, 'lg'),
            'joined_at' => $user !== null ? self::time($user->createdAt) : null,
            'message_count' => $user->messageCount ?? null,
            'reaction_score' => $user->reactionScore ?? null,
            'solution_count' => $user->solutionCount ?? null,
            'trophy_points' => $user->trophyPoints ?? null,
            'url' => absolute_route('member', ['id' => $member->id, 'slug' => \Inferno\Support\Str::slug($member->username)]),
        ];
    }

    /**
     * Something that waits for approval: a reply, or a thread with its first post.
     *
     * @param array<string, mixed> $thread as thread() shows it
     * @param array<string, mixed> $post as post() shows it
     * @param string $reason why it waits, in the member's language; '' when nothing is known
     * @return array<string, mixed>
     */
    public static function waiting(array $thread, array $post, bool $isThread, int $since, int $reportId, string $reason): array
    {
        return [
            'is_thread' => $isThread,
            'waiting_since' => self::time($since),
            'reason' => $reason === '' ? null : $reason,
            'report_id' => $reportId === 0 ? null : $reportId,
            'thread' => $thread,
            'post' => $post,
        ];
    }

    /**
     * @param array<string, scalar|null> $row columns of reports
     * @return array<string, mixed>
     */
    public static function report(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'state' => (string) $row['state'],
            'content' => ['type' => (string) $row['content_type'], 'id' => (int) $row['content_id'], 'title' => (string) $row['content_title']],
            'author' => ['id' => (int) $row['content_user_id'], 'username' => (string) $row['content_username']],
            'forum_id' => (int) $row['node_id'] === 0 ? null : (int) $row['node_id'],
            'report_count' => (int) $row['report_count'],
            'first_report_at' => self::time((int) $row['first_report_at']),
            'last_report_at' => self::time((int) $row['last_report_at']),
            'assigned_to' => (int) $row['assigned_user_id'] === 0 ? null : (int) $row['assigned_user_id'],
            'is_held' => (int) $row['held_at'] > 0,
            'resolved_at' => self::time((int) $row['resolved_at']),
            'resolved_by' => (int) $row['resolved_by_user_id'] === 0 ? null : (int) $row['resolved_by_user_id'],
            'url' => absolute_route('mod.report', ['id' => (int) $row['id']]),
        ];
    }

    /**
     * @param array<string, scalar|null> $row columns of report_comments
     * @return array<string, mixed>
     */
    public static function reportComment(array $row): array
    {
        $snapshot = is_string($row['snapshot'] ?? null) ? json_decode($row['snapshot'], true) : null;
        return [
            'id' => (int) $row['id'],
            'author' => ['id' => (int) $row['user_id'], 'username' => (string) $row['username']],
            'is_report' => (bool) $row['is_report'],
            'subject' => ($row['subject'] ?? '') === '' ? null : (string) $row['subject'],
            'message' => (string) $row['message'],
            // What was reported as it was then: its author may have changed it since.
            'reported' => is_array($snapshot) && $snapshot !== [] ? $snapshot : null,
            'change' => ($row['state_change'] ?? '') === '' ? null : (string) $row['state_change'],
            'created_at' => self::time((int) $row['created_at']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function warning(Warning $warning, int $now): array
    {
        return [
            'id' => $warning->id,
            'member_id' => $warning->userId,
            'reason' => $warning->reason,
            'reason_id' => $warning->presetId === 0 ? null : $warning->presetId,
            'points' => $warning->points,
            'counts' => $warning->counts($now),
            'post_id' => $warning->postId === 0 ? null : $warning->postId,
            'member_message' => $warning->memberMessage,
            'staff_note' => $warning->staffNote,
            'public_note' => $warning->publicNote,
            'given_by' => ['id' => $warning->warnedByUserId, 'username' => $warning->warnedByUsername],
            'created_at' => self::time($warning->createdAt),
            'expires_at' => self::time($warning->expiresAt),
            'withdrawn_at' => self::time($warning->withdrawnAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function warningReason(WarningPreset $preset): array
    {
        return [
            'id' => $preset->id,
            'title' => $preset->title,
            'points' => $preset->points,
            'days' => $preset->expiryDays,
            'member_message' => $preset->memberMessage,
        ];
    }

    /**
     * @param array{expires_at: int, reason: string, created_at: int, banned_by_user_id: int} $ban
     * @return array<string, mixed>
     */
    public static function ban(int $memberId, array $ban): array
    {
        return [
            'member_id' => $memberId,
            'reason' => $ban['reason'],
            'banned_by' => $ban['banned_by_user_id'],
            'created_at' => self::time($ban['created_at']),
            'expires_at' => self::time($ban['expires_at']),
        ];
    }

    /**
     * @param array<string, mixed> $entry from ModerationLog::recent()
     * @return array<string, mixed>
     */
    public static function logEntry(array $entry): array
    {
        $details = Value::map($entry['details'] ?? []);
        return [
            'id' => Value::int($entry['id'] ?? 0),
            'action' => Value::string($entry['action'] ?? ''),
            'content' => ['type' => Value::string($entry['content_type'] ?? ''), 'id' => Value::int($entry['content_id'] ?? 0), 'title' => Value::string($entry['content_title'] ?? '')],
            // Nobody for what the board did by itself.
            'actor' => Value::int($entry['user_id'] ?? 0) === 0 ? null : ['id' => Value::int($entry['user_id'] ?? 0), 'username' => Value::string($entry['username'] ?? '')],
            'member_id' => Value::int($entry['content_user_id'] ?? 0) === 0 ? null : Value::int($entry['content_user_id'] ?? 0),
            'details' => $details === [] ? null : $details,
            'created_at' => self::time(Value::int($entry['created_at'] ?? 0)),
        ];
    }

    /**
     * An account as administrators see it.
     *
     * @param array<string, scalar|null> $row columns of users
     * @param list<int> $secondaryGroups
     * @return array<string, mixed>
     */
    public static function account(array $row, array $secondaryGroups): array
    {
        return [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'email' => (string) $row['email'],
            'email_confirmed' => (int) $row['email_confirmed_at'] > 0,
            'email_unreachable' => (int) $row['email_unreachable_at'] > 0,
            'state' => (string) $row['state'],
            'is_banned' => (bool) $row['is_banned'],
            'is_team' => (bool) $row['is_staff'],
            'primary_group_id' => (int) $row['primary_group_id'],
            'group_ids' => $secondaryGroups,
            'custom_title' => (string) $row['custom_title'],
            'message_count' => (int) $row['message_count'],
            'joined_at' => self::time((int) $row['created_at']),
            'last_active_at' => self::time((int) $row['last_activity_at']),
            'url' => absolute_route('member', ['id' => (int) $row['id'], 'slug' => Str::slug((string) $row['username'])]),
        ];
    }

    /**
     * A registration that waits, as far as whoever decides may see it: the
     * complete e-mail address only for those who manage members, and never
     * the applicant's addresses on the network.
     *
     * @param array{id: int, member: UserSummary, email: string, note: string, provider: string, texts: list<EarlyPost>, registered_at: int, ...} $pending from RegistrationQueue::pending()
     * @return array<string, mixed>
     */
    public static function registration(array $pending): array
    {
        return [
            'member' => ['id' => $pending['id'], 'username' => $pending['member']->username],
            'email' => $pending['email'],
            'note' => $pending['note'],
            'provider' => $pending['provider'] === '' ? null : $pending['provider'],
            // What they wrote before signing up; it is posted with the approval.
            'texts' => array_map(static fn (EarlyPost $text): array => ['title' => $text->title, 'message' => $text->message], $pending['texts']),
            'registered_at' => self::time($pending['registered_at']),
        ];
    }

    /** The answer to a call that leaves nothing to show. */
    public static function nothing(): Response
    {
        return new Response('', 204, ['Content-Type' => 'application/json']);
    }

    /**
     * The page a request asks for, and how much is on it.
     *
     * @param int $default how much without "per_page"
     * @return array{0: int, 1: int}
     */
    public static function paging(Request $request, int $default): array
    {
        if ($request->int('page') < 0) {
            throw new ValidationException(['page' => Runtime::translator()->get('validation.invalid')]);
        }
        return [$request->page(), $request->int('per_page') > 0 ? min(self::MAX_PER_PAGE, $request->int('per_page')) : $default];
    }

    /**
     * @return array{page: int, per_page: int, total: int, pages: int}
     */
    public static function meta(int $page, int $perPage, int $total): array
    {
        return ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => max(1, (int) ceil($total / max(1, $perPage)))];
    }

    /**
     * Counts as a list, in the board's order of reactions: JSON objects with
     * number keys read badly in most languages.
     *
     * @param array<int, int> $counts reaction id => count
     * @return list<array{reaction_id: int, count: int}>
     */
    private static function reactionCounts(array $counts): array
    {
        $list = [];
        foreach ($counts as $reactionId => $count) {
            $list[] = ['reaction_id' => $reactionId, 'count' => $count];
        }
        return $list;
    }

    private static function time(int $timestamp): ?string
    {
        return $timestamp > 0 ? gmdate('Y-m-d\TH:i:s\Z', $timestamp) : null;
    }
}
