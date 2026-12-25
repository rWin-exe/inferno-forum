<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Contact\ContactService;
use Inferno\Permission\Permission;
use Inferno\Report\ReportService;
use Inferno\Support\Value;
use Time\Duration;

/**
 * How much work waits for a member of the team, for the badge in the page
 * header: open reports they may see, content waiting for approval in their
 * forums, registrations and contact messages, counted only for what they may
 * do. Counted at most once a minute per member.
 */
final readonly class StaffWork
{
    private const int SECONDS = 60;

    public function __construct(
        private Cache $cache,
        private ApprovalQueue $approvals,
        private ReportService $reports,
        private RegistrationQueue $registrations,
        private ContactService $contact,
    ) {
    }

    public function count(Visitor $visitor): int
    {
        if ($visitor->isGuest || !$visitor->isModerator()) {
            return 0;
        }
        // Keyed by the rights as well, so that a change of them is counted afresh.
        $key = 'staff-work.' . $visitor->id . '.' . substr(hash('xxh128', $visitor->permissions->globalMask . json_encode($visitor->permissions->nodeMasks)), 0, 12);
        return Value::int($this->cache->remember($key, Duration::fromSeconds(self::SECONDS), fn (): int => $this->countNow($visitor)));
    }

    private function countNow(Visitor $visitor): int
    {
        $count = $this->reports->openCount($visitor) + $this->contact->count($visitor, 'open') + $this->approvals->counts($visitor)->total();
        if ($visitor->can(Permission::ModApproveRegistrations)) {
            $count += $this->registrations->count();
        }
        return $count;
    }
}
