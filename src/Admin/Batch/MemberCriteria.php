<?php

declare(strict_types=1);

namespace Inferno\Admin\Batch;

use Inferno\Support\Value;
use Inferno\User\UserState;

/**
 * Which members a batch change is for. Staff accounts and the one who
 * starts it are never among them (see BatchJobs). Days are kept as
 * timestamps; 0 means "any".
 */
final readonly class MemberCriteria
{
    /**
     * @param list<int> $groupIds in any of these groups, as primary or further group; empty for any
     * @param int $registeredFrom registered on or after (0: any)
     * @param int $registeredBefore registered before (0: any)
     * @param int $lastVisitBefore last seen before (0: any)
     * @param int|null $minMessages at least this many messages (null: any)
     * @param int|null $maxMessages at most this many messages (null: any)
     * @param bool $unconfirmed only accounts that never confirmed their e-mail address
     * @param string $emailDomain only addresses at this domain ('' for any)
     * @param bool|null $banned banned or not (null: either)
     */
    public function __construct(
        public array $groupIds = [],
        public int $registeredFrom = 0,
        public int $registeredBefore = 0,
        public int $lastVisitBefore = 0,
        public ?int $minMessages = null,
        public ?int $maxMessages = null,
        public bool $unconfirmed = false,
        public string $emailDomain = '',
        public ?bool $banned = null,
    ) {
    }

    /**
     * The SQL condition on users (alias u) and its parameters.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function where(): array
    {
        $where = ['u.state <> ?'];
        $params = [UserState::Disabled->value];
        if ($this->groupIds !== []) {
            $where[] = '(u.primary_group_id IN (?) OR u.id IN (SELECT user_id FROM user_group_members WHERE group_id IN (?)))';
            $params[] = $this->groupIds;
            $params[] = $this->groupIds;
        }
        foreach ([
            ['u.created_at >= ?', $this->registeredFrom],
            ['u.created_at < ?', $this->registeredBefore],
            ['u.last_activity_at < ?', $this->lastVisitBefore],
        ] as [$sql, $value]) {
            if ($value > 0) {
                $where[] = $sql;
                $params[] = $value;
            }
        }
        if ($this->minMessages !== null) {
            $where[] = 'u.message_count >= ?';
            $params[] = $this->minMessages;
        }
        if ($this->maxMessages !== null) {
            $where[] = 'u.message_count <= ?';
            $params[] = $this->maxMessages;
        }
        if ($this->unconfirmed) {
            $where[] = 'u.state = ?';
            $params[] = UserState::EmailPending->value;
        }
        if ($this->emailDomain !== '') {
            // Addresses are kept in lower case.
            $where[] = "u.email LIKE ? ESCAPE '!'";
            $params[] = '%@' . strtr(mb_strtolower($this->emailDomain), ['!' => '!!', '%' => '!%', '_' => '!_']);
        }
        if ($this->banned !== null) {
            $where[] = 'u.is_banned = ?';
            $params[] = $this->banned;
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'group_ids' => $this->groupIds, 'registered_from' => $this->registeredFrom, 'registered_before' => $this->registeredBefore,
            'last_visit_before' => $this->lastVisitBefore, 'min_messages' => $this->minMessages, 'max_messages' => $this->maxMessages,
            'unconfirmed' => $this->unconfirmed, 'email_domain' => $this->emailDomain, 'banned' => $this->banned,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            groupIds: Value::ints($data['group_ids'] ?? []),
            registeredFrom: Value::int($data['registered_from'] ?? 0),
            registeredBefore: Value::int($data['registered_before'] ?? 0),
            lastVisitBefore: Value::int($data['last_visit_before'] ?? 0),
            minMessages: isset($data['min_messages']) ? max(0, Value::int($data['min_messages'])) : null,
            maxMessages: isset($data['max_messages']) ? max(0, Value::int($data['max_messages'])) : null,
            unconfirmed: Value::bool($data['unconfirmed'] ?? false),
            emailDomain: Value::string($data['email_domain'] ?? ''),
            banned: isset($data['banned']) ? Value::bool($data['banned']) : null,
        );
    }
}
