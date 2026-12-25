<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Closing the board for maintenance without stopping the server. While it is
 * closed only administrators and the groups allowed to use a closed board
 * (moderators by default) get in; everyone else gets 503 with Retry-After and
 * the administrators' message, with when the board expects to reopen when
 * someone knows. Signing in stays possible, so staff can get in, and
 * background tasks keep running. The expected end is an estimate shown to
 * visitors: the board does not reopen by itself.
 *
 * @phpstan-import-type Change from Changes
 */
final readonly class MaintenanceMode
{
    /** Expected durations offered when closing the board, in minutes. */
    public const array DURATIONS = [15, 30, 60, 120, 240, 480, 1440];
    public const int MAX_MESSAGE = 1000;
    /** Retry-After when nobody knows how long it takes. */
    private const int DEFAULT_RETRY = 600;

    public function __construct(private Settings $settings, private Clock $clock)
    {
    }

    public function isOn(): bool
    {
        return $this->settings->bool(Setting::BoardClosed);
    }

    /** The administrators' message, or '' for the standard one in each visitor's language. */
    public function message(): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $this->settings->string(Setting::BoardClosedMessage)));
    }

    /** When the board expects to reopen, or null when nobody said. It may lie in the past. */
    public function reopensAt(): ?int
    {
        $at = $this->settings->int(Setting::BoardReopensAt);
        return $at > 0 ? $at : null;
    }

    /** Seconds for Retry-After: until the expected end (at least a minute, at most a day), or ten minutes. */
    public function retryAfter(): int
    {
        $left = ($this->reopensAt() ?? 0) - $this->clock->timestamp();
        // Without an expected end, or with one already past, nobody knows: a moderate default.
        return $left <= 0 ? self::DEFAULT_RETRY : max(60, min(86_400, $left));
    }

    /**
     * Whether this visitor may use the board while it is closed. Staff whose
     * rights wait for two-step verification may too: they must reach the page
     * where they set it up, or a closed board would keep its administrators out.
     */
    public function mayUse(Visitor $visitor): bool
    {
        return $visitor->can(Permission::AdminAccess) || $visitor->can(Permission::UseClosedBoard) || $visitor->staffRightsWaiting;
    }

    /**
     * Opens or closes the board.
     *
     * @param int|'keep'|'none' $duration minutes from now; 'keep' leaves the current estimate, 'none' removes it
     * @return list<Change> what changed, for the admin log
     */
    public function set(bool $closed, string $message, int|string $duration): array
    {
        $before = $this->snapshot();
        $reopensAt = 0;
        if ($closed && is_int($duration)) {
            $reopensAt = $this->clock->timestamp() + 60 * max(1, min(10_080, $duration));
        } elseif ($closed && $duration === 'keep' && $before['closed']) {
            $reopensAt = $this->reopensAt() ?? 0;
        }
        $this->settings->save([
            Setting::BoardClosed->value => $closed,
            Setting::BoardClosedMessage->value => mb_substr(trim($message), 0, self::MAX_MESSAGE),
            Setting::BoardReopensAt->value => $reopensAt,
        ]);
        return Changes::between($before, $this->snapshot());
    }

    /**
     * @return array{closed: bool, message: string, reopens_at: ?string}
     */
    private function snapshot(): array
    {
        $at = $this->reopensAt();
        return [
            'closed' => $this->isOn(),
            'message' => $this->message(),
            'reopens_at' => $at === null ? null : gmdate('Y-m-d H:i', $at) . ' UTC',
        ];
    }
}
