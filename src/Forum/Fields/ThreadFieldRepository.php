<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Queue\Handlers\RefreshOpenings;
use Inferno\Queue\JobQueue;
use Time\Duration;

/**
 * The fields forums ask about their threads. They are cached, as every page
 * of a forum or thread needs them, and most boards have only a few.
 */
final class ThreadFieldRepository
{
    private const string CACHE_KEY = 'thread_fields';
    public const int MAX_FIELDS = 50;
    public const int MAX_OPTIONS = 100;
    public const int OPTION_LENGTH = 100;
    public const int MAX_LENGTH = 500;
    public const int MAX_DECIMALS = 4;

    /** @var array<int, ThreadField>|null by id, in display order */
    private ?array $fields = null;
    /** Which texts they were built with. */
    private string $texts = '';

    public function __construct(
        private readonly Connection $db,
        private readonly Cache $cache,
        private readonly Clock $clock,
        private readonly JobQueue $jobs,
        private readonly ContentTranslations $translations,
    ) {
    }

    /**
     * @return array<int, ThreadField> by id, in display order
     */
    public function all(): array
    {
        $texts = $this->translations->state();
        if ($this->fields === null || $this->texts !== $texts) {
            $this->texts = $texts;
            $rows = $this->cache->remember(self::CACHE_KEY, Duration::fromHours(1), fn (): array => [
                'fields' => $this->db->select('SELECT * FROM thread_fields ORDER BY display_order, title, id'),
                'options' => $this->db->select('SELECT id, field_id, title FROM thread_field_options ORDER BY display_order, id'),
                'nodes' => $this->db->select('SELECT field_id, node_id FROM thread_field_nodes ORDER BY node_id'),
            ]);
            $options = [];
            foreach ($rows['options'] as $row) {
                $options[(int) $row['field_id']][(int) $row['id']] = (string) $this->translations->row(Translatable::ThreadFieldOption, $row)['title'];
            }
            $nodes = [];
            foreach ($rows['nodes'] as $row) {
                $nodes[(int) $row['field_id']][] = (int) $row['node_id'];
            }
            $this->fields = [];
            foreach ($rows['fields'] as $row) {
                $id = (int) $row['id'];
                $this->fields[$id] = ThreadField::fromRow($this->translations->row(Translatable::ThreadField, $row), $options[$id] ?? [], $nodes[$id] ?? []);
            }
        }
        return $this->fields;
    }

    public function find(int $id): ?ThreadField
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * What a forum asks about its threads, in display order.
     *
     * @return list<ThreadField>
     */
    public function forNode(int $nodeId): array
    {
        return array_values(array_filter($this->all(), static fn (ThreadField $field): bool => in_array($nodeId, $field->nodeIds, true)));
    }

    /** Whether any field takes text the search should find. */
    public function haveText(): bool
    {
        return array_any($this->all(), static fn (ThreadField $field): bool => $field->type === FieldType::Text);
    }

    /**
     * Creates or changes a field. An option left out of the list is removed,
     * with the answers that chose it; a renamed one stays with its threads.
     *
     * @param array{title: string, description: string, type: FieldType, unit: string, decimals: int, maxLength: int, isRequired: bool, showInLists: bool, isFilterable: bool, displayOrder: int} $values the type counts for a new field only
     * @param list<array{id: int, title: string}> $options in display order, a new one with id 0
     * @param list<int> $nodeIds
     */
    public function save(?ThreadField $field, array $values, array $options, array $nodeIds): int
    {
        $type = $field->type ?? $values['type'];
        $row = [
            'title' => $values['title'],
            'description' => $values['description'],
            'unit' => $type === FieldType::Number ? $values['unit'] : '',
            'decimals' => $type === FieldType::Number ? $values['decimals'] : 0,
            'max_length' => $values['maxLength'],
            'is_required' => $values['isRequired'],
            'show_in_lists' => $values['showInLists'],
            'is_filterable' => $values['isFilterable'] && $type->canFilter(),
            'display_order' => $values['displayOrder'],
        ];
        $id = $this->db->transaction(function (Connection $db) use ($field, $type, $row, $options, $nodeIds): int {
            if ($field === null) {
                $id = $db->insert('thread_fields', $row + ['field_type' => $type->value, 'created_at' => $this->clock->timestamp()]);
            } else {
                $id = $field->id;
                $db->update('thread_fields', $row, ['id' => $id]);
            }
            $this->saveOptions($id, $field->options ?? [], $type->hasOptions() ? $options : []);
            if ($field !== null && (array_diff($field->nodeIds, $nodeIds) !== [] || array_diff($nodeIds, $field->nodeIds) !== [])) {
                $this->refreshSearch($field);
            }
            $db->delete('thread_field_nodes', ['field_id' => $id]);
            foreach (array_unique($nodeIds) as $nodeId) {
                $db->insert('thread_field_nodes', ['field_id' => $id, 'node_id' => $nodeId], idColumn: null);
            }
            return $id;
        });
        $this->forget();
        return $id;
    }

    /**
     * @param array<int, string> $existing by id
     * @param list<array{id: int, title: string}> $options
     */
    private function saveOptions(int $fieldId, array $existing, array $options): void
    {
        $kept = [];
        foreach ($options as $position => $option) {
            $row = ['title' => $option['title'], 'display_order' => ($position + 1) * 10];
            if (isset($existing[$option['id']])) {
                $this->db->update('thread_field_options', $row, ['id' => $option['id']]);
                $kept[] = $option['id'];
            } else {
                $this->db->insert('thread_field_options', $row + ['field_id' => $fieldId]);
            }
        }
        $removed = array_values(array_diff(array_keys($existing), $kept));
        if ($removed !== []) {
            $this->db->execute('DELETE FROM thread_field_values WHERE field_id = ? AND option_id IN (?)', [$fieldId, $removed]);
            $this->db->execute('DELETE FROM thread_field_options WHERE id IN (?)', [$removed]);
            $this->translations->forget(Translatable::ThreadFieldOption, $removed);
        }
    }

    /** Removes a field with everything threads answered to it. */
    public function delete(ThreadField $field): void
    {
        $this->db->transaction(function (Connection $db) use ($field): void {
            $this->refreshSearch($field);
            foreach (['thread_field_values', 'thread_field_nodes', 'thread_field_options'] as $table) {
                $db->delete($table, ['field_id' => $field->id]);
            }
            $db->delete('thread_fields', ['id' => $field->id]);
            $this->translations->forget(Translatable::ThreadFieldOption, array_keys($field->options));
            $this->translations->forget(Translatable::ThreadField, [$field->id]);
        });
        $this->forget();
    }

    /** Texts threads answered are found by the search while readers can see them: queued for when this is done. */
    private function refreshSearch(ThreadField $field): void
    {
        if ($field->type === FieldType::Text) {
            RefreshOpenings::queue($this->jobs, $this->db->ints('SELECT thread_id FROM thread_field_values WHERE field_id = ? ORDER BY thread_id', [$field->id]));
        }
    }

    /**
     * How many threads answer each field.
     *
     * @return array<int, int> by field
     */
    public function answerCounts(): array
    {
        return array_map(intval(...), $this->db->intPairs('SELECT field_id, COUNT(DISTINCT thread_id) FROM thread_field_values GROUP BY field_id'));
    }

    /**
     * How many threads chose each option of a field.
     *
     * @return array<int, int> by option
     */
    public function optionCounts(int $fieldId): array
    {
        return array_map(intval(...), $this->db->intPairs('SELECT option_id, COUNT(*) FROM thread_field_values WHERE field_id = ? AND option_id > 0 GROUP BY option_id', [$fieldId]));
    }

    /** After a change to the tables, such as a deleted forum. */
    public function forget(): void
    {
        $this->fields = null;
        $this->cache->delete(self::CACHE_KEY);
    }
}
