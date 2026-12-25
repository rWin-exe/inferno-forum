<?php

declare(strict_types=1);

namespace Inferno\Privacy;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Removes IP addresses once they are older than the board keeps them: from
 * posts (also those scheduled or written before signing in), conversation
 * messages, profile posts, the staff logs, contact messages and waiting
 * registrations, and the sign-in history and blocks on registering as a
 * whole. Run daily by cron; 0 days keeps addresses indefinitely.
 */
final readonly class IpRetention
{
    private const int BATCH = 1000;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
    ) {
    }

    /** @return int records changed */
    public function prune(): int
    {
        $days = $this->settings->int(Setting::IpRetentionDays);
        if ($days === 0) {
            return 0;
        }
        $cutoff = $this->clock->timestamp() - $days * 86_400;
        $count = 0;
        foreach (['posts', 'conversation_messages', 'profile_posts', 'scheduled_threads', 'early_posts', 'moderation_log', 'admin_log', 'contact_messages'] as $table) {
            $count += $this->blank($table, $cutoff);
        }
        $count += $this->db->execute("UPDATE registration_requests SET ip = '' WHERE ip <> '' AND created_at < ?", [$cutoff]);
        $count += $this->db->execute('DELETE FROM registration_blocks WHERE created_at < ?', [$cutoff]);
        return $count + $this->db->execute('DELETE FROM login_log WHERE created_at < ?', [$cutoff]);
    }

    private function blank(string $table, int $cutoff): int
    {
        $count = 0;
        do {
            $ids = $this->db->column("SELECT id FROM {$table} WHERE ip <> '' AND created_at < ? ORDER BY id LIMIT " . self::BATCH, [$cutoff]);
            if ($ids !== []) {
                $count += $this->db->execute("UPDATE {$table} SET ip = '' WHERE id IN (?)", [$ids]);
            }
        } while (count($ids) === self::BATCH);
        return $count;
    }
}
