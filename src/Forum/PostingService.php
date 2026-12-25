<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Attachment\Attachment;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Event\EventDispatcher;
use Inferno\Event\PostCreated;
use Inferno\Event\PostEdited;
use Inferno\Event\PostSubmitting;
use Inferno\Event\ThreadCreated;
use Inferno\Formatter\FormattedMessage;
use Inferno\Formatter\PlainText;
use Inferno\Forum\Fields\FieldChange;
use Inferno\Forum\Fields\FieldType;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Moderation\HoldReason;
use Inferno\Moderation\ModerationLog;
use Inferno\Moderation\ReplyBans;
use Inferno\Moderation\StaffAlerts;
use Inferno\Permission\Permission;
use Inferno\Poll\PollInput;
use Inferno\Poll\PollService;
use Inferno\Search\SearchIndexer;
use Inferno\Security\ContentFilter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\FloodCheck;
use Inferno\User\GroupMentions;
use Inferno\User\User;
use Inferno\View\Runtime;
use Inferno\Warning\PostingHolds;
use Inferno\Webhook\ContentChanges;
use Inferno\Webhook\WebhookService;

/**
 * Creating and editing threads and posts.
 *
 * All counters (thread replies, forum totals, member post counts, last
 * post data) are maintained inside the same transaction as the write.
 * A post's position is derived from the thread's reply counter after it
 * has been incremented under the row lock, so concurrent replies can
 * never receive the same position.
 */
final readonly class PostingService
{
    /** Below this many messages, a member's links to other sites are limited. */
    public const int NEW_MEMBER_MESSAGES = 5;

    public function __construct(
        private Connection $db,
        private MessageRenderer $renderer,
        private Clock $clock,
        private Settings $settings,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private NodeRepository $nodes,
        private ReadTracker $reads,
        private WatchService $watches,
        private SearchIndexer $search,
        private Notifier $notifier,
        private AttachmentService $attachments,
        private ForumPolicy $policy,
        private Application $app,
        private PollService $polls,
        private PrefixRepository $prefixes,
        private RevisionService $revisions,
        private ContentFilter $filter,
        private TagService $tags,
        private WebhookService $webhooks,
        private EventDispatcher $events,
        private ReplyBans $replyBans,
        private ThreadEvents $threadEvents,
        private StaffAlerts $staffAlerts,
        private GroupMentions $groupMentions,
        private PostingHolds $holds,
        private ModerationLog $log,
        private FloodCheck $flood,
        private ThreadFieldValues $fields,
        private ContentTranslations $translations,
        private ContentChanges $changes,
    ) {
    }

    /**
     * Checks a new thread as createThread() does, without starting it (a
     * thread written now and published later): who may start it, its
     * prefix, title, message and what it says to the forum's fields. Returns
     * the last three as they would be stored.
     *
     * @param list<string> $tags tag names from TagService::parse()
     * @param bool $flood whether the wait between posts applies
     * @param array<int, mixed> $answers from ThreadFieldValues::sent()
     * @return array{string, string, array<int, string|list<int>>}
     */
    public function validateThread(
        Visitor $visitor,
        Node $node,
        string $title,
        string $message,
        ?PollInput $poll = null,
        int $prefixId = 0,
        array $tags = [],
        bool $flood = true,
        array $answers = [],
    ): array {
        $user = $visitor->requireMember();
        if (!$this->policy->canPostThread($visitor, $node)
            || ($poll !== null && !$this->policy->canCreatePoll($visitor, $node))
            || ($tags !== [] && !$this->policy->canTag($visitor, $node))) {
            throw new ForbiddenException();
        }
        $this->checkPrefix($node, $prefixId);
        if ($flood) {
            $this->flood->pass($visitor, $user);
        }
        $title = $this->validateTitle($title);
        $message = Str::clean($message);
        $this->validateMessage($message);
        return [$title, $message, $this->fields->check($node, $answers)];
    }

    /**
     * Checks a text whose author has no account yet, as far as anyone's text
     * can be checked: its length, and the words the board refuses.
     *
     * @param string|null $title null for a reply
     * @param bool $words whether refused words count as well
     * @return array{string, string} the title and the message as they would be stored
     * @throws ValidationException naming every field that needs a change
     */
    public function validateEarly(?string $title, string $message, bool $words = true): array
    {
        $errors = [];
        if ($title !== null) {
            try {
                $title = $this->validateTitle($title);
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }
        $message = Str::clean($message);
        try {
            $this->validateMessage($message);
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        if ($words && $this->filter->rejects() && ($word = $this->filter->match($title ?? '', $message)) !== null) {
            $errors += ['message' => Runtime::translator()->get('posting.filtered', ['word' => $word])];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return [$title ?? '', $message];
    }

    /**
     * @param list<string> $tags tag names from TagService::parse()
     * @param Post|null $replyTo the post in another thread that the new thread answers
     * @param bool $flood whether the wait between posts applies: not to a
     *        thread the board publishes for its author, who wrote it earlier
     * @param array<int, mixed> $answers what it says to the forum's fields, from ThreadFieldValues::sent()
     */
    public function createThread(
        Visitor $visitor,
        Node $node,
        string $title,
        string $message,
        string $attachmentKey = '',
        ?PollInput $poll = null,
        int $prefixId = 0,
        ThreadType $type = ThreadType::Discussion,
        array $tags = [],
        ?Post $replyTo = null,
        bool $flood = true,
        array $answers = [],
    ): Thread
    {
        $user = $visitor->requireMember();
        [$title, $message, $answers] = $this->validateThread($visitor, $node, $title, $message, $poll, $prefixId, $tags, $flood, $answers);
        $typed = $this->fields->typed($answers);

        $attachmentKey = $this->filesFor($visitor, $node->id, $attachmentKey);
        $formatted = $this->renderer->render($message, $this->attachments->pending($attachmentKey, $user->id), groupMentions: true);
        $filtered = $this->filterHold($visitor, $node->id, $title, $message, ...array_values($typed));
        // Extensions are asked in any case: they may refuse what the word filter only holds.
        $extension = $this->screen(new PostSubmitting($visitor, $node, null, null, $title, $message, $typed));
        $hold = $filtered ?? $extension ?? $this->holdReason($visitor, $user, $node, $formatted->linkCount + $this->fields->links($answers), isThread: true);
        $state = $hold !== null ? ContentState::Moderated : ContentState::Visible;
        $now = $this->clock->timestamp();
        $ip = $visitor->ip;

        $type = $node->mode->typeFor($type);

        // A thread can answer a post the member may see. Where they could
        // have replied there as well, that post's thread says so.
        $linkBack = false;
        if ($replyTo !== null) {
            $source = $this->threads->find($replyTo->threadId);
            $sourceNode = $source !== null ? $this->nodes->find($source->nodeId) : null;
            if ($source === null || $sourceNode === null || $replyTo->state !== ContentState::Visible || $source->state !== ContentState::Visible
                || !$this->policy->canViewPost($visitor, $replyTo, $source)) {
                $replyTo = null;
            } else {
                $linkBack = $this->policy->canReply($visitor, $source, $sourceNode) && $this->replyBans->against($visitor, $source) === null;
            }
        }

        [$thread, $post] = $this->db->transaction(function (Connection $db) use ($user, $node, $title, $message, $formatted, $state, $hold, $now, $attachmentKey, $ip, $poll, $prefixId, $type, $tags, $answers, $replyTo, $linkBack): array {
            $threadId = $db->insert('threads', [
                'node_id' => $node->id,
                'prefix_id' => $prefixId,
                'thread_type' => $type->value,
                'suggestion_status' => SuggestionStatus::initial($type),
                'user_id' => $user->id,
                'username' => $user->username,
                'title' => $title,
                'created_at' => $now,
                'last_post_at' => $now,
                'bumped_at' => $now,
                'last_post_user_id' => $user->id,
                'last_post_username' => $user->username,
                'state' => $state->value,
                'reply_to_post_id' => $replyTo->id ?? 0,
            ]);
            $postId = $db->insert('posts', [
                'thread_id' => $threadId,
                'user_id' => $user->id,
                'username' => $user->username,
                'created_at' => $now,
                'position' => 0,
                'state' => ContentState::Visible->value,
                'hold_reason' => $hold ?? '',
                'message' => $message,
                'message_html' => $formatted->html,
                'render_version' => $this->renderer->version(),
                'ip' => $ip,
            ]);
            $db->update('threads', ['first_post_id' => $postId, 'last_post_id' => $postId], ['id' => $threadId]);
            $this->attachToPost($attachmentKey, $user, $postId);
            if ($poll !== null) {
                $this->polls->create($threadId, $poll);
            }
            $this->tags->tagNewThread($threadId, $user->id, $tags);
            $this->fields->add($threadId, $answers);
            if ($replyTo !== null && $linkBack) {
                $this->threadEvents->record($replyTo->threadId, 'branch', $user->id, ['thread_id' => $threadId, 'post_id' => $replyTo->id]);
            }

            if ($state === ContentState::Visible) {
                $db->execute(
                    'UPDATE nodes SET thread_count = thread_count + 1, post_count = post_count + 1, last_post_id = ?, last_post_at = ?,
                        last_post_user_id = ?, last_post_username = ?, last_thread_id = ?, last_thread_title = ? WHERE id = ?',
                    [$postId, $now, $user->id, $user->username, $threadId, $title, $node->id],
                );
                $db->execute(
                    'UPDATE users SET thread_count = thread_count + 1, message_count = message_count + ? WHERE id = ?',
                    [$node->countMessages ? 1 : 0, $user->id],
                );
            }
            $db->update('users', ['last_post_at' => $now], ['id' => $user->id]);

            $thread = $this->threads->find($threadId) ?? throw new \LogicException('Thread vanished during creation.');
            $post = $this->posts->find($postId) ?? throw new \LogicException('Post vanished during creation.');
            if ($state === ContentState::Visible) {
                $this->search->indexPost($post, $thread, PlainText::forSearch($formatted->html));
            }
            return [$thread, $post];
        });

        $this->reads->markThreadRead($user, $thread, $now, 0);
        if ($user->autoWatch) {
            $this->watches->watch($user->id, $thread->id, $user->emailOnWatch);
        }
        if ($state === ContentState::Visible) {
            $this->app->defer(fn () => $this->notifier->postCreated($thread, $post, $user->summary(), $formatted->mentionedUserIds, $formatted->quotedPostIds, $this->groupMentions->alertable($user, $formatted->mentionedGroupIds)));
            $this->app->defer(fn () => $this->webhooks->threadCreated($thread, $post));
        } elseif ($state === ContentState::Moderated) {
            $this->app->defer(fn () => $this->staffAlerts->contentHeld($thread->nodeId, $thread->title, $user->id, $user->username));
        }
        if ($this->events->hasListeners(ThreadCreated::class)) {
            $this->app->defer(function () use ($thread, $post, $user): void {
                $this->events->dispatch(new ThreadCreated($thread, $post, $user));
            });
        }
        $this->nodes->forget();
        return $thread;
    }

    /**
     * A thread's prefix must be one the forum offers, and one is needed where
     * the forum requires it.
     */
    public function checkPrefix(Node $node, int $prefixId): void
    {
        $offered = $this->prefixes->forNode($node->id);
        if ($prefixId !== 0 && !$this->prefixes->isAvailable($prefixId, $node->id)) {
            throw new ValidationException(['prefix_id' => Runtime::translator()->get('prefixes.error_invalid')]);
        }
        if ($prefixId === 0 && $node->requirePrefix && $offered !== []) {
            throw new ValidationException(['prefix_id' => Runtime::translator()->get('prefixes.error_required')]);
        }
    }

    /**
     * @param bool $flood whether the wait between posts applies (see createThread())
     */
    public function reply(Visitor $visitor, Thread $thread, Node $node, string $message, string $attachmentKey = '', bool $flood = true): Post
    {
        $user = $visitor->requireMember();
        if (!$this->policy->canReply($visitor, $thread, $node)) {
            throw new ForbiddenException(Runtime::translator()->get($thread->isLocked ? 'posting.thread_locked' : 'errors.no_permission'));
        }
        if ($this->replyBans->against($visitor, $thread) !== null) {
            throw new ForbiddenException(Runtime::translator()->get('moderation.reply_banned'));
        }
        if ($flood) {
            $this->flood->pass($visitor, $user);
        }
        $message = Str::clean($message);
        $this->validateMessage($message);

        $attachmentKey = $this->filesFor($visitor, $node->id, $attachmentKey);
        $formatted = $this->renderer->render($message, $this->attachments->pending($attachmentKey, $user->id), groupMentions: true);
        $filtered = $this->filterHold($visitor, $node->id, $message);
        $extension = $this->screen(new PostSubmitting($visitor, $node, $thread, null, '', $message));
        $hold = $thread->state === ContentState::Visible
            ? $filtered ?? $extension ?? $this->holdReason($visitor, $user, $node, $formatted->linkCount, isThread: false)
            : null; // replies inside a moderated thread follow the thread's fate
        $state = $hold !== null ? ContentState::Moderated : ContentState::Visible;
        $now = $this->clock->timestamp();
        $ip = $visitor->ip;

        $post = $this->db->transaction(function (Connection $db) use ($user, $thread, $node, $message, $formatted, $state, $hold, $now, $attachmentKey, $ip): Post {
            if ($state === ContentState::Visible) {
                // Lock the thread row by updating it first; read back the new reply count.
                $db->execute(
                    'UPDATE threads SET reply_count = reply_count + 1, last_post_at = ?, last_post_user_id = ?, last_post_username = ?,
                        bumped_at = CASE WHEN is_sunk = 1 THEN bumped_at ELSE ? END WHERE id = ?',
                    [$now, $user->id, $user->username, $now, $thread->id],
                );
            }
            $current = $db->first('SELECT reply_count, is_sunk FROM threads WHERE id = ?', [$thread->id]) ?? ['reply_count' => 0, 'is_sunk' => 0];
            $position = (int) $current['reply_count'] + ($state === ContentState::Visible ? 0 : 1);

            $postId = $db->insert('posts', [
                'thread_id' => $thread->id,
                'user_id' => $user->id,
                'username' => $user->username,
                'created_at' => $now,
                'position' => $position,
                'state' => $state->value,
                'hold_reason' => $hold ?? '',
                'message' => $message,
                'message_html' => $formatted->html,
                'render_version' => $this->renderer->version(),
                'ip' => $ip,
            ]);
            $this->attachToPost($attachmentKey, $user, $postId);

            if ($state === ContentState::Visible) {
                $db->update('threads', ['last_post_id' => $postId], ['id' => $thread->id]);
                if ($thread->state === ContentState::Visible) {
                    $latest = 'last_post_id = ?, last_post_at = ?, last_post_user_id = ?, last_post_username = ?, last_thread_id = ?, last_thread_title = ?';
                    $values = [$postId, $now, $user->id, $user->username, $thread->id, $thread->title];
                    if ($current['is_sunk']) {
                        // Counted, but the forum's latest post only where the thread is its latest anyway.
                        $db->execute('UPDATE nodes SET post_count = post_count + 1 WHERE id = ?', [$node->id]);
                        $db->execute("UPDATE nodes SET {$latest} WHERE id = ? AND last_thread_id = ?", [...$values, $node->id, $thread->id]);
                    } else {
                        $db->execute("UPDATE nodes SET post_count = post_count + 1, {$latest} WHERE id = ?", [...$values, $node->id]);
                    }
                    if ($node->countMessages) {
                        $db->execute('UPDATE users SET message_count = message_count + 1 WHERE id = ?', [$user->id]);
                    }
                }
            }
            $db->update('users', ['last_post_at' => $now], ['id' => $user->id]);

            $post = $this->posts->find($postId) ?? throw new \LogicException('Post vanished during creation.');
            if ($state === ContentState::Visible && $thread->state === ContentState::Visible) {
                $this->search->indexPost($post, $thread, PlainText::forSearch($formatted->html));
            }
            return $post;
        });

        $fresh = $this->threads->find($thread->id) ?? $thread;
        // Replying counts as reading only when the member had read the thread up to its last
        // post: replying from an earlier page leaves what others wrote since unread.
        if ($state === ContentState::Visible && $this->reads->threadReadTime($user, $thread) >= $thread->lastPostAt) {
            $this->reads->markThreadRead($user, $fresh, $now, 0);
        }
        if ($user->autoWatch && !$this->watches->isWatching($user->id, $thread->id)) {
            $this->watches->watch($user->id, $thread->id, $user->emailOnWatch);
        }
        if ($state === ContentState::Visible && $fresh->state === ContentState::Visible) {
            $this->app->defer(fn () => $this->notifier->postCreated($fresh, $post, $user->summary(), $formatted->mentionedUserIds, $formatted->quotedPostIds, $this->groupMentions->alertable($user, $formatted->mentionedGroupIds)));
            $this->app->defer(fn () => $this->webhooks->postCreated($fresh, $post));
        } elseif ($state === ContentState::Moderated) {
            $this->app->defer(fn () => $this->staffAlerts->contentHeld($fresh->nodeId, $fresh->title, $user->id, $user->username));
        }
        if ($this->events->hasListeners(PostCreated::class)) {
            $this->app->defer(function () use ($fresh, $post, $user): void {
                $this->events->dispatch(new PostCreated($fresh, $post, $user));
            });
        }
        $this->nodes->forget();
        return $post;
    }

    /**
     * @param int $revision the earlier version whose text this puts back, or 0
     * @param list<int> $removeFiles files of the post to delete with this edit
     */
    public function edit(Visitor $visitor, Post $post, Thread $thread, string $message, string $attachmentKey = '', ?string $title = null, int $revision = 0, array $removeFiles = []): Post
    {
        $user = $visitor->requireMember();
        if (!$this->policy->canEditPost($visitor, $post, $thread)) {
            throw new ForbiddenException();
        }
        $message = Str::clean($message);
        $files = $this->attachments->forContent('post', [$post->id])[$post->id] ?? [];
        $removed = array_values(array_filter($files, static fn (Attachment $file): bool => in_array($file->id, $removeFiles, true)));
        // The text no longer names files that go.
        $message = str_replace(array_map(static fn (Attachment $file): string => "[attach={$file->id}]", $removed), '', $message);
        $this->validateMessage($message);
        // An edit cannot be held back for approval, so filtered words are always refused.
        if (!$visitor->can(Permission::BypassModeration, $thread->nodeId) && ($word = $this->filter->match($message, $title ?? '')) !== null) {
            throw new ValidationException(['message' => Runtime::translator()->get('posting.filtered', ['word' => $word])]);
        }
        if ($title !== null) {
            $title = $this->validateTitle($title);
            if (!$post->isFirstPost($thread) || !$this->policy->canEditTitle($visitor, $thread)) {
                $title = null;
            }
        }

        $attachmentKey = $this->filesFor($visitor, $thread->nodeId, $attachmentKey);
        $added = $this->attachments->pending($attachmentKey, $user->id);
        $available = [...array_values(array_filter($files, static fn (Attachment $file): bool => !in_array($file, $removed, true))), ...$added];
        if ($this->events->hasListeners(PostSubmitting::class)) {
            $node = $this->nodes->find($thread->nodeId) ?? throw new \LogicException('The thread\'s forum is gone.');
            $this->screen(new PostSubmitting($visitor, $node, $thread, $post, $title ?? '', $message));
        }
        $formatted = $this->renderer->render($message, $available, groupMentions: true);
        $this->assertNoLinksSlippedIn($visitor, $user, $post, $thread, $formatted, $available);
        $now = $this->clock->timestamp();

        $this->changes->thread($thread);
        $this->changes->post($post, $thread);
        $this->db->transaction(function (Connection $db) use ($visitor, $post, $thread, $user, $message, $formatted, $now, $attachmentKey, $added, $removed, $title, $revision): void {
            if ($message !== $post->message) {
                $this->revisions->record($post);
            }
            // What moderators change in others' posts goes on record; members' own edits have the edit history.
            if ($user->id !== $post->userId && ($message !== $post->message || $added !== [] || $removed !== [])) {
                $this->log->record($visitor, $revision > 0 ? 'post_revert' : 'post_edit', 'post', $post->id, $thread->title, $post->userId, [
                    ...($revision > 0 ? ['revision' => $revision] : []),
                    ...($removed !== [] ? ['files' => implode(', ', array_map(static fn (Attachment $file): string => $file->filename, $removed))] : []),
                ]);
            }
            $db->execute(
                'UPDATE posts SET message = ?, message_html = ?, render_version = ?, edit_count = edit_count + 1,
                    last_edit_at = ?, last_edit_user_id = ? WHERE id = ?',
                [$message, $formatted->html, $this->renderer->version(), $now, $user->id, $post->id],
            );
            // Pending uploads belong to whoever is editing (author or moderator).
            $this->attachments->forget($removed);
            $this->attachToPost($attachmentKey, $user, $post->id);
            if ($removed !== []) {
                $db->update('posts', ['attach_count' => $this->attachments->countFor('post', $post->id)], ['id' => $post->id]);
            }

            if ($title !== null && $title !== $thread->title) {
                $db->update('threads', ['title' => $title], ['id' => $thread->id]);
                $db->execute('UPDATE nodes SET last_thread_title = ? WHERE last_thread_id = ?', [$title, $thread->id]);
                if ($user->id !== $thread->userId) {
                    $this->threadEvents->record($thread->id, 'rename', $user->id, ['old' => $thread->title, 'new' => $title]);
                    $this->log->record($visitor, 'thread_rename', 'thread', $thread->id, $title, $thread->userId, ['old' => $thread->title]);
                }
            }
            $freshThread = $this->threads->find($thread->id) ?? $thread;
            $freshPost = $this->posts->find($post->id) ?? $post;
            if ($freshPost->state === ContentState::Visible && $freshThread->state === ContentState::Visible) {
                $this->search->indexPost($freshPost, $freshThread, PlainText::forSearch($formatted->html));
                if ($title !== null) {
                    $this->search->updateThread($freshThread);
                }
            }
        });

        $this->attachments->discard($removed);

        $edited = $this->posts->findWithAuthor($post->id) ?? $post;
        // Members and groups the edit mentions for the first time hear of it, as if mentioned from the start.
        $current = $this->threads->find($thread->id) ?? $thread;
        if ($edited->state === ContentState::Visible && $current->state === ContentState::Visible) {
            $before = $this->renderer->render($post->message, $available, groupMentions: true);
            $newMembers = array_values(array_diff($formatted->mentionedUserIds, $before->mentionedUserIds));
            $newGroups = array_values(array_diff($formatted->mentionedGroupIds, $before->mentionedGroupIds));
            if ($newMembers !== [] || $newGroups !== []) {
                $groups = $newGroups === [] ? [] : $this->groupMentions->alertable($user, $newGroups);
                $this->app->defer(fn () => $this->notifier->mentionsAdded($current, $edited, $user->summary(), $newMembers, $groups));
            }
        }
        if ($this->events->hasListeners(PostEdited::class)) {
            $previous = $post->message;
            $this->app->defer(function () use ($thread, $edited, $user, $previous): void {
                $this->events->dispatch(new PostEdited($this->threads->find($thread->id) ?? $thread, $edited, $user, $previous));
            });
        }
        return $edited;
    }

    /**
     * Lets extensions refuse a new or edited post, or hold a new one back for
     * approval (PostSubmitting); what the visitor may post without approval
     * is never held back.
     *
     * @return string|null why a new post is held for approval, or null when it is not
     */
    private function screen(PostSubmitting $event): ?string
    {
        if (!$this->events->hasListeners(PostSubmitting::class)) {
            return null;
        }
        $this->events->dispatch($event);
        if (($reason = $event->rejection()) !== null) {
            throw new ValidationException(['message' => $reason]);
        }
        return $event->isHeld() && !$event->visitor->can(Permission::BypassModeration, $event->node->id)
            ? HoldReason::Extension->with($event->holdReason())
            : null;
    }

    /**
     * Renders a preview without saving anything.
     *
     * @param int $postId the post being edited, whose files the text can show, or 0
     */
    public function preview(Visitor $visitor, string $message, string $attachmentKey = '', int $postId = 0): FormattedMessage
    {
        $user = $visitor->requireMember();
        $message = Str::clean($message);
        $this->validateMessage($message);
        $files = $this->attachments->pending($attachmentKey, $user->id);
        $post = $postId > 0 ? $this->posts->find($postId) : null;
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post !== null && $thread !== null && $this->policy->canEditPost($visitor, $post, $thread)) {
            $files = [...($this->attachments->forContent('post', [$post->id])[$post->id] ?? []), ...$files];
        }
        return $this->renderer->render($message, $files, groupMentions: true);
    }

    /**
     * The same for a guest who writes before signing up: without images from
     * elsewhere, which the board would otherwise fetch for anyone who asks.
     */
    public function previewEarly(string $message): FormattedMessage
    {
        $message = Str::clean($message);
        $this->validateMessage($message);
        return $this->renderer->render($message, allowImages: false);
    }

    /**
     * Takes a file out of a post, so its uploader gets the space back. The
     * post shows without the file from now on; its text stays as it was.
     */
    public function removeAttachment(Post $post, Attachment $attachment): void
    {
        if ($attachment->contentType !== 'post' || $attachment->contentId !== $post->id) {
            throw new \LogicException('The file is not in this post.');
        }
        $this->attachments->delete($attachment);
        $remaining = $this->attachments->forContent('post', [$post->id])[$post->id] ?? [];
        $html = $this->renderer->render($post->message, $remaining, groupMentions: true)->html;
        $this->db->update('posts', ['message_html' => $html, 'render_version' => $this->renderer->version(), 'attach_count' => count($remaining)], ['id' => $post->id]);
    }

    /** What the uploads wait under, or '' where the member may not attach files: their editor offers none there. */
    private function filesFor(Visitor $visitor, int $nodeId, string $attachmentKey): string
    {
        return $visitor->can(Permission::UploadAttachments, $nodeId) ? $attachmentKey : '';
    }

    private function attachToPost(string $attachmentKey, User $user, int $postId): void
    {
        if ($attachmentKey === '') {
            return;
        }
        $ids = $this->attachments->associate($attachmentKey, $user->id, 'post', $postId);
        $this->db->update('posts', ['attach_count' => count($ids)], ['id' => $postId]);
    }

    /**
     * Whether a filtered word holds a new message for approval: the reason,
     * with the word, or null. Where the board refuses such words instead, the
     * message is rejected right away.
     */
    private function filterHold(Visitor $visitor, int $nodeId, string ...$texts): ?string
    {
        if ($visitor->can(Permission::BypassModeration, $nodeId) || ($word = $this->filter->match(...$texts)) === null) {
            return null;
        }
        if ($this->filter->rejects()) {
            throw new ValidationException(['message' => Runtime::translator()->get('posting.filtered', ['word' => $word])]);
        }
        return HoldReason::Filter->with($word);
    }

    /**
     * Why the board holds a new thread or reply for approval, or null when it
     * appears at once. Of several reasons, the one that tells the moderator
     * most about this post: that everything waits in the forum comes last.
     */
    private function holdReason(Visitor $visitor, User $user, Node $node, int $links, bool $isThread): ?string
    {
        if ($visitor->can(Permission::BypassModeration, $node->id)) {
            return null;
        }
        $moderatedPosts = $this->settings->int(Setting::NewMemberModeratedPosts);
        return match (true) {
            // Warning points that reached a step holding the member's posts.
            $this->holds->isHeld($user) => HoldReason::Warning->with(),
            // Link-heavy posts from brand-new members are the classic spam signature.
            $user->messageCount < self::NEW_MEMBER_MESSAGES
                && $links > $this->settings->int(Setting::NewMemberMaxLinks) => HoldReason::Links->with($links),
            $moderatedPosts > 0 && $user->messageCount < $moderatedPosts => HoldReason::NewMember->with(),
            $isThread ? $node->moderateThreads : $node->moderateReplies => HoldReason::Forum->with(),
            default => null,
        };
    }

    /**
     * Changes what a thread says to the fields of its forum; false when
     * nothing was changed.
     *
     * @param array<int, mixed> $sent from ThreadFieldValues::sent()
     * @throws ValidationException for the fields that need a change
     */
    public function changeAnswers(Visitor $visitor, Thread $thread, array $sent): bool
    {
        $user = $visitor->requireMember();
        $node = $this->nodes->find($thread->nodeId);
        if ($node === null || !$this->policy->canEditTitle($visitor, $thread)) {
            throw new ForbiddenException();
        }
        $answers = $this->fields->check($node, $sent);
        $changes = $this->fields->changes($thread, $answers);
        if ($changes === []) {
            return false;
        }
        $opening = $this->posts->find($thread->firstPostId) ?? throw new \LogicException('The thread has no opening post.');
        $this->screenAnswers($visitor, $user, $node, $thread, $opening, $answers, $changes);

        // The first hour belongs to its author, as long as nobody answered; later, readers learn that it said something else.
        $told = $user->id !== $thread->userId || $thread->replyCount > 0 || $thread->createdAt < $this->clock->timestamp() - 3600;
        $this->changes->thread($thread, 'fields');
        $this->db->transaction(function () use ($visitor, $user, $thread, $changes, $told): void {
            $this->fields->apply($thread->id, $changes);
            if ($told) {
                $this->threadEvents->record($thread->id, 'details', $user->id, ['changes' => array_map(static fn (FieldChange $c): array => $c->toArray(), $changes)]);
            }
            if ($user->id !== $thread->userId) {
                $this->log->record($visitor, 'thread_fields', 'thread', $thread->id, $thread->title, $thread->userId, [
                    'fields' => implode(', ', array_map(fn (FieldChange $c): string => $this->translations->stored(Translatable::ThreadField, $c->field->id, 'title', $c->field->title), $changes)),
                ]);
            }
            $this->search->updateOpening($thread);
        });
        return true;
    }

    /**
     * What an edit of a post has to pass, for the answers: they cannot wait
     * for approval either.
     *
     * @param array<int, string|list<int>> $answers all of them
     * @param non-empty-list<FieldChange> $changes
     */
    private function screenAnswers(Visitor $visitor, User $user, Node $node, Thread $thread, Post $opening, array $answers, array $changes): void
    {
        $trusted = $visitor->can(Permission::BypassModeration, $node->id);
        $address = null;
        foreach ($changes as $change) {
            if (!is_string($change->to) || !$change->field->type->isFree()) {
                continue;
            }
            if (!$trusted && ($word = $this->filter->match($change->to)) !== null) {
                throw new ValidationException([$change->field->inputName() => Runtime::translator()->get('posting.filtered', ['word' => $word])]);
            }
            if ($change->field->type === FieldType::Url && $change->to !== '') {
                $address = $change->field;
            }
        }
        if ($this->events->hasListeners(PostSubmitting::class)) {
            $this->screen(new PostSubmitting($visitor, $node, $thread, $opening, '', $opening->message, $this->fields->typed($answers)));
        }
        if ($address !== null && !$trusted && $this->isNewAuthor($user, $opening, $thread)) {
            $links = $this->fields->links($answers);
            $files = $this->attachments->forContent('post', [$opening->id])[$opening->id] ?? [];
            if ($links > $this->fields->links($this->fields->answers($thread->id))
                && $links + $this->renderer->render($opening->message, $files, groupMentions: true)->linkCount > $this->settings->int(Setting::NewMemberMaxLinks)) {
                throw new ValidationException([$address->inputName() => Runtime::translator()->get('posting.links_by_editing')]);
            }
        }
    }

    /** Whether readers see a post of a member whose first posts are still looked at closely. */
    private function isNewAuthor(User $user, Post $post, Thread $thread): bool
    {
        return $post->userId === $user->id && $user->messageCount < self::NEW_MEMBER_MESSAGES
            && $post->state === ContentState::Visible && $thread->state === ContentState::Visible;
    }

    /**
     * A new member's post with many links waits for approval, but an edit
     * cannot wait: so a visible post of theirs cannot gain links to other
     * sites beyond the limit by being edited. Addresses the thread answers
     * its forum's fields with count too.
     *
     * @param list<Attachment> $available
     */
    private function assertNoLinksSlippedIn(Visitor $visitor, User $user, Post $post, Thread $thread, FormattedMessage $formatted, array $available): void
    {
        if (!$this->isNewAuthor($user, $post, $thread) || $visitor->can(Permission::BypassModeration, $thread->nodeId)) {
            return;
        }
        $answered = $post->isFirstPost($thread) ? $this->fields->links($this->fields->answers($thread->id)) : 0;
        if ($formatted->linkCount + $answered <= $this->settings->int(Setting::NewMemberMaxLinks)) {
            return;
        }
        if ($formatted->linkCount > $this->renderer->render($post->message, $available, groupMentions: true)->linkCount) {
            throw new ValidationException(['message' => Runtime::translator()->get('posting.links_by_editing')]);
        }
    }

    private function validateTitle(string $title): string
    {
        $title = Str::squish(Str::clean($title, multiline: false));
        $length = Str::length($title);
        if ($length < 3) {
            throw new ValidationException(['title' => Runtime::translator()->get('validation.min_length', ['min' => 3])]);
        }
        if ($length > 150) {
            throw new ValidationException(['title' => Runtime::translator()->get('validation.max_length', ['max' => 150])]);
        }
        return $title;
    }

    private function validateMessage(string $message): void
    {
        $length = Str::length(mb_trim($message));
        if ($length === 0) {
            throw new ValidationException(['message' => Runtime::translator()->get('validation.required')]);
        }
        $max = $this->settings->int(Setting::MaxMessageLength);
        if ($length > $max) {
            throw new ValidationException(['message' => Runtime::translator()->get('validation.max_length', ['max' => $max])]);
        }
    }
}
