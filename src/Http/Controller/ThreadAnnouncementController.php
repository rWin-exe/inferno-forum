<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\Announcements;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Support\LocalTime;
use Inferno\Validation\Field;
use Inferno\View\Runtime;

use function Inferno\View\thread_crumbs;

/**
 * Announcing a thread in other forums than its own, or in all of them, for
 * a time: for those who may pin threads in its forum and in every forum it
 * is announced in (in all forums: in every forum they can see).
 */
final class ThreadAnnouncementController extends Controller
{
    public function __construct(
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly Announcements $announcements,
        private readonly ModerationLog $log,
        private readonly Clock $clock,
    ) {
    }

    #[Get('/threads/{id:int}/announce', name: 'thread.announce', middleware: [RequireMember::class])]
    public function form(Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        $current = $this->announcements->of($thread->id);
        $forums = $this->forums($visitor, $thread);
        return $this->render('thread/announce', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'current' => $current,
            'forums' => $forums,
            'canAnnounceEverywhere' => $this->mayAnnounceEverywhere($visitor),
            'startsAt' => $current !== null ? LocalTime::field($current['starts_at']) : LocalTime::field($this->clock->timestamp()),
            'endsAt' => $current !== null && $current['ends_at'] > 0 ? LocalTime::field($current['ends_at']) : '',
            'timezone' => Runtime::timezone()->getName(),
        ]);
    }

    #[Post('/threads/{id:int}/announce', middleware: [RequireMember::class])]
    public function save(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $input = $this->validate($request, [
            'scope' => Field::choice(['forums', 'all'])->required(),
            'forums' => Field::intList(),
            'starts_at' => Field::text()->max(20),
            'ends_at' => Field::text()->max(20),
        ]);
        $forums = $this->forums($visitor, $thread);
        $all = $input->string('scope') === 'all';
        if ($all && !$this->mayAnnounceEverywhere($visitor)) {
            throw new ForbiddenException();
        }
        $allowed = array_map(static fn (array $entry): int => $entry['node']->id, array_filter($forums, static fn (array $entry): bool => $entry['allowed']));
        $chosen = array_values(array_unique($input->ints('forums')));
        $errors = [];
        if (!$all && ($chosen === [] || array_diff($chosen, $allowed) !== [])) {
            $errors['forums'] = $this->t('announcements.choose_forums');
        }
        $startsAt = $input->string('starts_at') === '' ? $this->clock->timestamp() : LocalTime::parse($input->string('starts_at'));
        $endsAt = $input->string('ends_at') === '' ? 0 : LocalTime::parse($input->string('ends_at'));
        if ($startsAt === null) {
            $errors['starts_at'] = $this->t('validation.invalid');
        }
        if ($endsAt === null || ($endsAt > 0 && $endsAt <= max($startsAt ?? 0, $this->clock->timestamp()))) {
            $errors['ends_at'] = $this->t('announcements.end_after_start');
        }
        if ($errors !== [] || $startsAt === null || $endsAt === null) {
            throw new ValidationException($errors);
        }
        $this->announcements->save($thread->id, $all, $chosen, $startsAt, $endsAt);
        $this->log->record($visitor, 'thread_announce', 'thread', $thread->id, $thread->title, $thread->userId, [
            'forums' => $all ? 'all' : implode(',', $chosen),
            'until' => $endsAt,
        ]);
        $this->flash($this->t('announcements.saved'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    #[Post('/threads/{id:int}/announce/end', name: 'thread.announce.end', middleware: [RequireMember::class])]
    public function end(Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        if ($this->announcements->end($thread->id)) {
            $this->log->record($visitor, 'thread_announce_end', 'thread', $thread->id, $thread->title, $thread->userId);
        }
        $this->flash($this->t('announcements.ended'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    /**
     * @return array{0: Thread, 1: Node}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($thread === null || $node === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        if (!$visitor->can(Permission::ModStickThreads, $node->id) || !$thread->isVisible()) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }

    /**
     * The forums the visitor can see, other than the thread's own, and
     * whether they may pin threads there.
     *
     * @return list<array{node: Node, depth: int, allowed: bool}>
     */
    private function forums(Visitor $visitor, Thread $thread): array
    {
        return array_map(
            static fn (array $entry): array => $entry + ['allowed' => $entry['node']->type === NodeType::Forum && $visitor->can(Permission::ModStickThreads, $entry['node']->id)],
            array_values(array_filter(
                $this->nodes->tree()->visibleTo($visitor->permissions)->flatten(),
                static fn (array $entry): bool => $entry['node']->id !== $thread->nodeId && $entry['node']->type !== NodeType::Link,
            )),
        );
    }

    /**
     * All forums, also those made later: only for who may pin threads in
     * every forum there is now, also in those they cannot see.
     */
    private function mayAnnounceEverywhere(Visitor $visitor): bool
    {
        return array_all(
            $this->nodes->tree()->flatten(),
            static fn (array $entry): bool => $entry['node']->type !== NodeType::Forum || $visitor->can(Permission::ModStickThreads, $entry['node']->id),
        );
    }
}
