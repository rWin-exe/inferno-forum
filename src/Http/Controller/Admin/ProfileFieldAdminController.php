<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Profile\ProfileField;
use Inferno\Profile\ProfileFieldService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;

/** Extra profile fields, managed by administrators who may manage members. */
#[RouteGroup(prefix: '/admin/profile-fields', name: 'admin.profile_fields', middleware: [RequireAdmin::class])]
final class ProfileFieldAdminController extends Controller
{
    public function __construct(
        private readonly ProfileFieldService $fields,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        return $this->render('admin/profile-fields/index', [
            'section' => 'profile_fields',
            'fields' => $this->fields->all(),
            'filled' => $this->fields->valueCounts(),
            'max' => ProfileFieldService::MAX_FIELDS,
        ]);
    }

    #[Get('/create', name: '.create')]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        return $this->form(null);
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        if (count($this->fields->all()) >= ProfileFieldService::MAX_FIELDS) {
            throw new ValidationException(['title' => $this->t('profile_fields.too_many', ['max' => ProfileFieldService::MAX_FIELDS])]);
        }
        $input = $this->input($request);
        $id = $this->fields->save(null, $input);
        $this->log->record($visitor, 'profile_field_create', 'profile_field', $id, ['field_type' => $input['type'], 'audience' => $input['audience']], label: $input['title']);
        $this->flash($this->t('profile_fields.saved'));
        return $this->redirectTo('admin.profile_fields');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        return $this->form($this->fields->find($id) ?? $this->notFound());
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $field = $this->fields->find($id) ?? $this->notFound();
        $input = $this->input($request);
        $before = $this->log->snapshot('profile_fields', $field->id);
        $this->fields->save($field, $input);
        $this->log->record($visitor, 'profile_field_update', 'profile_field', $field->id, changes: Changes::between($before, $this->log->snapshot('profile_fields', $field->id)), label: $input['title']);
        $this->flash($this->t('profile_fields.saved'));
        return $this->redirectTo('admin.profile_fields');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $field = $this->fields->find($id) ?? $this->notFound();
        $filled = $this->fields->valueCounts()[$field->id] ?? 0;
        $this->fields->delete($field);
        $this->log->record($visitor, 'profile_field_delete', 'profile_field', $field->id, ['values' => $filled], label: $field->title);
        $this->flash($this->t('profile_fields.deleted'));
        return $this->redirectTo('admin.profile_fields');
    }

    private function form(?ProfileField $field): Response
    {
        return $this->render('admin/profile-fields/form', [
            'section' => 'profile_fields',
            'field' => $field,
            'types' => ProfileField::TYPES,
            'audiences' => ProfileField::AUDIENCES,
            'maxLength' => ProfileFieldService::MAX_LENGTH,
        ]);
    }

    /**
     * @return array{title: string, description: string, type: string, choices: string, maxLength: int, isRequired: bool, audience: string, showInPosts: bool, displayOrder: int}
     */
    private function input(Request $request): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(60),
            'description' => Field::text()->max(255),
            'field_type' => Field::choice(ProfileField::TYPES)->required(),
            'choices' => Field::textarea()->max(5000),
            'max_length' => Field::int()->min(1)->max(ProfileFieldService::MAX_LENGTH)->default(100),
            'is_required' => Field::bool(),
            'audience' => Field::choice(ProfileField::AUDIENCES)->required(),
            'show_in_posts' => Field::bool(),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(10),
        ]);
        $choices = ProfileField::lines($input->string('choices'));
        if ($input->string('field_type') === 'choice') {
            if (count($choices) < 2) {
                throw new ValidationException(['choices' => $this->t('profile_fields.choices_needed')]);
            }
            if (count($choices) > 50) {
                throw new ValidationException(['choices' => $this->t('profile_fields.choices_too_many', ['max' => 50])]);
            }
            $longest = max(array_map(mb_strlen(...), $choices));
            if ($longest > 100) {
                throw new ValidationException(['choices' => $this->t('validation.max_length', ['max' => 100])]);
            }
        }
        return [
            'title' => $input->string('title'),
            'description' => $input->string('description'),
            'type' => $input->string('field_type'),
            'choices' => implode("\n", $choices),
            // A choice is never longer than its longest option.
            'maxLength' => $input->string('field_type') === 'choice' ? max(1, ...array_map(mb_strlen(...), $choices)) : $input->int('max_length'),
            'isRequired' => $input->bool('is_required'),
            'audience' => $input->string('audience'),
            'showInPosts' => $input->bool('show_in_posts'),
            'displayOrder' => $input->int('display_order'),
        ];
    }
}
