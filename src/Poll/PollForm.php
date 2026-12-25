<?php

declare(strict_types=1);

namespace Inferno\Poll;

use Inferno\Http\Exception\ValidationException;
use Inferno\Support\Str;
use Inferno\View\Runtime;

/**
 * Reads the poll fields of a form into a PollInput. The same rules apply
 * when a poll is created with a thread, added later or edited.
 *
 * Fields: poll_question, poll_options[] (new options), poll_existing[id]
 * (edits; an emptied option is removed), poll_multiple, poll_max_choices,
 * poll_change_vote, poll_results, poll_close_days.
 */
final class PollForm
{
    public const int MAX_OPTIONS = 20;
    public const int QUESTION_LENGTH = 200;
    public const int OPTION_LENGTH = 150;
    public const int MAX_DAYS = 365;

    /**
     * Returns null when an optional poll (the new-thread form) is left empty.
     *
     * @param array<array-key, mixed> $body the submitted form
     * @param list<int> $currentOptionIds option ids of the poll being edited
     */
    public static function read(array $body, bool $editing = false, array $currentOptionIds = [], bool $optional = false): ?PollInput
    {
        $question = Str::squish(Str::clean(self::string($body['poll_question'] ?? ''), multiline: false));
        $newOptions = array_values(array_filter(array_map(
            static fn (mixed $label): string => Str::squish(Str::clean(self::string($label), multiline: false)),
            is_array($body['poll_options'] ?? null) ? array_values($body['poll_options']) : [],
        ), static fn (string $label): bool => $label !== ''));

        $existing = [];
        foreach (is_array($body['poll_existing'] ?? null) ? $body['poll_existing'] : [] as $id => $label) {
            $label = Str::squish(Str::clean(self::string($label), multiline: false));
            if ($label !== '' && in_array((int) $id, $currentOptionIds, true)) {
                $existing[(int) $id] = $label;
            }
        }

        if ($optional && !$editing && $question === '' && $newOptions === []) {
            return null;
        }

        $errors = [];
        $labels = [...array_values($existing), ...$newOptions];
        if ($question === '') {
            $errors['poll_question'] = self::t('polls.error_question');
        } elseif (mb_strlen($question) > self::QUESTION_LENGTH) {
            $errors['poll_question'] = self::t('validation.max_length', ['max' => self::QUESTION_LENGTH]);
        }

        if (count($labels) < 2) {
            $errors['poll_options'] = self::t('polls.error_options_min');
        } elseif (count($labels) > self::MAX_OPTIONS) {
            $errors['poll_options'] = self::t('polls.error_options_max', ['max' => self::MAX_OPTIONS]);
        } elseif (array_any($labels, static fn (string $label): bool => mb_strlen($label) > self::OPTION_LENGTH)) {
            $errors['poll_options'] = self::t('polls.error_option_length', ['max' => self::OPTION_LENGTH]);
        } elseif (count(array_unique(array_map(mb_strtolower(...), $labels))) !== count($labels)) {
            $errors['poll_options'] = self::t('polls.error_option_duplicate');
        }

        $maxChoices = 1;
        if (self::bool($body['poll_multiple'] ?? null)) {
            $raw = trim(self::string($body['poll_max_choices'] ?? ''));
            $maxChoices = $raw === '' ? 0 : (ctype_digit($raw) ? (int) $raw : -1);
            if ($maxChoices < 0 || $maxChoices > count($labels)) {
                $errors['poll_max_choices'] = self::t('polls.error_max_choices', ['max' => max(2, count($labels))]);
            }
        }

        $rawDays = trim(self::string($body['poll_close_days'] ?? ''));
        $closeInDays = $rawDays === '' ? ($editing ? null : 0) : (ctype_digit($rawDays) ? (int) $rawDays : -1);
        if ($closeInDays !== null && ($closeInDays < 0 || $closeInDays > self::MAX_DAYS)) {
            $errors['poll_close_days'] = self::t('polls.error_close_days', ['max' => self::MAX_DAYS]);
        }

        if ($errors !== []) {
            throw new ValidationException($errors, self::oldInput($body));
        }

        return new PollInput(
            question: $question,
            newOptions: $newOptions,
            existingOptions: $existing,
            maxChoices: $maxChoices,
            changeVote: self::bool($body['poll_change_vote'] ?? null),
            results: PollResults::tryFrom(self::string($body['poll_results'] ?? '')) ?? PollResults::Always,
            closeInDays: $closeInDays,
        );
    }

    /**
     * The submitted form, minus anything that is not a plain field, so the
     * form can be shown again with the member's input.
     *
     * @param array<array-key, mixed> $body
     * @return array<string, mixed>
     */
    private static function oldInput(array $body): array
    {
        $old = [];
        foreach ($body as $name => $value) {
            if (is_string($name) && $name !== '_token' && (is_scalar($value) || is_array($value))) {
                $old[$name] = $value;
            }
        }
        return $old;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function bool(mixed $value): bool
    {
        return in_array($value, ['1', 'on', 'true', 1, true], true);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function t(string $key, array $arguments = []): string
    {
        return Runtime::translator()->get($key, $arguments);
    }
}
