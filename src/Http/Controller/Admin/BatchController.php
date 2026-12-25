<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\Batch\BatchAction;
use Inferno\Admin\Batch\BatchJobs;
use Inferno\Admin\Batch\MemberCriteria;
use Inferno\Admin\Batch\ThreadCriteria;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\TagService;
use Inferno\Forum\ThreadType;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Middleware\RequireRecentConfirmation;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Inferno\Validation\Field;
use Inferno\Validation\ValidInput;
use Inferno\Validation\Validator;
use Inferno\View\Engine;
use Inferno\View\Runtime;

/**
 * Batch changes: find threads or members by criteria, see how many and a
 * few of them, then change them all in the background. Threads need the
 * right to manage forums, members the right to manage members; starting a
 * batch asks for a recent confirmation, and deleting for good an explicit yes.
 */
#[RouteGroup(prefix: '/admin/batch', name: 'admin.batch', middleware: [RequireAdmin::class])]
final class BatchController extends Controller
{
    /** The criteria fields of each kind, carried from the preview to the start. */
    private const array FIELDS = [
        BatchJobs::THREADS => ['node_ids', 'prefix', 'created_from', 'created_to', 'last_post_before', 'max_replies', 'author', 'state', 'sticky', 'locked', 'sunk', 'type', 'suggestion_status', 'unsolved'],
        BatchJobs::MEMBERS => ['group_ids', 'registered_from', 'registered_to', 'last_visit_before', 'min_messages', 'max_messages', 'unconfirmed', 'email_domain', 'banned'],
    ];

    public function __construct(
        private readonly BatchJobs $batches,
        private readonly NodeRepository $nodes,
        private readonly PrefixRepository $prefixes,
        private readonly TagService $tags,
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly PrivilegeGuard $guard,
    ) {
    }

    #[Get('/threads', name: '.threads')]
    public function threads(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(BatchJobs::right(BatchJobs::THREADS));
        $preview = $this->preview($request, fn (): array => [
            'count' => $this->batches->countThreads($criteria = $this->threadCriteria($request)),
            'samples' => $this->batches->sampleThreads($criteria),
        ]);
        return $this->render('admin/batch/threads', [
            'section' => 'batch_threads',
            'preview' => $preview,
            'hidden' => $this->hidden($request, BatchJobs::THREADS),
            'query' => $request->query,
            'forums' => $this->nodes->tree()->flatten(),
            'forumTitles' => array_map(static fn (\Inferno\Forum\Node $n): string => $n->title, $this->nodes->tree()->all()),
            'prefixes' => array_values($this->prefixes->all()),
            'types' => ThreadType::cases(),
            'statuses' => SuggestionStatus::cases(),
            'settableStatuses' => SuggestionStatus::settable(),
            'recent' => $this->batches->recent(BatchJobs::THREADS),
        ]);
    }

    #[Post('/threads', middleware: [RequireRecentConfirmation::class])]
    public function startThreads(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(BatchJobs::right(BatchJobs::THREADS));
        $criteria = $this->threadCriteria($request);
        $action = $this->threadAction($request);
        if ($this->batches->countThreads($criteria) === 0) {
            throw new ValidationException(['action' => $this->t('batch.nothing_found')]);
        }
        return $this->redirectTo('admin.batch.job', ['id' => $this->batches->start($visitor, BatchJobs::THREADS, $criteria, $action)]);
    }

    #[Get('/members', name: '.members')]
    public function members(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(BatchJobs::right(BatchJobs::MEMBERS));
        $preview = $this->preview($request, fn (): array => [
            'count' => $this->batches->countMembers($visitor->id, $criteria = $this->memberCriteria($request)),
            'samples' => $this->batches->sampleMembers($visitor->id, $criteria),
        ]);
        return $this->render('admin/batch/members', [
            'section' => 'batch_members',
            'preview' => $preview,
            'hidden' => $this->hidden($request, BatchJobs::MEMBERS),
            'query' => $request->query,
            'groups' => $this->assignableGroups(),
            'recent' => $this->batches->recent(BatchJobs::MEMBERS),
        ]);
    }

    #[Post('/members', middleware: [RequireRecentConfirmation::class])]
    public function startMembers(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(BatchJobs::right(BatchJobs::MEMBERS));
        $criteria = $this->memberCriteria($request);
        $action = $this->memberAction($request, $visitor);
        if ($this->batches->countMembers($visitor->id, $criteria) === 0) {
            throw new ValidationException(['action' => $this->t('batch.nothing_found')]);
        }
        return $this->redirectTo('admin.batch.job', ['id' => $this->batches->start($visitor, BatchJobs::MEMBERS, $criteria, $action)]);
    }

    #[Get('/{id:int}', name: '.job')]
    public function job(Visitor $visitor, int $id): Response
    {
        $job = $this->visibleJob($visitor, $id);
        return $this->render('admin/batch/job', [
            'section' => $job['kind'] === BatchJobs::THREADS ? 'batch_threads' : 'batch_members',
            'job' => $job,
            'action' => BatchAction::fromArray(self::decode((string) $job['action'])),
        ]);
    }

    /** How far a batch got, for the progress bar. */
    #[Get('/{id:int}/status', name: '.status')]
    public function status(Visitor $visitor, int $id): Response
    {
        $job = $this->visibleJob($visitor, $id);
        return $this->json([
            'state' => $job['state'],
            'state_label' => $this->t('batch.state_' . $job['state']),
            'total' => (int) $job['total'],
            'processed' => (int) $job['processed'],
            'changed' => (int) $job['changed'],
            'skipped' => (int) $job['skipped'],
            'counts' => $this->t('batch.counts', ['processed' => (int) $job['processed'], 'total' => (int) $job['total'], 'changed' => (int) $job['changed'], 'skipped' => (int) $job['skipped']]),
            'finished' => in_array($job['state'], ['done', 'failed'], true),
        ]);
    }

    /**
     * @return array<string, scalar|null>
     */
    private function visibleJob(Visitor $visitor, int $id): array
    {
        $job = $this->batches->find($id) ?? $this->notFound();
        $visitor->authorize(BatchJobs::right((string) $job['kind']));
        return $job;
    }

    /**
     * What the criteria find, when the form was sent; mistakes in it are shown next to the fields.
     *
     * @template T of array
     * @param \Closure(): T $find
     * @return T|null
     */
    private function preview(Request $request, \Closure $find): ?array
    {
        if (!array_key_exists('preview', $request->query)) {
            return null;
        }
        try {
            return $find();
        } catch (ValidationException $e) {
            Runtime::container()->get(Engine::class)->setErrors($e->errors);
            return null;
        }
    }

    /**
     * The criteria come in the address for the preview and in the form to start.
     *
     * @param array<string, Field> $fields
     */
    private function criteriaInput(Request $request, array $fields): ValidInput
    {
        return Validator::validate($request->isMethod('GET') ? $request->query : $request->body, $fields);
    }

    private function threadCriteria(Request $request): ThreadCriteria
    {
        $input = $this->criteriaInput($request, [
            'node_ids' => Field::intList(),
            'prefix' => Field::text()->max(10),
            'created_from' => self::dateField(),
            'created_to' => self::dateField(),
            'last_post_before' => self::dateField(),
            'max_replies' => Field::text()->max(9)->pattern('/^\d*$/', 'validation.invalid'),
            'author' => Field::text()->max(50),
            'state' => Field::choice(ThreadCriteria::STATES),
            'sticky' => Field::choice(['', '1', '0']),
            'locked' => Field::choice(['', '1', '0']),
            'sunk' => Field::choice(['', '1', '0']),
            'type' => Field::choice(['', ...array_map(static fn (ThreadType $t): string => $t->value, ThreadType::cases())]),
            'suggestion_status' => Field::choice(['', ...array_map(static fn (SuggestionStatus $s): string => $s->value, SuggestionStatus::cases())]),
            'unsolved' => Field::bool(),
        ]);
        $author = 0;
        if ($input->string('author') !== '') {
            $author = $this->users->findByUsername($input->string('author'))->id ?? throw new ValidationException(['author' => $this->t('batch.error_member')]);
        }
        $prefix = $input->string('prefix');
        return new ThreadCriteria(
            nodeIds: array_values(array_filter($input->ints('node_ids'), fn (int $id): bool => $this->nodes->find($id)?->type === NodeType::Forum)),
            prefixId: match (true) { $prefix === '' => null, $prefix === 'none' => 0, default => (int) $prefix },
            createdFrom: self::day($input->string('created_from')),
            createdBefore: self::day($input->string('created_to'), true),
            lastPostBefore: self::day($input->string('last_post_before')),
            maxReplies: $input->string('max_replies') === '' ? null : (int) $input->string('max_replies'),
            authorId: $author,
            state: $input->string('state') !== '' ? $input->string('state') : 'visible',
            sticky: self::either($input->string('sticky')),
            locked: self::either($input->string('locked')),
            unsolved: $input->bool('unsolved'),
            sunk: self::either($input->string('sunk')),
            type: $input->string('type'),
            status: $input->string('suggestion_status'),
        );
    }

    private function memberCriteria(Request $request): MemberCriteria
    {
        $input = $this->criteriaInput($request, [
            'group_ids' => Field::intList(),
            'registered_from' => self::dateField(),
            'registered_to' => self::dateField(),
            'last_visit_before' => self::dateField(),
            'min_messages' => Field::text()->max(9)->pattern('/^\d*$/', 'validation.invalid'),
            'max_messages' => Field::text()->max(9)->pattern('/^\d*$/', 'validation.invalid'),
            'unconfirmed' => Field::bool(),
            'email_domain' => Field::text()->max(253)->pattern('/^([a-z0-9.-]+\.[a-z]{2,})?$/i', 'batch.error_domain'),
            'banned' => Field::choice(['', '1', '0']),
        ]);
        return new MemberCriteria(
            groupIds: $input->ints('group_ids'),
            registeredFrom: self::day($input->string('registered_from')),
            registeredBefore: self::day($input->string('registered_to'), true),
            lastVisitBefore: self::day($input->string('last_visit_before')),
            minMessages: $input->string('min_messages') === '' ? null : (int) $input->string('min_messages'),
            maxMessages: $input->string('max_messages') === '' ? null : (int) $input->string('max_messages'),
            unconfirmed: $input->bool('unconfirmed'),
            emailDomain: mb_strtolower($input->string('email_domain')),
            banned: self::either($input->string('banned')),
        );
    }

    private function threadAction(Request $request): BatchAction
    {
        $input = $this->validate($request, [
            'action' => Field::choice(BatchAction::THREAD_TYPES)->required(),
            'node_id' => Field::int()->min(0)->default(0),
            'prefix_id' => Field::int()->min(0)->default(0),
            'tag' => Field::text()->max(100),
            'set_type' => Field::choice(['', ...array_map(static fn (ThreadType $t): string => $t->value, ThreadType::cases())]),
            'set_status' => Field::choice(['', ...array_map(static fn (SuggestionStatus $s): string => $s->value, SuggestionStatus::settable())]),
            'reason' => Field::text()->max(255),
            'confirm' => Field::bool(),
        ]);
        $type = $input->string('action');
        $target = match ($type) {
            'move' => $input->int('node_id'),
            'prefix' => $input->int('prefix_id'),
            default => 0,
        };
        if ($type === 'move' && $this->nodes->find($target)?->type !== NodeType::Forum) {
            throw new ValidationException(['node_id' => $this->t('moderation.error_forum')]);
        }
        if ($type === 'prefix' && $target > 0 && $this->prefixes->find($target) === null) {
            throw new ValidationException(['prefix_id' => $this->t('prefixes.error_invalid')]);
        }
        foreach (['type' => 'set_type', 'status' => 'set_status'] as $change => $field) {
            if ($type === $change && $input->string($field) === '') {
                throw new ValidationException([$field => $this->t('validation.required')]);
            }
        }
        $tag = '';
        if ($type === 'tag') {
            $names = $this->tags->parse($input->string('tag'));
            if (count($names) !== 1) {
                throw new ValidationException(['tag' => $this->t('batch.error_one_tag')]);
            }
            $tag = $names[0];
        }
        $action = new BatchAction($type, $target, match ($type) {
            'tag' => $tag,
            'type' => $input->string('set_type'),
            'status' => $input->string('set_status'),
            default => $input->string('reason'),
        });
        if ($action->isFinal(BatchJobs::THREADS) && !$input->bool('confirm')) {
            throw new ValidationException(['confirm' => $this->t('batch.error_confirm')]);
        }
        return $action;
    }

    private function memberAction(Request $request, Visitor $visitor): BatchAction
    {
        $input = $this->validate($request, [
            'action' => Field::choice(BatchAction::MEMBER_TYPES)->required(),
            'group_id' => Field::int()->min(0)->default(0),
            'days' => Field::int()->min(0)->max(3650)->default(0),
            'reason' => Field::text()->max(255),
            'remove_content' => Field::bool(),
            'confirm' => Field::bool(),
        ]);
        $type = $input->string('action');
        $group = in_array($type, ['add_group', 'remove_group', 'primary_group'], true) ? $input->int('group_id') : 0;
        if (in_array($type, ['add_group', 'remove_group', 'primary_group'], true)) {
            if (!array_key_exists($group, $this->assignableGroups())) {
                throw new ValidationException(['group_id' => $this->t('batch.error_group')]);
            }
            $this->guard->assertCanAssignGroups($visitor, [$group]);
        }
        if ($type === 'ban' && $input->int('days') < 1) {
            throw new ValidationException(['days' => $this->t('batch.error_days')]);
        }
        $action = new BatchAction($type, $group, $input->string('reason'), $input->int('days'), $input->bool('remove_content'));
        if ($action->isFinal(BatchJobs::MEMBERS) && !$input->bool('confirm')) {
            throw new ValidationException(['confirm' => $this->t('batch.error_confirm')]);
        }
        return $action;
    }

    /**
     * Groups a batch works with: neither guests nor groups of the team, whose
     * members are never in a batch and which are given one person at a time.
     *
     * @return array<int, string> id => title
     */
    private function assignableGroups(): array
    {
        $groups = [];
        $staff = $this->guard->privilegedGroupIds();
        foreach ($this->db->pairs('SELECT id, title FROM user_groups WHERE id <> ? ORDER BY display_priority DESC, id', [SystemGroup::Guest->value]) as $id => $title) {
            if (!in_array((int) $id, $staff, true)) {
                $groups[(int) $id] = (string) $title;
            }
        }
        return $groups;
    }

    /**
     * The criteria of the request as hidden fields, for the form that starts the batch.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function hidden(Request $request, string $kind): array
    {
        $fields = [];
        foreach (self::FIELDS[$kind] as $name) {
            $value = $request->query[$name] ?? null;
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_scalar($item)) {
                        $fields[] = [$name . '[]', (string) $item];
                    }
                }
            } elseif (is_scalar($value) && (string) $value !== '') {
                $fields[] = [$name, (string) $value];
            }
        }
        return $fields;
    }

    private static function dateField(): Field
    {
        return Field::text()->max(10)->pattern('/^(\d{4}-\d{2}-\d{2})?$/', 'validation.invalid');
    }

    /** The start of a day in the visitor's time zone, or of the day after; 0 for none. */
    private static function day(string $value, bool $after = false): int
    {
        if ($value === '') {
            return 0;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, Runtime::timezone());
        if ($day === false || $day->format('Y-m-d') !== $value) {
            return 0;
        }
        return ($after ? $day->modify('+1 day') : $day)->getTimestamp();
    }

    private static function either(string $value): ?bool
    {
        return $value === '' ? null : $value === '1';
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true);
        return is_array($data) ? array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
