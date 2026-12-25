<?php

declare(strict_types=1);

namespace Inferno\Trophy;

use Inferno\I18n\Translator;
use Inferno\Validation\Field;
use Inferno\Validation\ValidInput;

/**
 * What a member must have reached: minimum counts, a minimum membership age,
 * an avatar. Zero means "no requirement". All of it is read from the
 * member's row and an index on reactions, so a whole board is checked with
 * one query.
 */
final readonly class Criteria
{
    /** The minimums as the tables of trophies and promotions and the forms name them, with their name in phrases. */
    public const array MINIMUMS = [
        'min_messages' => 'messages',
        'min_threads' => 'threads',
        'min_reaction_score' => 'reaction_score',
        'min_reactions' => 'reactions',
        'min_mentions' => 'mentions',
        'min_solutions' => 'solutions',
        'min_days' => 'days',
        'min_trophy_points' => 'trophy_points',
    ];

    public function __construct(
        public int $messages = 0,
        public int $threads = 0,
        public int $reactionScore = 0,
        public int $solutions = 0,
        public int $days = 0,
        public int $trophyPoints = 0,
        public int $reactions = 0,
        public int $mentions = 0,
        public bool $avatar = false,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            messages: (int) ($row['min_messages'] ?? 0),
            threads: (int) ($row['min_threads'] ?? 0),
            reactionScore: (int) ($row['min_reaction_score'] ?? 0),
            solutions: (int) ($row['min_solutions'] ?? 0),
            days: (int) ($row['min_days'] ?? 0),
            trophyPoints: (int) ($row['min_trophy_points'] ?? 0),
            reactions: (int) ($row['min_reactions'] ?? 0),
            mentions: (int) ($row['min_mentions'] ?? 0),
            avatar: (bool) ($row['needs_avatar'] ?? false),
        );
    }

    /**
     * What the fields of the form (admin/_criteria.html) may hold.
     *
     * @return array<string, Field>
     */
    public static function rules(bool $withTrophyPoints): array
    {
        $rules = ['needs_avatar' => Field::bool()];
        foreach (array_keys(self::MINIMUMS) as $field) {
            if ($withTrophyPoints || $field !== 'min_trophy_points') {
                $rules[$field] = Field::int()->min(0)->max($field === 'min_days' ? 36_500 : 100_000_000)->default(0);
            }
        }
        return $rules;
    }

    public static function fromInput(ValidInput $input, bool $withTrophyPoints): self
    {
        return new self(
            messages: $input->int('min_messages'),
            threads: $input->int('min_threads'),
            reactionScore: $input->int('min_reaction_score'),
            solutions: $input->int('min_solutions'),
            days: $input->int('min_days'),
            trophyPoints: $withTrophyPoints ? $input->int('min_trophy_points') : 0,
            reactions: $input->int('min_reactions'),
            mentions: $input->int('min_mentions'),
            avatar: $input->bool('needs_avatar'),
        );
    }

    /**
     * @return array<string, int|bool>
     */
    public function toRow(bool $withTrophyPoints): array
    {
        $row = [
            'min_messages' => $this->messages,
            'min_threads' => $this->threads,
            'min_reaction_score' => $this->reactionScore,
            'min_reactions' => $this->reactions,
            'min_mentions' => $this->mentions,
            'min_solutions' => $this->solutions,
            'min_days' => $this->days,
            'needs_avatar' => $this->avatar,
        ];
        return $withTrophyPoints ? $row + ['min_trophy_points' => $this->trophyPoints] : $row;
    }

    /** Without any requirement, every member meets them. */
    public function isEmpty(): bool
    {
        return array_filter($this->toRow(withTrophyPoints: true)) === [];
    }

    /**
     * The condition on `users u` for members who meet the criteria (only
     * active, unbanned accounts ever do), with its bindings.
     *
     * @return array{0: string, 1: list<int>}
     */
    public function sql(int $now): array
    {
        $conditions = ["u.state = 'valid'", 'u.is_banned = 0'];
        $bindings = [];
        foreach ([
            'u.message_count' => $this->messages,
            'u.thread_count' => $this->threads,
            'u.reaction_score' => $this->reactionScore,
            'u.mention_count' => $this->mentions,
            'u.solution_count' => $this->solutions,
            'u.trophy_points' => $this->trophyPoints,
            // Reactions that lower the score are none to be rewarded for.
            '(SELECT COUNT(*) FROM post_reactions pr INNER JOIN reactions rn ON rn.id = pr.reaction_id WHERE pr.post_user_id = u.id AND rn.score >= 0)' => $this->reactions,
        ] as $value => $minimum) {
            if ($minimum > 0) {
                $conditions[] = "{$value} >= ?";
                $bindings[] = $minimum;
            }
        }
        if ($this->avatar) {
            $conditions[] = 'u.avatar_version > 0';
        }
        if ($this->days > 0) {
            $conditions[] = 'u.created_at <= ?';
            $bindings[] = $now - $this->days * 86_400;
        }
        return [implode(' AND ', $conditions), $bindings];
    }

    /**
     * The requirements as short phrases ("100 messages", "30 days as a member").
     *
     * @return list<string>
     */
    public function describe(Translator $translator): array
    {
        $parts = $this->avatar ? [$translator->get('trophies.criterion_avatar')] : [];
        $row = $this->toRow(withTrophyPoints: true);
        foreach (self::MINIMUMS as $column => $name) {
            if ($row[$column] > 0) {
                $parts[] = $translator->get('trophies.criterion_' . $name, ['count' => (int) $row[$column]]);
            }
        }
        return $parts;
    }
}
