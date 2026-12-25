<?php

declare(strict_types=1);

namespace Inferno\Warning;

use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\View\Runtime;

/**
 * What administrators set up for warnings: prepared reasons (presets), and
 * the steps that restrict a member as their active points add up.
 */
final readonly class WarningRules
{
    public const int MAX_TITLE = 255;
    public const int MAX_MESSAGE = 2000;
    public const int MAX_STEP_POINTS = 1000;
    public const int MAX_DAYS = 3650;

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /**
     * @return list<WarningPreset> in their order
     */
    public function presets(): array
    {
        return array_map(WarningPreset::fromRow(...), $this->db->select('SELECT * FROM warning_presets ORDER BY display_order, title, id'));
    }

    public function preset(int $id): ?WarningPreset
    {
        $row = $id > 0 ? $this->db->first('SELECT * FROM warning_presets WHERE id = ?', [$id]) : null;
        return $row === null ? null : WarningPreset::fromRow($row);
    }

    /**
     * Adds a preset (null) or changes one; returns its id.
     *
     * @param array{title: string, points: int, expiryDays: int, memberMessage: string, displayOrder: int} $input
     */
    public function savePreset(?WarningPreset $preset, array $input): int
    {
        $values = [
            'title' => $input['title'],
            'points' => clamp($input['points'], 0, WarningService::MAX_POINTS),
            'expiry_days' => clamp($input['expiryDays'], 0, self::MAX_DAYS),
            'member_message' => $input['memberMessage'] === '' ? null : $input['memberMessage'],
            'display_order' => $input['displayOrder'],
        ];
        if ($preset === null) {
            return $this->db->insert('warning_presets', $values + ['created_at' => $this->clock->timestamp()]);
        }
        $this->db->update('warning_presets', $values, ['id' => $preset->id]);
        return $preset->id;
    }

    /** Warnings given with it keep their reason, points and expiry. */
    public function deletePreset(WarningPreset $preset): void
    {
        $this->db->delete('warning_presets', ['id' => $preset->id]);
    }

    /**
     * @return list<WarningStep> lowest points first; at the same points, holds before bans
     */
    public function steps(): array
    {
        return array_map(WarningStep::fromRow(...), $this->db->select('SELECT * FROM warning_steps ORDER BY points, action DESC, id'));
    }

    public function step(int $id): ?WarningStep
    {
        $row = $this->db->first('SELECT * FROM warning_steps WHERE id = ?', [$id]);
        return $row === null ? null : WarningStep::fromRow($row);
    }

    /**
     * @throws ValidationException
     */
    public function addStep(int $points, string $action, string $duration, int $days): int
    {
        $t = Runtime::translator();
        if ($points < 1 || $points > self::MAX_STEP_POINTS) {
            throw new ValidationException(['points' => $t->get('warnings.step_error_points', ['max' => self::MAX_STEP_POINTS])]);
        }
        if (!in_array($action, WarningStep::ACTIONS, true)) {
            throw new ValidationException(['action' => $t->get('warnings.step_error_action')]);
        }
        if (!in_array($duration, WarningStep::DURATIONS, true) || ($action === 'ban' && $duration === 'points')) {
            throw new ValidationException(['duration' => $t->get('warnings.step_error_ban_points')]);
        }
        if ($duration === 'days' && ($days < 1 || $days > self::MAX_DAYS)) {
            throw new ValidationException(['days' => $t->get('warnings.step_error_days', ['max' => self::MAX_DAYS])]);
        }
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM warning_steps WHERE points = ? AND action = ?', [$points, $action]) > 0) {
            throw new ValidationException(['points' => $t->get('warnings.step_error_taken', ['points' => $points])]);
        }
        return $this->db->insert('warning_steps', [
            'points' => $points,
            'action' => $action,
            'duration' => $duration,
            'days' => $duration === 'days' ? $days : 0,
            'created_at' => $this->clock->timestamp(),
        ]);
    }

    /** Restrictions the step already placed stay until they end or are lifted. */
    public function deleteStep(WarningStep $step): void
    {
        $this->db->delete('warning_steps', ['id' => $step->id]);
    }

    /**
     * The steps a member reaches going from one number of active points to a higher one.
     *
     * @return list<WarningStep>
     */
    public function reached(int $before, int $after): array
    {
        return array_values(array_filter($this->steps(), static fn (WarningStep $s): bool => $s->points > $before && $s->points <= $after));
    }

    /** The lowest number of points at which a hold lasting as long as the points applies, or 0 for none. */
    public function holdWhilePointsFrom(): int
    {
        return (int) $this->db->scalar("SELECT MIN(points) FROM warning_steps WHERE action = 'hold' AND duration = 'points'");
    }
}
