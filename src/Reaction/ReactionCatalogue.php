<?php

declare(strict_types=1);

namespace Inferno\Reaction;

use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\I18n\Translator;
use Inferno\Queue\Handlers\RescoreReaction;
use Inferno\Queue\JobQueue;

/**
 * The reactions members can give, as administrators manage them: added,
 * renamed, weighted, put in order, retired and offered again. A retired
 * reaction stays on the posts that have it; only a reaction nobody has
 * given can be deleted.
 *
 * A reaction's weight is its score per use: posts and their authors are
 * rescored in the background after a change, from the reactions as they
 * are then, so a rescore that runs late or twice is still right.
 */
final readonly class ReactionCatalogue
{
    /** Reactions offered at once: the picker has to stay quick to use. */
    public const int MAX_ACTIVE = 20;
    public const int MAX_TITLE = 40;
    /** Code points of one emoji with its modifiers (a family or a flag with tags is 7). */
    private const int MAX_EMOJI = 16;
    private const int BATCH = 500;

    public function __construct(
        private Connection $db,
        private ReactionRepository $reactions,
        private JobQueue $queue,
        private Translator $translator,
        private ContentTranslations $translations,
    ) {
    }

    /**
     * How often each reaction was given.
     *
     * @return array<int, int> reaction id => uses
     */
    public function usage(): array
    {
        return array_map(intval(...), $this->db->intPairs('SELECT reaction_id, COUNT(*) FROM post_reactions GROUP BY reaction_id'));
    }

    /**
     * @param array{title: string, emoji: string, weight: string, displayOrder: int} $input
     */
    public function create(array $input): int
    {
        $this->check($input, null);
        if (count($this->reactions->active()) >= self::MAX_ACTIVE) {
            throw new ValidationException(['title' => $this->translator->get('reactions.too_many', ['max' => self::MAX_ACTIVE])]);
        }
        $id = $this->db->insert('reactions', [
            'title' => $input['title'],
            'emoji' => $input['emoji'],
            'score' => Reaction::WEIGHTS[$input['weight']],
            'display_order' => $input['displayOrder'],
            'is_active' => true,
            'phrase' => '',
        ]);
        $this->reactions->forget();
        return $id;
    }

    /**
     * Renaming a built-in reaction gives it the name as written, in every
     * language. Returns whether its weight changed (posts are then
     * rescored in the background).
     *
     * @param array{title: string, emoji: string, weight: string, displayOrder: int} $input
     */
    public function update(Reaction $reaction, array $input): bool
    {
        $this->check($input, $reaction->id);
        $score = Reaction::WEIGHTS[$input['weight']];
        $this->db->update('reactions', [
            'title' => $input['title'],
            'emoji' => $input['emoji'],
            'score' => $score,
            'display_order' => $input['displayOrder'],
            'phrase' => $input['title'] === $reaction->title ? $reaction->phrase : '',
        ], ['id' => $reaction->id]);
        $this->reactions->forget();
        if ($score === $reaction->score) {
            return false;
        }
        RescoreReaction::queue($this->queue, $reaction->id);
        return true;
    }

    /** Retires a reaction (it stays on posts but can't be given) or offers it again. */
    public function setActive(Reaction $reaction, bool $active): void
    {
        if ($reaction->isActive === $active) {
            return;
        }
        $offered = count($this->reactions->active());
        if (!$active && $offered <= 1) {
            throw new ValidationException(['reaction' => $this->translator->get('reactions.keep_one')]);
        }
        if ($active && $offered >= self::MAX_ACTIVE) {
            throw new ValidationException(['reaction' => $this->translator->get('reactions.too_many', ['max' => self::MAX_ACTIVE])]);
        }
        $this->db->update('reactions', ['is_active' => $active], ['id' => $reaction->id]);
        $this->reactions->forget();
    }

    /** Deletes a reaction nobody has given; one in use can only be retired. */
    public function delete(Reaction $reaction): void
    {
        if ($this->db->scalar('SELECT 1 FROM post_reactions WHERE reaction_id = ? LIMIT 1', [$reaction->id]) !== null) {
            throw new ValidationException(['reaction' => $this->translator->get('reactions.in_use')]);
        }
        if ($reaction->isActive && count($this->reactions->active()) <= 1) {
            throw new ValidationException(['reaction' => $this->translator->get('reactions.keep_one')]);
        }
        $this->db->delete('reactions', ['id' => $reaction->id]);
        $this->translations->forget(Translatable::Reaction, [$reaction->id]);
        $this->reactions->forget();
    }

    /**
     * Rescores the posts that have a reaction, and their authors, from the
     * reactions as they are now. Returns the posts rescored.
     */
    public function rescore(int $reactionId): int
    {
        $count = 0;
        foreach (['posts' => 'post_id', 'users' => 'post_user_id'] as $table => $column) {
            $last = 0;
            while (true) {
                $ids = array_map(intval(...), $this->db->column(
                    "SELECT DISTINCT {$column} FROM post_reactions WHERE reaction_id = ? AND {$column} > ? ORDER BY {$column} LIMIT " . self::BATCH,
                    [$reactionId, $last],
                ));
                if ($ids === []) {
                    break;
                }
                $last = $ids[array_key_last($ids)];
                $this->db->execute(
                    "UPDATE {$table} SET reaction_score = COALESCE((SELECT SUM(r.score) FROM post_reactions pr INNER JOIN reactions r ON r.id = pr.reaction_id
                     WHERE pr.{$column} = {$table}.id), 0) WHERE id IN (?)",
                    [$ids],
                );
                if ($table === 'posts') {
                    $count += count($ids);
                }
            }
        }
        return $count;
    }

    /** One emoji: a single character as people see it, that is (or starts with) a pictograph, a flag or a keycap. */
    public static function isOneEmoji(string $text): bool
    {
        return mb_strlen($text) <= self::MAX_EMOJI
            // Not \X of a regular expression: older PCRE2 (10.42, for one) takes emoji in a row for one.
            && grapheme_strlen($text) === 1
            && preg_match('/\p{Extended_Pictographic}|\p{Regional_Indicator}|\x{20E3}/u', $text) === 1;
    }

    /**
     * @param array{title: string, emoji: string, weight: string, displayOrder: int} $input
     */
    private function check(array $input, ?int $exceptId): void
    {
        if (!self::isOneEmoji($input['emoji'])) {
            throw new ValidationException(['emoji' => $this->translator->get('reactions.one_emoji')]);
        }
        // "❤" and "❤️" look the same: the variation selector aside.
        $wanted = str_replace("\u{FE0F}", '', $input['emoji']);
        $taken = array_find($this->reactions->all(), static fn (Reaction $r): bool => $r->id !== $exceptId && str_replace("\u{FE0F}", '', $r->emoji) === $wanted);
        if ($taken !== null) {
            throw new ValidationException(['emoji' => $this->translator->get('reactions.emoji_taken', ['name' => $taken->name($this->translator)])]);
        }
    }
}
