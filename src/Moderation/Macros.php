<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PostingService;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\Tag;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\HttpException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\View\Runtime;

/**
 * Moderation macros: the administrators' list of them, and running one on
 * a thread with the rights of whoever runs it. Each step goes through the
 * same checks as when it is done by hand; if one is not allowed or fails,
 * nothing of the macro happens to that thread, and the reason is reported.
 * Every step is logged as done by hand, and the run itself once more.
 */
final readonly class Macros
{
    public const int MAX_THREADS = 100;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private NodeRepository $nodes,
        private ThreadRepository $threads,
        private ForumPolicy $policy,
        private ModerationService $moderation,
        private TagService $tags,
        private SuggestionService $suggestions,
        private PostingService $posting,
        private ModerationLog $log,
    ) {
    }

    /**
     * @return list<Macro> in their order
     */
    public function all(): array
    {
        return array_map(Macro::fromRow(...), $this->db->select('SELECT * FROM mod_macros ORDER BY display_order, title, id'));
    }

    public function find(int $id): ?Macro
    {
        $row = $this->db->first('SELECT * FROM mod_macros WHERE id = ?', [$id]);
        return $row === null ? null : Macro::fromRow($row);
    }

    /**
     * The macros a moderator may run in this forum: those offered there,
     * for someone who moderates it.
     *
     * @return list<Macro>
     */
    public function offeredTo(Visitor $visitor, int $nodeId): array
    {
        if (!$this->policy->canModerate($visitor, $nodeId)) {
            return [];
        }
        return array_values(array_filter($this->all(), static fn (Macro $macro): bool => $macro->isOfferedIn($nodeId)));
    }

    /**
     * @param list<int> $nodeIds
     */
    public function save(?int $id, string $title, string $description, array $nodeIds, MacroSteps $steps, int $displayOrder): int
    {
        $values = [
            'title' => $title,
            'description' => $description,
            'node_ids' => $nodeIds === [] ? null : json_encode(array_values(array_unique($nodeIds)), JSON_THROW_ON_ERROR),
            'steps' => $steps->toJson(),
            'display_order' => $displayOrder,
            'updated_at' => $this->clock->timestamp(),
        ];
        if ($id === null) {
            return $this->db->insert('mod_macros', [...$values, 'created_at' => $this->clock->timestamp()]);
        }
        $this->db->update('mod_macros', $values, ['id' => $id]);
        return $id;
    }

    public function delete(int $id): void
    {
        $this->db->delete('mod_macros', ['id' => $id]);
    }

    /**
     * Runs the macro on one thread: all of it, or none of it.
     *
     * @return string|null why nothing happened, or null when it ran
     */
    public function run(Visitor $visitor, Macro $macro, Thread $thread): ?string
    {
        if (!$this->policy->canViewThread($visitor, $thread) || !$macro->isOfferedIn($thread->nodeId) || !$this->policy->canModerate($visitor, $thread->nodeId)) {
            return Runtime::translator()->get('macros.not_offered');
        }
        try {
            $this->db->transaction(function () use ($visitor, $macro, $thread): void {
                $this->apply($visitor, $macro, $thread);
            });
        } catch (MacroStepFailed $failed) {
            return $failed->getMessage();
        }
        return null;
    }

    /**
     * Runs the macro on several threads, each on its own.
     *
     * @param list<int> $threadIds
     * @return array{done: int, skipped: list<array{title: string, reason: string}>}
     */
    public function runMany(Visitor $visitor, Macro $macro, array $threadIds): array
    {
        $result = ['done' => 0, 'skipped' => []];
        foreach (array_slice(array_values(array_unique($threadIds)), 0, self::MAX_THREADS) as $id) {
            $thread = $this->threads->find($id);
            if ($thread === null || !$this->policy->canViewThread($visitor, $thread)) {
                continue;
            }
            $reason = $this->run($visitor, $macro, $thread);
            if ($reason === null) {
                $result['done']++;
            } else {
                $result['skipped'][] = ['title' => $thread->title, 'reason' => $reason];
            }
        }
        return $result;
    }

    private function apply(Visitor $visitor, Macro $macro, Thread $thread): void
    {
        $steps = $macro->steps;
        if ($steps->moveTo > 0 && $steps->moveTo !== $thread->nodeId) {
            $thread = $this->step('move', $thread, function (Thread $thread) use ($visitor, $steps): void {
                $target = $this->nodes->find($steps->moveTo);
                if ($target === null || $target->type !== NodeType::Forum || !$this->policy->canViewNode($visitor, $target)) {
                    throw new ForbiddenException(Runtime::translator()->get('macros.error_move'));
                }
                $this->moderation->move($visitor, $thread, $target);
            });
        }
        if ($steps->prefixId !== null && $steps->prefixId !== $thread->prefixId) {
            $thread = $this->step('prefix', $thread, function (Thread $thread) use ($visitor, $steps): void {
                $this->moderation->rename($visitor, $thread, $thread->title, $steps->prefixId);
            });
        }
        if ($steps->tags !== []) {
            $thread = $this->step('tags', $thread, function (Thread $thread) use ($visitor, $steps): void {
                $current = array_map(static fn (Tag $tag): string => $tag->name, $this->tags->forThread($thread->id));
                $names = $this->tags->parse(implode(',', [...$current, ...$steps->tags]));
                if (count($names) !== count($current)) {
                    $this->tags->setThreadTags($visitor, $thread, $names);
                }
            });
        }
        if ($steps->sticky !== null && $steps->sticky !== $thread->isSticky) {
            $thread = $this->step($steps->sticky ? 'stick' : 'unstick', $thread, function (Thread $thread) use ($visitor, $steps): void {
                $this->moderation->setSticky($visitor, $thread, $steps->sticky === true);
            });
        }
        if ($steps->sunk !== null && $steps->sunk !== $thread->isSunk) {
            $thread = $this->step($steps->sunk ? 'sink' : 'unsink', $thread, function (Thread $thread) use ($visitor, $steps): void {
                $this->moderation->setSunk($visitor, $thread, $steps->sunk === true);
            });
        }
        if ($steps->status !== null && (!$thread->isSuggestion() || $steps->status !== $thread->suggestionStatus)) {
            $thread = $this->step('status', $thread, function (Thread $thread) use ($visitor, $steps): void {
                if (!$thread->isSuggestion()) {
                    throw new ForbiddenException(Runtime::translator()->get('macros.error_status'));
                }
                $this->suggestions->setStatus($visitor, $thread, $steps->status ?? $thread->suggestionStatus);
            });
        }
        if ($steps->reply !== '') {
            $thread = $this->step('reply', $thread, function (Thread $thread) use ($visitor, $steps): void {
                $node = $this->nodes->find($thread->nodeId) ?? throw new ForbiddenException();
                $this->posting->reply($visitor, $thread, $node, Placeholders::fill($steps->reply, $visitor, $thread, $node));
            });
        }
        if ($steps->locked !== null && $steps->locked !== $thread->isLocked) {
            $thread = $this->step($steps->locked ? 'lock' : 'unlock', $thread, function (Thread $thread) use ($visitor, $steps): void {
                $this->moderation->setLocked($visitor, $thread, $steps->locked === true);
            });
        }
        $this->log->record($visitor, 'thread_macro', 'thread', $thread->id, $thread->title, $thread->userId, ['macro' => $macro->title]);
    }

    /**
     * One step, as done by hand; a refusal names the step.
     *
     * @param \Closure(Thread): void $work
     * @return Thread the thread as the step left it
     */
    private function step(string $name, Thread $thread, \Closure $work): Thread
    {
        $translator = Runtime::translator();
        try {
            $work($thread);
        } catch (ValidationException $e) {
            $reason = array_values($e->errors)[0] ?? $translator->get('validation.invalid');
        } catch (HttpException $e) {
            $reason = $e->phrase !== null ? $translator->get($e->phrase, $e->phraseArgs) : $e->getMessage();
        }
        if (isset($reason)) {
            throw new MacroStepFailed($translator->get('macros.step_failed', ['step' => $translator->get('macros.failed_' . $name), 'reason' => $reason]));
        }
        return $this->threads->find($thread->id) ?? throw new MacroStepFailed($translator->get('macros.not_offered'));
    }
}
