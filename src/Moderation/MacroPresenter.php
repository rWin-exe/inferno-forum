<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Forum\NodeRepository;
use Inferno\Forum\PrefixRepository;
use Inferno\View\Runtime;

/** What a macro does and where it is offered, in words for people. */
final readonly class MacroPresenter
{
    public function __construct(
        private NodeRepository $nodes,
        private PrefixRepository $prefixes,
    ) {
    }

    /**
     * Its steps in the order they run.
     *
     * @return list<string>
     */
    public function steps(MacroSteps $steps): array
    {
        $t = Runtime::translator();
        $lines = [];
        if ($steps->moveTo > 0) {
            $lines[] = $t->get('macros.does_move', ['forum' => $this->nodes->find($steps->moveTo)->title ?? '#' . $steps->moveTo]);
        }
        if ($steps->prefixId !== null) {
            $lines[] = $steps->prefixId === 0
                ? $t->get('macros.does_prefix_remove')
                : $t->get('macros.does_prefix', ['prefix' => $this->prefixes->find($steps->prefixId)->title ?? '#' . $steps->prefixId]);
        }
        if ($steps->tags !== []) {
            $lines[] = $t->get('macros.does_tags', ['tags' => implode(', ', $steps->tags)]);
        }
        if ($steps->sticky !== null) {
            $lines[] = $t->get($steps->sticky ? 'macros.does_stick' : 'macros.does_unstick');
        }
        if ($steps->sunk !== null) {
            $lines[] = $t->get($steps->sunk ? 'macros.does_sink' : 'macros.does_unsink');
        }
        if ($steps->status !== null) {
            $lines[] = $t->get('macros.does_status', ['status' => $t->get('suggestions.status_' . $steps->status->value)]);
        }
        if ($steps->reply !== '') {
            $lines[] = $t->get('macros.does_reply');
        }
        if ($steps->locked !== null) {
            $lines[] = $t->get($steps->locked ? 'macros.does_lock' : 'macros.does_unlock');
        }
        return $lines;
    }

    /**
     * The forums it is offered in, by title.
     *
     * @return list<string>
     */
    public function forums(Macro $macro): array
    {
        if ($macro->nodeIds === []) {
            return [Runtime::translator()->get('macros.all_forums')];
        }
        return array_map(fn (int $id): string => $this->nodes->find($id)->title ?? '#' . $id, $macro->nodeIds);
    }
}
