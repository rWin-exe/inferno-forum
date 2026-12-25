<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Database\Connection;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;

/**
 * Titles by message count ("Newcomer" from 0, "Regular" from 100 …) for
 * members without a title of their own, in groups that use the ladder.
 */
final readonly class TitleLadder
{
    public const int MAX_STEPS = 30;
    public const int MAX_MESSAGES = 10_000_000;
    public const int TITLE_MAX = 100;

    /**
     * The title a member's group gives them, for a query that joins `users u`
     * and `user_groups g`: the highest step of the ladder the member's message
     * count reaches when the group uses the ladder, else the group's title.
     */
    public const string SQL = '(COALESCE(CASE WHEN g.ladder_titles = 1 THEN (SELECT tl.title FROM title_ladder tl WHERE tl.min_messages <= u.message_count ORDER BY tl.min_messages DESC LIMIT 1) END, g.user_title))';

    public function __construct(
        private Connection $db,
        private ContentTranslations $translations,
    ) {
    }

    /**
     * @return list<array{min_messages: int, title: string}>
     */
    public function steps(): array
    {
        return array_map(
            static fn (array $row): array => ['min_messages' => (int) $row['min_messages'], 'title' => (string) $row['title']],
            $this->db->select('SELECT min_messages, title FROM title_ladder ORDER BY min_messages'),
        );
    }

    /**
     * @param list<array{min_messages: int, title: string}> $steps checked by the caller: unique counts, titles not empty
     */
    public function replace(array $steps): void
    {
        $before = array_column($this->steps(), 'title', 'min_messages');
        $after = array_column($steps, 'title', 'min_messages');
        $this->db->transaction(function (Connection $db) use ($steps, $before, $after): void {
            $db->execute('DELETE FROM title_ladder');
            foreach ($steps as $step) {
                $db->insert('title_ladder', $step, idColumn: null);
            }
            // A title that moved to another count keeps its translations.
            foreach (array_diff_key($before, $after) as $count => $title) {
                $moved = array_search($title, array_diff_key($after, $before), true);
                $this->translations->forget(Translatable::Title, $moved === false ? [$count] : [$moved]);
                if ($moved !== false) {
                    $db->update('content_translations', ['content_id' => $moved], ['content_type' => Translatable::Title->value, 'content_id' => $count]);
                }
            }
        });
        $this->translations->refresh();
    }

    /**
     * The ladder as one line of text, for the administration log.
     *
     * @param list<array{min_messages: int, title: string}> $steps
     */
    public static function describe(array $steps): string
    {
        return implode(' · ', array_map(static fn (array $s): string => $s['min_messages'] . ': ' . $s['title'], $steps));
    }
}
