<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

/**
 * Small facts the board records about itself (when maintenance last ran),
 * stored in the database so that every web server sees the same.
 */
final readonly class SystemState
{
    public const string CRON_FINISHED_AT = 'cron.finished_at';
    public const string CRON_DURATION_MS = 'cron.duration_ms';
    /** When visits last ran the background tasks (TasksByVisits). */
    public const string VISIT_FINISHED_AT = 'cron.visit_finished_at';
    /** When the mail server last took a test e-mail; gone once one fails. */
    public const string MAIL_ACCEPTED_AT = 'mail.accepted_at';

    public function __construct(private Connection $db, private Clock $clock)
    {
    }

    public function get(string $name): ?string
    {
        $value = $this->db->scalar('SELECT value FROM system_state WHERE name = ?', [$name]);
        return $value === null || $value === false ? null : (string) $value;
    }

    /**
     * Several facts at once.
     *
     * @return array<string, string> those that are recorded, by name
     */
    public function values(string ...$names): array
    {
        $values = [];
        foreach ($this->db->select('SELECT name, value FROM system_state WHERE name IN (?)', [array_values($names)]) as $row) {
            $values[(string) $row['name']] = (string) $row['value'];
        }
        return $values;
    }

    public function set(string $name, string $value): void
    {
        $this->db->upsert('system_state', ['name' => $name, 'value' => $value, 'updated_at' => $this->clock->timestamp()], ['name']);
    }

    public function forget(string $name): void
    {
        $this->db->execute('DELETE FROM system_state WHERE name = ?', [$name]);
    }
}
