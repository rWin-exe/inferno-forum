<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Poll\PollInput;
use Inferno\Poll\PollResults;
use Inferno\Support\Value;
use Inferno\User\UserSummary;

/**
 * A thread written now and published later, with everything the new-thread
 * form took: it becomes a thread of its author's when its time comes.
 */
final readonly class ScheduledThread
{
    /** Why the last attempt to publish it failed. */
    public const array FAILURES = ['author', 'forum', 'permission', 'invalid', 'error'];

    /**
     * @param list<string> $tags tag names
     * @param array<int, string|list<int>> $answers what it says to the forum's fields, by field
     */
    public function __construct(
        public int $id,
        public int $nodeId,
        public int $userId,
        public string $title,
        public string $message,
        /** Uploads wait under this key until the thread is published. */
        public string $attachmentKey,
        public int $prefixId,
        public ThreadType $type,
        public array $tags,
        public ?PollInput $poll,
        public int $replyToPostId,
        public string $ip,
        public int $publishAt,
        /** One of FAILURES, or empty while it waits for its time. */
        public string $failure,
        public int $failedAt,
        public int $createdAt,
        public int $updatedAt,
        /** Null when the account no longer exists. */
        public ?UserSummary $author = null,
        /** The forum's title; empty when the forum no longer exists. */
        public string $forumTitle = '',
        public array $answers = [],
    ) {
    }

    public function hasFailed(): bool
    {
        return $this->failedAt > 0;
    }

    /**
     * @param array<string, scalar|null> $row scheduled_threads columns, the forum's title as forum_title, the author as author_*
     */
    public static function fromRow(array $row): self
    {
        $author = UserSummary::fromRow($row, 'author_');
        $tags = json_decode((string) ($row['tags'] ?? ''), true);
        return new self(
            id: (int) $row['id'],
            nodeId: (int) $row['node_id'],
            userId: (int) $row['user_id'],
            title: (string) $row['title'],
            message: (string) $row['message'],
            attachmentKey: (string) $row['attachment_key'],
            prefixId: (int) $row['prefix_id'],
            type: ThreadType::tryFrom((string) $row['thread_type']) ?? ThreadType::Discussion,
            tags: is_array($tags) ? array_values(array_filter($tags, is_string(...))) : [],
            poll: self::pollFromJson((string) ($row['poll'] ?? '')),
            replyToPostId: (int) $row['reply_to_post_id'],
            ip: (string) $row['ip'],
            publishAt: (int) $row['publish_at'],
            failure: (string) $row['failure'],
            failedAt: (int) $row['failed_at'],
            createdAt: (int) $row['created_at'],
            updatedAt: (int) $row['updated_at'],
            author: $author->id > 0 && $author->username !== '' ? $author : null,
            forumTitle: (string) ($row['forum_title'] ?? ''),
            answers: ThreadFieldValues::fromJson((string) ($row['field_values'] ?? '')),
        );
    }

    /** A new poll as it is kept until the thread is published. */
    public static function pollToJson(?PollInput $poll): ?string
    {
        if ($poll === null) {
            return null;
        }
        return json_encode([
            'question' => $poll->question,
            'options' => $poll->newOptions,
            'max_choices' => $poll->maxChoices,
            'change_vote' => $poll->changeVote,
            'results' => $poll->results->value,
            'close_days' => $poll->closeInDays ?? 0,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function pollFromJson(string $json): ?PollInput
    {
        $data = $json !== '' ? json_decode($json, true) : null;
        if (!is_array($data) || !is_array($data['options'] ?? null)) {
            return null;
        }
        return new PollInput(
            question: Value::string($data['question'] ?? ''),
            newOptions: Value::strings($data['options']),
            existingOptions: [],
            maxChoices: Value::int($data['max_choices'] ?? 1, 1),
            changeVote: Value::bool($data['change_vote'] ?? false),
            results: PollResults::tryFrom(Value::string($data['results'] ?? '')) ?? PollResults::Always,
            closeInDays: Value::int($data['close_days'] ?? 0),
        );
    }

    /**
     * The poll as the poll fields of a form show it.
     *
     * @return array<string, string|list<string>>
     */
    public function pollFields(): array
    {
        if ($this->poll === null) {
            return [];
        }
        return [
            'poll_question' => $this->poll->question,
            'poll_options' => $this->poll->newOptions,
            'poll_multiple' => $this->poll->maxChoices !== 1 ? '1' : '',
            'poll_max_choices' => $this->poll->maxChoices > 1 ? (string) $this->poll->maxChoices : '',
            'poll_change_vote' => $this->poll->changeVote ? '1' : '',
            'poll_results' => $this->poll->results->value,
            'poll_close_days' => ($this->poll->closeInDays ?? 0) > 0 ? (string) $this->poll->closeInDays : '',
        ];
    }
}
