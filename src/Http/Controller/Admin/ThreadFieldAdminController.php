<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Forum\Fields\FieldType;
use Inferno\Forum\Fields\ThreadField;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Profile\ProfileField;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\Validation\Field;

/** What forums ask about their threads, managed by administrators who may manage forums. */
#[RouteGroup(prefix: '/admin/thread-fields', name: 'admin.thread_fields', middleware: [RequireAdmin::class])]
final class ThreadFieldAdminController extends Controller
{
    public function __construct(
        private readonly ThreadFieldRepository $fields,
        private readonly NodeRepository $nodes,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->render('admin/thread-fields/index', [
            'section' => 'thread_fields',
            'fields' => $this->fields->all(),
            'forums' => array_map(fn (ThreadField $field): array => $this->forumTitles($field->nodeIds), $this->fields->all()),
            'answers' => $this->fields->answerCounts(),
            'max' => ThreadFieldRepository::MAX_FIELDS,
        ]);
    }

    #[Get('/create', name: '.create')]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->form(null);
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        if (count($this->fields->all()) >= ThreadFieldRepository::MAX_FIELDS) {
            throw new ValidationException(['title' => $this->t('thread_fields.too_many', ['max' => ThreadFieldRepository::MAX_FIELDS])]);
        }
        $input = $this->input($request, null);
        $id = $this->fields->save(null, $input['values'], $input['options'], $input['nodeIds']);
        $this->log->record($visitor, 'thread_field_create', 'thread_field', $id, [
            'thread_field_type' => $input['values']['type']->value,
            'forums' => implode(', ', $this->forumTitles($input['nodeIds'])),
        ], label: $input['values']['title']);
        $this->flash($this->t('thread_fields.saved'));
        return $this->redirectTo('admin.thread_fields');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->form($this->fields->find($id) ?? $this->notFound());
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $field = $this->fields->find($id) ?? $this->notFound();
        $input = $this->input($request, $field);
        $before = $this->logState($field);
        $this->fields->save($field, $input['values'], $input['options'], $input['nodeIds']);
        $this->log->record(
            $visitor,
            'thread_field_update',
            'thread_field',
            $field->id,
            changes: Changes::between($before, $this->logState($this->fields->find($field->id) ?? $field)),
            label: $input['values']['title'],
        );
        $this->flash($this->t('thread_fields.saved'));
        return $this->redirectTo('admin.thread_fields');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $field = $this->fields->find($id) ?? $this->notFound();
        $answers = $this->fields->answerCounts()[$field->id] ?? 0;
        $this->fields->delete($field);
        $this->log->record($visitor, 'thread_field_delete', 'thread_field', $field->id, ['threads' => $answers], label: $field->title);
        $this->flash($this->t('thread_fields.deleted'));
        return $this->redirectTo('admin.thread_fields');
    }

    private function form(?ThreadField $field): Response
    {
        return $this->render('admin/thread-fields/form', [
            'section' => 'thread_fields',
            'field' => $field,
            'types' => FieldType::cases(),
            'forums' => $this->nodes->tree()->flatten(),
            'used' => $field === null ? [] : $this->fields->optionCounts($field->id),
            'answers' => $field === null ? 0 : ($this->fields->answerCounts()[$field->id] ?? 0),
        ]);
    }

    /**
     * @return array{values: array{title: string, description: string, type: FieldType, unit: string, decimals: int, maxLength: int, isRequired: bool, showInLists: bool, isFilterable: bool, displayOrder: int}, options: list<array{id: int, title: string}>, nodeIds: list<int>}
     */
    private function input(Request $request, ?ThreadField $field): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(60),
            'description' => Field::text()->max(255),
            'field_type' => Field::choice(array_column(FieldType::cases(), 'value'))->default(FieldType::Text->value),
            'unit' => Field::text()->max(20),
            'decimals' => Field::int()->min(0)->max(ThreadFieldRepository::MAX_DECIMALS)->default(0),
            'new_options' => Field::textarea()->max(10_000),
            'max_length' => Field::int()->min(1)->max(ThreadFieldRepository::MAX_LENGTH)->default(100),
            'is_required' => Field::bool(),
            'show_in_lists' => Field::bool(),
            'is_filterable' => Field::bool(),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(10),
            'node_ids' => Field::intList(),
        ]);
        $type = $field->type ?? FieldType::from($input->string('field_type'));
        return [
            'values' => [
                'title' => $input->string('title'),
                'description' => $input->string('description'),
                'type' => $type,
                'unit' => $input->string('unit'),
                'decimals' => $input->int('decimals'),
                'maxLength' => $input->int('max_length'),
                'isRequired' => $input->bool('is_required'),
                'showInLists' => $input->bool('show_in_lists'),
                'isFilterable' => $input->bool('is_filterable'),
                'displayOrder' => $input->int('display_order'),
            ],
            'options' => $type->hasOptions() ? $this->options($request, $field, $type, $input->string('new_options')) : [],
            'nodeIds' => array_values(array_filter(
                array_unique($input->ints('node_ids')),
                fn (int $id): bool => $this->nodes->find($id)?->type === NodeType::Forum,
            )),
        ];
    }

    /**
     * The options in their new order: those the field has, renamed or without
     * the removed ones, then the added ones.
     *
     * @return list<array{id: int, title: string}>
     */
    private function options(Request $request, ?ThreadField $field, FieldType $type, string $added): array
    {
        $titles = Value::array($request->body['option_title'] ?? null);
        $positions = Value::array($request->body['option_order'] ?? null);
        $removed = Value::ints($request->body['option_remove'] ?? null);
        $kept = [];
        foreach ($field->options ?? [] as $id => $title) {
            if (!in_array($id, $removed, true)) {
                $new = Str::squish(Str::clean(Value::string($titles[$id] ?? null), multiline: false));
                // An option whose name was emptied keeps the one it had: removing it is a tick of its own.
                $kept[] = ['id' => $id, 'title' => $new === '' ? $title : $new, 'position' => Value::int($positions[$id] ?? null)];
            }
        }
        usort($kept, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);
        $options = [];
        $taken = [];
        foreach ([...$kept, ...array_map(static fn (string $line): array => ['id' => 0, 'title' => $line], ProfileField::lines($added))] as $option) {
            $key = mb_strtolower($option['title']);
            if (isset($taken[$key])) {
                throw new ValidationException(['new_options' => $this->t('thread_fields.option_twice', ['option' => $option['title']])]);
            }
            $taken[$key] = true;
            $options[] = ['id' => $option['id'], 'title' => $option['title']];
        }
        if (count($options) < ($type === FieldType::Choice ? 2 : 1)) {
            throw new ValidationException(['new_options' => $this->t($type === FieldType::Choice ? 'profile_fields.choices_needed' : 'thread_fields.option_needed')]);
        }
        if (count($options) > ThreadFieldRepository::MAX_OPTIONS) {
            throw new ValidationException(['new_options' => $this->t('profile_fields.choices_too_many', ['max' => ThreadFieldRepository::MAX_OPTIONS])]);
        }
        if (array_any($options, static fn (array $option): bool => Str::length($option['title']) > ThreadFieldRepository::OPTION_LENGTH)) {
            throw new ValidationException(['new_options' => $this->t('validation.max_length', ['max' => ThreadFieldRepository::OPTION_LENGTH])]);
        }
        return $options;
    }

    /**
     * The field as the admin log compares it, with its options and forums by title.
     *
     * @return array<string, mixed>
     */
    private function logState(ThreadField $field): array
    {
        return [
            'title' => $field->title,
            'description' => $field->description,
            'unit' => $field->unit,
            'decimals' => $field->decimals,
            'choices' => implode("\n", $field->options),
            'max_length' => $field->maxLength,
            'is_required' => $field->isRequired,
            'show_in_lists' => $field->showInLists,
            'is_filterable' => $field->isFilterable,
            'display_order' => $field->displayOrder,
            'forums' => $this->forumTitles($field->nodeIds),
        ];
    }

    /**
     * @param list<int> $nodeIds
     * @return list<string>
     */
    private function forumTitles(array $nodeIds): array
    {
        $titles = array_map(fn (int $id): string => $this->nodes->find($id)->title ?? '#' . $id, $nodeIds);
        sort($titles);
        return $titles;
    }
}
