<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Attachment\EditorFiles;
use Inferno\Attachment\FileList;
use Inferno\Auth\Visitor;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\ScheduledThread;
use Inferno\Forum\ScheduledThreads;
use Inferno\Forum\TagService;
use Inferno\Forum\ThreadType;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Poll\PollForm;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\LocalTime;
use Inferno\Validation\Field;
use Inferno\View\Runtime;

/**
 * Threads written now and published later: the list of those a member
 * scheduled (and, for whoever may edit any post in a forum, those scheduled
 * for it), with changing, publishing at once and deleting.
 */
#[RouteGroup(prefix: '/scheduled-threads', name: 'scheduled', middleware: [RequireMember::class])]
final class ScheduledThreadController extends Controller
{
    private const int PER_PAGE = 50;

    public function __construct(
        private readonly ScheduledThreads $scheduled,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly PrefixRepository $prefixes,
        private readonly ThreadFieldRepository $fields,
        private readonly ThreadFieldValues $fieldValues,
        private readonly TagService $tags,
        private readonly Settings $settings,
        private readonly EditorFiles $editorFiles,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $forum = $this->forum($visitor, $request->int('forum'));
        $nodeId = $forum->id ?? 0;
        $page = $request->page();
        $entries = $this->scheduled->forVisitor($visitor, $nodeId, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        // Whatever is due is published before the list is shown.
        if ($this->scheduled->catchUpAmong($entries)) {
            $entries = $this->scheduled->forVisitor($visitor, $nodeId, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        }
        $total = $this->scheduled->countForVisitor($visitor, $nodeId);

        return $this->render('scheduled/index', [
            'entries' => $entries,
            'forum' => $forum,
            'crumbs' => $forum !== null ? $this->crumbs($forum) : [],
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'perMember' => ScheduledThreads::PER_MEMBER,
        ]);
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function edit(Request $request, Visitor $visitor, int $id): Response
    {
        $scheduled = $this->load($visitor, $id);
        [$node, $author] = $this->target($scheduled);
        if ($node === null || $author === null) {
            $this->flash($this->t($author === null ? 'scheduled.error_author' : 'scheduled.failure_forum'), 'error');
            return $this->redirectTo('scheduled', [], $this->filter($request));
        }
        // The form starts with the thread as it was scheduled; after an error, with what was sent.
        if (Runtime::oldInput('title') === null) {
            Runtime::setOldInput([
                'title' => $scheduled->title,
                'message' => $scheduled->message,
                'prefix_id' => (string) $scheduled->prefixId,
                'thread_type' => $scheduled->type->value,
                'tags' => implode(', ', $scheduled->tags),
                'publish_at' => LocalTime::field($scheduled->publishAt),
                ...$scheduled->pollFields(),
                ...ThreadFieldValues::toInput($scheduled->answers),
            ]);
        }
        return $this->render('scheduled/edit', [
            'scheduled' => $scheduled,
            'node' => $node,
            'crumbs' => $this->crumbs($node),
            'forumFilter' => $this->filter($request)['forum'] ?? 0,
            'prefixes' => $this->prefixes->forNode($node->id),
            'fields' => $this->fields->forNode($node->id),
            // What the author may add, as the thread is published with their rights.
            'canTag' => $this->policy->canTag($author, $node) || $scheduled->tags !== [],
            'maxTags' => $this->settings->int(Setting::MaxTagsPerThread),
            'canCreatePoll' => $this->policy->canCreatePoll($author, $node) || $scheduled->poll !== null,
            // Uploads wait under the author's key: only the author adds files.
            'files' => $scheduled->userId === $visitor->id && $author->can(Permission::UploadAttachments, $node->id) ? $this->editorFiles->under($scheduled->attachmentKey, $visitor->id) : new FileList(),
            'schedule' => ThreadController::scheduleField(),
        ]);
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $scheduled = $this->load($visitor, $id);
        [$node, $author] = $this->target($scheduled);
        if ($node === null || $author === null) {
            $this->flash($this->t($author === null ? 'scheduled.error_author' : 'scheduled.failure_forum'), 'error');
            return $this->redirectTo('scheduled', [], $this->filter($request));
        }
        $errors = [];
        $input = null;
        try {
            $input = $this->validate($request, [
                'title' => Field::text()->required()->min(3)->max(150),
                'message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength)),
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors;
        }
        $poll = null;
        if ($this->policy->canCreatePoll($author, $node) || $scheduled->poll !== null) {
            try {
                $poll = PollForm::read($request->body, optional: true);
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }
        $tags = [];
        if ($this->policy->canTag($author, $node) || $scheduled->tags !== []) {
            try {
                $tags = $this->tags->parse($request->string('tags'));
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }
        $answers = [];
        try {
            $answers = $this->fieldValues->check($node, $this->fieldValues->sent($node, $request->body));
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        if ($errors !== [] || $input === null) {
            throw new ValidationException($errors);
        }
        $this->scheduled->update(
            $visitor,
            $scheduled,
            $input->string('title'),
            $input->string('message'),
            $poll,
            max(0, $request->int('prefix_id')),
            ThreadType::tryFrom($request->string('thread_type')) ?? $scheduled->type,
            $tags,
            $request->string('publish_at'),
            $answers,
        );
        $this->flash($this->t('scheduled.updated'));
        return $this->redirectTo('scheduled', [], $this->filter($request));
    }

    #[Post('/{id:int}/publish', name: '.publish')]
    public function publish(Request $request, Visitor $visitor, int $id): Response
    {
        $scheduled = $this->load($visitor, $id);
        try {
            $thread = $this->scheduled->publishNow($visitor, $scheduled);
        } catch (ValidationException $e) {
            $this->flash(array_first($e->errors) ?? $this->t('scheduled.failure_error'), 'error');
            return $this->redirectTo('scheduled', [], $this->filter($request));
        }
        if ($thread === null) {
            return $this->redirectTo('scheduled', [], $this->filter($request));
        }
        $this->flash($this->t('scheduled.published'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Request $request, Visitor $visitor, int $id): Response
    {
        $scheduled = $this->load($visitor, $id);
        if ($this->scheduled->delete($visitor, $scheduled)) {
            $this->flash($this->t('scheduled.deleted'));
        }
        return $this->redirectTo('scheduled', [], $this->filter($request));
    }

    /** A scheduled thread the visitor manages; others do not exist for them. */
    private function load(Visitor $visitor, int $id): ScheduledThread
    {
        $scheduled = $this->scheduled->find($id);
        if ($scheduled === null || !$this->scheduled->canManage($visitor, $scheduled)) {
            $this->notFound();
        }
        return $scheduled;
    }

    /**
     * The forum it is for and its author, while both can take it.
     *
     * @return array{0: ?Node, 1: ?Visitor}
     */
    private function target(ScheduledThread $scheduled): array
    {
        $node = $this->nodes->find($scheduled->nodeId);
        return [$node !== null && $node->type === NodeType::Forum ? $node : null, $this->scheduled->author($scheduled)];
    }

    private function forum(Visitor $visitor, int $id): ?Node
    {
        $node = $id > 0 ? $this->nodes->find($id) : null;
        return $node !== null && $this->policy->canViewNode($visitor, $node) ? $node : null;
    }

    /**
     * The forum the list was narrowed to, to return to it.
     *
     * @return array<string, int>
     */
    private function filter(Request $request): array
    {
        $forum = $request->int('forum');
        return $forum > 0 ? ['forum' => $forum] : [];
    }

    /**
     * @return list<array{title: string, url: string}>
     */
    private function crumbs(Node $node): array
    {
        $chain = [...$this->nodes->tree()->ancestors($node->id), $node];
        return array_map(fn (Node $n): array => ['title' => $n->title, 'url' => $this->url('forum', ['id' => $n->id, 'slug' => $n->slug])], $chain);
    }
}
