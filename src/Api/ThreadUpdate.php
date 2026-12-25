<?php

declare(strict_types=1);

namespace Inferno\Api;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PostingService;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\Tag;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Moderation\ModerationService;
use Inferno\Permission\Permission;
use Inferno\Support\Value;
use Inferno\Validation\Field;
use Inferno\Validation\Validator;
use Inferno\View\Runtime;

/**
 * Changes to a thread sent in one API request: all of them are made, or none.
 * Each goes through the same service as on the website, which checks the
 * member's rights, logs the change and tells whoever is told there.
 */
final readonly class ThreadUpdate
{
    /** What the author of a thread changes with the "write" scope. */
    private const array CONTENT = ['title', 'prefix_id', 'tags'];

    private const array FLAGS = ['is_sticky', 'is_sunk', 'is_locked'];

    public function __construct(
        private Connection $db,
        private NodeRepository $nodes,
        private ThreadRepository $threads,
        private PrefixRepository $prefixes,
        private TagService $tags,
        private ThreadFieldValues $fields,
        private PostingService $posting,
        private SuggestionService $suggestions,
        private ModerationService $moderation,
    ) {
    }

    /**
     * Whether the request changes only what a thread says, not where it is
     * or how it is treated.
     *
     * @param array<array-key, mixed> $body
     */
    public static function onlyContent(array $body): bool
    {
        return array_all(
            array_keys($body),
            static fn (int|string $name): bool => in_array($name, self::CONTENT, true) || str_starts_with((string) $name, 'field_'),
        );
    }

    /**
     * @param array<array-key, mixed> $body what the request sent; what it does not name stays as it is
     * @return Thread the thread as it is now
     * @throws ValidationException
     */
    public function apply(Visitor $visitor, Thread $thread, array $body): Thread
    {
        $input = Validator::validate($body, [
            'title' => Field::text()->min(3)->max(150)->required(array_key_exists('title', $body)),
            'prefix_id' => Field::int()->min(0)->required(array_key_exists('prefix_id', $body)),
            'forum_id' => Field::int()->min(1)->required(array_key_exists('forum_id', $body)),
            'suggestion_status' => Field::choice(array_column(SuggestionStatus::cases(), 'value'))->required(array_key_exists('suggestion_status', $body)),
            'suggestion_note' => Field::textarea()->max(SuggestionService::NOTE_MAX),
            'duplicate_of' => Field::int()->min(1),
        ]);
        $flags = self::flags($body);
        $node = $this->nodes->find($thread->nodeId) ?? throw new NotFoundException();
        $target = array_key_exists('forum_id', $body) ? $this->target($visitor, $input->int('forum_id')) : $node;
        $sent = $this->fields->sent($target, $body);
        if (array_intersect(array_keys($body), [...self::CONTENT, ...self::FLAGS, 'forum_id', 'suggestion_status']) === [] && $sent === []) {
            // Most likely a misspelt name: say so rather than report success.
            throw new ValidationException(['thread' => Runtime::translator()->get('api.nothing_to_change')]);
        }

        // Whatever can be refused without changing anything is refused first.
        $tags = array_key_exists('tags', $body) ? $this->tags->parse(self::tags($body['tags'])) : null;
        if ($sent !== []) {
            // Fields that are not named keep their answers.
            $sent += $this->fields->answers($thread->id);
            $this->fields->check($target, $sent);
        }

        $this->db->transaction(function () use ($visitor, $thread, $body, $input, $flags, $target, $sent, $tags): void {
            if ($target->id !== $thread->nodeId) {
                $this->moderation->move($visitor, $thread, $target);
                $thread = $this->fresh($thread);
            }
            if (array_key_exists('title', $body) || array_key_exists('prefix_id', $body)) {
                $prefixId = array_key_exists('prefix_id', $body) ? $input->int('prefix_id') : null;
                $this->checkPrefix($thread, $target, $prefixId);
                $this->moderation->rename($visitor, $thread, array_key_exists('title', $body) ? $input->string('title') : $thread->title, $prefixId);
            }
            if ($tags !== null) {
                $this->tags->setThreadTags($visitor, $thread, $tags);
            }
            if ($sent !== []) {
                $this->posting->changeAnswers($visitor, $this->fresh($thread), $sent);
            }
            if (array_key_exists('suggestion_status', $body)) {
                $this->setStatus($visitor, $this->fresh($thread), $input->string('suggestion_status'), $input->string('suggestion_note'), $input->int('duplicate_of'));
            }
            foreach ($flags as $flag => $on) {
                $thread = $this->fresh($thread);
                match (true) {
                    $flag === 'is_sticky' && $on !== $thread->isSticky => $this->moderation->setSticky($visitor, $thread, $on),
                    $flag === 'is_sunk' && $on !== $thread->isSunk => $this->moderation->setSunk($visitor, $thread, $on),
                    // Last, as a locked thread takes no more changes from its author.
                    $flag === 'is_locked' && $on !== $thread->isLocked => $this->moderation->setLocked($visitor, $thread, $on),
                    default => null,
                };
            }
        });
        return $this->fresh($thread);
    }

    /**
     * @param array<array-key, mixed> $body
     * @return array<string, bool> in the order they are applied
     */
    private static function flags(array $body): array
    {
        $flags = [];
        $errors = [];
        foreach (self::FLAGS as $flag) {
            if (array_key_exists($flag, $body)) {
                $on = is_scalar($body[$flag]) ? filter_var($body[$flag], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null;
                if ($on === null) {
                    $errors[$flag] = Runtime::translator()->get('api.true_or_false');
                } else {
                    $flags[$flag] = $on;
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $flags;
    }

    /** Tags as a text with commas, or as a list. */
    private static function tags(mixed $sent): string
    {
        return is_array($sent) ? implode(',', array_map(static fn (string $tag): string => str_replace(',', ' ', $tag), Value::strings($sent))) : Value::string($sent);
    }

    private function target(Visitor $visitor, int $id): Node
    {
        $target = $this->nodes->find($id);
        if ($target === null || $target->type !== NodeType::Forum || !$visitor->can(Permission::ViewNode, $target->id)) {
            throw new ValidationException(['forum_id' => Runtime::translator()->get('api.forum_unknown')]);
        }
        return $target;
    }

    private function checkPrefix(Thread $thread, Node $node, ?int $prefixId): void
    {
        if ($prefixId === null || $prefixId === $thread->prefixId) {
            return;
        }
        $offered = $prefixId === 0
            ? !$node->requirePrefix || $this->prefixes->forNode($node->id) === []
            : $this->prefixes->isAvailable($prefixId, $node->id);
        if (!$offered) {
            throw new ValidationException(['prefix_id' => Runtime::translator()->get($prefixId === 0 ? 'api.prefix_required' : 'api.prefix_not_offered')]);
        }
    }

    private function setStatus(Visitor $visitor, Thread $thread, string $status, string $note, int $duplicateOf): void
    {
        if (!$thread->isSuggestion()) {
            throw new ValidationException(['suggestion_status' => Runtime::translator()->get('api.not_a_suggestion')]);
        }
        $original = $duplicateOf > 0 ? $this->threads->find($duplicateOf) : null;
        try {
            $this->suggestions->setStatus($visitor, $thread, SuggestionStatus::from($status), $note, $original);
        } catch (ValidationException $e) {
            // Named as the request names them, not as the form on the website does.
            $names = ['original' => 'duplicate_of', 'note' => 'suggestion_note'];
            throw new ValidationException(array_combine(array_map(static fn (string $field): string => $names[$field] ?? $field, array_keys($e->errors)), $e->errors));
        }
    }

    private function fresh(Thread $thread): Thread
    {
        return $this->threads->find($thread->id) ?? throw new NotFoundException();
    }
}
