<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

use Inferno\Database\Connection;
use Inferno\Forum\Node;
use Inferno\Forum\Thread;
use Inferno\Http\Exception\ValidationException;
use Inferno\Profile\ProfileFieldService;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\View\Runtime;

/**
 * What threads answer to the fields of their forum. A thread moved to a
 * forum that asks something else keeps its answers out of sight, and shows
 * them again when it comes back.
 *
 * Answers are passed around by field id: text, a number or a date as text,
 * and options as a list of their ids.
 */
final readonly class ThreadFieldValues
{
    private const int URL_LENGTH = 1000;

    public function __construct(
        private Connection $db,
        private ThreadFieldRepository $fields,
    ) {
    }

    /**
     * What a form or a program sent for the forum's fields, not checked yet.
     *
     * @param array<array-key, mixed> $body
     * @return array<int, mixed> by field
     */
    public function sent(Node $node, array $body): array
    {
        $sent = [];
        foreach ($this->fields->forNode($node->id) as $field) {
            if (array_key_exists($field->inputName(), $body)) {
                $sent[$field->id] = $body[$field->inputName()];
            }
        }
        return $sent;
    }

    /**
     * Checks answers against what the forum asks today.
     *
     * @param array<int, mixed> $sent by field; those of fields the forum does not have are left out
     * @return array<int, string|list<int>> the answers to keep, without empty ones
     * @throws ValidationException naming every field that needs a change
     */
    public function check(Node $node, array $sent): array
    {
        $answers = [];
        $errors = [];
        foreach ($this->fields->forNode($node->id) as $field) {
            try {
                $answer = self::read($field, $sent[$field->id] ?? '');
            } catch (ValidationException $e) {
                $errors += $e->errors;
                continue;
            }
            if ($answer !== '' && $answer !== []) {
                $answers[$field->id] = $answer;
            } elseif ($field->isRequired) {
                $errors[$field->inputName()] = Runtime::translator()->get('validation.required');
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $answers;
    }

    /**
     * @return string|list<int> empty for no answer
     */
    private static function read(ThreadField $field, mixed $sent): string|array
    {
        if ($field->type->hasOptions()) {
            $chosen = Value::ints(array_filter(is_array($sent) ? $sent : [$sent], static fn (mixed $id): bool => $id !== '' && $id !== '0' && $id !== 0));
            $known = array_values(array_filter(array_keys($field->options), static fn (int $id): bool => in_array($id, $chosen, true)));
            if (count(array_unique($chosen)) !== count($known) || ($field->type === FieldType::Choice && count($known) > 1)) {
                throw self::error($field, 'thread_fields.option_invalid');
            }
            return $known;
        }
        $text = Str::squish(Str::clean(is_scalar($sent) ? (string) $sent : '', multiline: false));
        if ($text === '') {
            return '';
        }
        switch ($field->type) {
            case FieldType::Number:
                $number = FieldInput::number($text) ?? throw self::error($field, 'thread_fields.number_invalid');
                if (FieldInput::decimals($number) > $field->decimals) {
                    throw self::error($field, 'thread_fields.number_decimals', ['max' => $field->decimals]);
                }
                return $number;
            case FieldType::Date:
                return FieldInput::date($text) ?? throw self::error($field, 'thread_fields.date_invalid');
            case FieldType::Url:
                // People leave out what every address starts with.
                $text = preg_match('~^[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+(?:[/?#:]|$)~uD', $text) === 1 ? 'https://' . $text : $text;
                $text = ProfileFieldService::webAddress($text) ?? throw self::error($field, 'profile_fields.url_invalid');
                break;
            default:
        }
        $longest = $field->type === FieldType::Url ? self::URL_LENGTH : $field->maxLength;
        return Str::length($text) <= $longest ? $text : throw self::error($field, 'validation.max_length', ['max' => $longest]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function error(ThreadField $field, string $phrase, array $arguments = []): ValidationException
    {
        return new ValidationException([$field->inputName() => Runtime::translator()->get($phrase, $arguments)]);
    }

    /**
     * What threads answer to the fields of the forums they are in.
     *
     * @param list<Thread> $threads
     * @param bool $inLists only the fields shown in lists of threads
     * @return array<int, list<FieldValue>> by thread, in display order; threads without answers are left out
     */
    public function ofThreads(array $threads, bool $inLists = false): array
    {
        $asked = [];
        $ids = [];
        foreach ($threads as $thread) {
            $asked[$thread->nodeId] ??= array_values(array_filter(
                $this->fields->forNode($thread->nodeId),
                static fn (ThreadField $field): bool => !$inLists || $field->showInLists,
            ));
            if ($asked[$thread->nodeId] !== []) {
                $ids[] = $thread->id;
            }
        }
        $answers = $this->load($ids);
        $values = [];
        foreach ($threads as $thread) {
            foreach ($asked[$thread->nodeId] as $field) {
                $answer = $answers[$thread->id][$field->id] ?? null;
                if ($answer !== null) {
                    $values[$thread->id][] = new FieldValue($field, $answer);
                }
            }
        }
        return $values;
    }

    /**
     * @return list<FieldValue> in display order
     */
    public function of(Thread $thread): array
    {
        return $this->ofThreads([$thread])[$thread->id] ?? [];
    }

    /**
     * @return array<int, string|list<int>> everything the thread ever answered, by field
     */
    public function answers(int $threadId): array
    {
        return $this->load([$threadId])[$threadId] ?? [];
    }

    /**
     * @param list<int> $threadIds
     * @return array<int, array<int, string|list<int>>> by thread and field
     */
    private function load(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $answers = [];
        foreach ($this->db->select('SELECT thread_id, field_id, option_id, value FROM thread_field_values WHERE thread_id IN (?) ORDER BY id', [$threadIds]) as $row) {
            $threadId = (int) $row['thread_id'];
            $field = $this->fields->find((int) $row['field_id']);
            if ($field === null) {
                continue;
            }
            if (!$field->type->hasOptions()) {
                $answers[$threadId][$field->id] = (string) $row['value'];
            } elseif (isset($field->options[(int) $row['option_id']])) {
                $chosen = $answers[$threadId][$field->id] ?? [];
                $answers[$threadId][$field->id] = [...(is_array($chosen) ? $chosen : []), (int) $row['option_id']];
            }
        }
        return $answers;
    }

    /**
     * Keeps the answers of a new thread.
     *
     * @param array<int, string|list<int>> $answers from check()
     */
    public function add(int $threadId, array $answers): void
    {
        $rows = [];
        foreach ($answers as $fieldId => $answer) {
            $type = $this->fields->find($fieldId)->type ?? FieldType::Text;
            foreach (is_array($answer) ? $answer : [0] as $optionId) {
                $rows[] = [
                    'thread_id' => $threadId,
                    'field_id' => $fieldId,
                    'option_id' => $optionId,
                    'value' => is_array($answer) ? '' : $answer,
                    'number_value' => is_array($answer) ? null : FieldInput::comparable($type, $answer),
                ];
            }
        }
        if ($rows !== []) {
            $this->db->insertMany('thread_field_values', $rows);
        }
    }

    /**
     * @param list<FieldChange> $changes
     */
    public function apply(int $threadId, array $changes): void
    {
        // Two changes at the same time follow one another.
        $this->db->scalar('SELECT id FROM threads WHERE id = ?' . $this->db->dialect->lockRows(), [$threadId]);
        $answers = [];
        foreach ($changes as $change) {
            $this->db->delete('thread_field_values', ['thread_id' => $threadId, 'field_id' => $change->field->id]);
            if ($change->to !== '' && $change->to !== []) {
                $answers[$change->field->id] = $change->to;
            }
        }
        $this->add($threadId, $answers);
    }

    /**
     * What the thread would say otherwise than now if it answered this.
     *
     * @param array<int, string|list<int>> $answers from check()
     * @return list<FieldChange> only for the fields its forum asks
     */
    public function changes(Thread $thread, array $answers): array
    {
        $current = $this->answers($thread->id);
        $changes = [];
        foreach ($this->fields->forNode($thread->nodeId) as $field) {
            $from = $current[$field->id] ?? '';
            $to = $answers[$field->id] ?? '';
            // Options count as the same in any order.
            if ((is_array($from) && is_array($to)) ? (array_diff($from, $to) !== [] || array_diff($to, $from) !== []) : $from !== $to) {
                $changes[] = new FieldChange($field, $from, $to);
            }
        }
        return $changes;
    }

    /**
     * Answers by the title of their field, as readers see them, for people
     * who want everything the board has of theirs.
     *
     * @param array<int, string|list<int>> $answers
     * @return array<string, string>
     */
    public function described(array $answers): array
    {
        $described = [];
        foreach ($this->fields->all() as $field) {
            if (isset($answers[$field->id])) {
                $described[$field->title] = new FieldValue($field, $answers[$field->id])->text();
            }
        }
        return $described;
    }

    /** What a merged thread answered goes to the thread it went into, where that says nothing itself. */
    public function carry(int $threadId, int $successorId): void
    {
        $this->add($successorId, array_diff_key($this->answers($threadId), $this->answers($successorId)));
        $this->db->delete('thread_field_values', ['thread_id' => $threadId]);
    }

    /**
     * What was typed freely, by field, for the word filter and extensions.
     *
     * @param array<int, string|list<int>> $answers
     * @return array<int, string>
     */
    public function typed(array $answers): array
    {
        $typed = [];
        foreach ($answers as $fieldId => $answer) {
            if (is_string($answer) && $this->fields->find($fieldId)?->type->isFree() === true) {
                $typed[$fieldId] = $answer;
            }
        }
        return $typed;
    }

    /**
     * The texts readers of the thread can see among its answers, for the search.
     *
     * @return list<string>
     */
    public function texts(Thread $thread): array
    {
        if (!$this->fields->haveText()) {
            return [];
        }
        $texts = [];
        foreach ($this->of($thread) as $value) {
            if ($value->field->type === FieldType::Text && is_string($value->value)) {
                $texts[] = $value->value;
            }
        }
        return $texts;
    }

    /** Whether the thread ever answered with something typed while some field takes texts, seen in its forum or not. */
    public function haveTexts(int $threadId): bool
    {
        return $this->fields->haveText()
            && $this->db->scalar("SELECT 1 FROM thread_field_values WHERE thread_id = ? AND value <> '' LIMIT 1", [$threadId]) !== null;
    }

    /**
     * How many of the answers are links.
     *
     * @param array<int, string|list<int>> $answers
     */
    public function links(array $answers): int
    {
        return count(array_filter(array_keys($answers), fn (int $fieldId): bool => $this->fields->find($fieldId)?->type === FieldType::Url));
    }

    /**
     * Answers of a thread that is not posted yet, as they are stored with it.
     *
     * @param array<int, string|list<int>> $answers
     */
    public static function toJson(array $answers): ?string
    {
        return $answers === [] ? null : json_encode((object) $answers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<int, string|list<int>>
     */
    public static function fromJson(string $json): array
    {
        $answers = [];
        foreach (Value::array(json_decode($json, true)) as $fieldId => $answer) {
            if (is_int($fieldId) && (is_string($answer) || is_array($answer))) {
                $answers[$fieldId] = is_array($answer) ? Value::ints($answer) : $answer;
            }
        }
        return $answers;
    }

    /**
     * The form's fields filled with answers, as if they had just been sent.
     *
     * @param array<int, string|list<int>> $answers
     * @return array<string, string|list<string>>
     */
    public static function toInput(array $answers): array
    {
        $input = [];
        foreach ($answers as $fieldId => $answer) {
            $input['field_' . $fieldId] = is_array($answer) ? array_map(strval(...), $answer) : $answer;
        }
        return $input;
    }
}
