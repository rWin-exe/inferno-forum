<?php

declare(strict_types=1);

namespace Inferno\Profile;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Support\Str;
use Inferno\View\Runtime;
use Time\Duration;

/**
 * Extra profile fields and the values members give them. The definitions
 * are cached, as thread pages read them for every author shown beside a
 * post. Staff, for the "staff" audience, are members of staff groups and
 * administrators who manage members.
 */
final readonly class ProfileFieldService
{
    private const string CACHE_KEY = 'profile_fields';
    public const int MAX_FIELDS = 50;
    public const int MAX_LENGTH = 2000;

    public function __construct(
        private Connection $db,
        private Cache $cache,
        private Clock $clock,
        private ContentTranslations $translations,
    ) {
    }

    /**
     * Every field, in display order.
     *
     * @return list<ProfileField>
     */
    public function all(): array
    {
        $rows = $this->cache->remember(self::CACHE_KEY, Duration::fromHours(1), fn (): array => $this->db->select('SELECT * FROM profile_fields ORDER BY display_order, id'));
        return array_map(fn (array $row): ProfileField => ProfileField::fromRow(
            $this->translations->row(Translatable::ProfileField, $row),
            $this->translations->labels(Translatable::ProfileField, (int) $row['id'], 'choices'),
        ), $rows);
    }

    public function find(int $id): ?ProfileField
    {
        return array_find($this->all(), static fn (ProfileField $field): bool => $field->id === $id);
    }

    /**
     * @param array{title: string, description: string, type: string, choices: string, maxLength: int, isRequired: bool, audience: string, showInPosts: bool, displayOrder: int} $values
     */
    public function save(?ProfileField $field, array $values): int
    {
        $row = [
            'title' => $values['title'],
            'description' => $values['description'],
            'field_type' => $values['type'],
            'choices' => $values['type'] === 'choice' ? implode("\n", ProfileField::lines($values['choices'])) : null,
            'max_length' => $values['maxLength'],
            'is_required' => $values['isRequired'],
            'audience' => $values['audience'],
            'show_in_posts' => $values['showInPosts'],
            'display_order' => $values['displayOrder'],
        ];
        if ($field === null) {
            $id = $this->db->insert('profile_fields', $row + ['created_at' => $this->clock->timestamp()]);
        } else {
            $this->db->update('profile_fields', $row, ['id' => $field->id]);
            $id = $field->id;
        }
        $this->cache->delete(self::CACHE_KEY);
        return $id;
    }

    /** Removes the field and every value members gave it. */
    public function delete(ProfileField $field): void
    {
        $this->db->transaction(function (Connection $db) use ($field): void {
            $db->delete('user_field_values', ['field_id' => $field->id]);
            $db->delete('profile_fields', ['id' => $field->id]);
            $this->translations->forget(Translatable::ProfileField, [$field->id]);
        });
        $this->cache->delete(self::CACHE_KEY);
    }

    /**
     * How many members filled in each field.
     *
     * @return array<int, int>
     */
    public function valueCounts(): array
    {
        return array_map(intval(...), $this->db->intPairs('SELECT field_id, COUNT(*) FROM user_field_values GROUP BY field_id'));
    }

    public function canSee(Visitor $visitor, ProfileField $field, int $ownerId): bool
    {
        if ($visitor->id === $ownerId && $ownerId > 0) {
            return true;
        }
        return match ($field->audience) {
            'everyone' => true,
            'members' => !$visitor->isGuest,
            default => $visitor->user?->isStaff === true || $visitor->can(Permission::AdminMembers),
        };
    }

    /**
     * The member's values the visitor may read, in display order.
     *
     * @return list<array{field: ProfileField, value: string}>
     */
    public function visibleValues(Visitor $visitor, int $userId): array
    {
        $fields = $this->all();
        if ($fields === []) {
            return [];
        }
        return $this->present($visitor, $fields, $userId, $this->valuesOf($userId));
    }

    /**
     * The values shown beside posts, for several authors at once.
     *
     * @param list<int> $userIds
     * @return array<int, list<array{field: ProfileField, value: string}>>
     */
    public function besidePosts(Visitor $visitor, array $userIds): array
    {
        $fields = array_values(array_filter($this->all(), static fn (ProfileField $field): bool => $field->showInPosts));
        $userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($fields === [] || $userIds === []) {
            return [];
        }
        $byUser = [];
        foreach ($this->db->select(
            'SELECT user_id, field_id, value FROM user_field_values WHERE user_id IN (?) AND field_id IN (?)',
            [$userIds, array_map(static fn (ProfileField $field): int => $field->id, $fields)],
        ) as $row) {
            $byUser[(int) $row['user_id']][(int) $row['field_id']] = (string) $row['value'];
        }
        $shown = [];
        foreach ($byUser as $userId => $values) {
            $list = $this->present($visitor, $fields, $userId, $values);
            if ($list !== []) {
                $shown[$userId] = $list;
            }
        }
        return $shown;
    }

    /**
     * @param list<ProfileField> $fields
     * @param array<int, string> $values
     * @return list<array{field: ProfileField, value: string}>
     */
    private function present(Visitor $visitor, array $fields, int $userId, array $values): array
    {
        $shown = [];
        foreach ($fields as $field) {
            $value = $values[$field->id] ?? '';
            // An option the administrator removed since is not shown any more, nor text
            // entered before a field became a web address: it would end up in a link.
            if (
                $value === ''
                || ($field->type === 'choice' && !in_array($value, $field->choices, true))
                || ($field->type === 'url' && self::webAddress($value) !== $value)
                || !$this->canSee($visitor, $field, $userId)
            ) {
                continue;
            }
            $shown[] = ['field' => $field, 'value' => $value];
        }
        return $shown;
    }

    /**
     * @return array<int, string> field id => value
     */
    public function valuesOf(int $userId): array
    {
        return array_map(strval(...), $this->db->intPairs('SELECT field_id, value FROM user_field_values WHERE user_id = ?', [$userId]));
    }

    /**
     * Checks what a member entered (field_<id> => value) and returns the
     * values to keep, by field id.
     *
     * @param array<string, mixed> $input
     * @return array<int, string>
     * @throws ValidationException with the errors under field_<id>
     */
    public function validate(array $input): array
    {
        $translator = Runtime::translator();
        $errors = [];
        $clean = [];
        foreach ($this->all() as $field) {
            $raw = $input[$field->inputName()] ?? '';
            $raw = is_scalar($raw) ? (string) $raw : '';
            $value = $field->type === 'textarea' ? mb_trim(Str::clean($raw)) : Str::squish(Str::clean($raw, multiline: false));
            if ($value === '') {
                if ($field->isRequired) {
                    $errors[$field->inputName()] = $translator->get('validation.required');
                }
                continue;
            }
            if ($field->type === 'url') {
                $value = self::webAddress($value) ?? $value;
            }
            $error = match (true) {
                Str::length($value) > $field->maxLength => $translator->get('validation.max_length', ['max' => $field->maxLength]),
                $field->type === 'url' && self::webAddress($value) === null => $translator->get('profile_fields.url_invalid'),
                $field->type === 'choice' && !in_array($value, $field->choices, true) => $translator->get('profile_fields.choice_invalid'),
                default => null,
            };
            if ($error !== null) {
                $errors[$field->inputName()] = $error;
            } else {
                $clean[$field->id] = $value;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $clean;
    }

    /** A web address (http or https) in its normal form, or null for anything else. */
    public static function webAddress(string $value): ?string
    {
        $url = \Uri\WhatWg\Url::parse($value);
        return $url !== null && in_array($url->getScheme(), ['http', 'https'], true) && $url->getAsciiHost() !== null ? $url->toAsciiString() : null;
    }

    /** Removes the member's value of one field; false when there was none. */
    public function clear(int $userId, int $fieldId): bool
    {
        return $this->db->delete('user_field_values', ['user_id' => $userId, 'field_id' => $fieldId]) > 0;
    }

    /**
     * Replaces the member's values.
     *
     * @param array<int, string> $values
     */
    public function store(int $userId, array $values): void
    {
        $this->db->transaction(function (Connection $db) use ($userId, $values): void {
            $db->delete('user_field_values', ['user_id' => $userId]);
            foreach ($values as $fieldId => $value) {
                $db->insert('user_field_values', ['user_id' => $userId, 'field_id' => $fieldId, 'value' => $value], idColumn: null);
            }
        });
    }
}
