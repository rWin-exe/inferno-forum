<?php

declare(strict_types=1);

namespace Inferno\Mail;

use Inferno\Kernel\Clock;
use Inferno\Support\Value;
use Inferno\System\SystemState;

/**
 * Takes in the e-mails that came back: from a mailbox the board looks into
 * every few minutes, or one by one from the mail server (bin/inferno
 * mail:bounce).
 *
 * In the mailbox, the board deletes only what it recognised as one of its
 * own that came back. Everything else stays where it is, in case somebody
 * uses the mailbox for other mail as well.
 */
final readonly class BounceCollector
{
    /** How the last look into the mailbox went, and which messages in it the board has seen. */
    public const string STATE = 'mail.returned';
    private const int PAUSE_SECONDS = 600;
    /** Messages read in one go; the rest waits for the next. */
    private const int MAX_MESSAGES = 200;
    /** Messages remembered as none of the board's; what is beyond that is looked at again. */
    private const int MAX_SEEN = 3000;

    public function __construct(
        private ?Mailbox $mailbox,
        private MailLog $log,
        private SystemState $state,
        private Clock $clock,
    ) {
    }

    /** Whether the board has a mailbox to look into. */
    public function hasMailbox(): bool
    {
        return $this->mailbox !== null;
    }

    /** One returned e-mail; false when it is none of the board's. */
    public function take(string $raw): bool
    {
        $bounce = BounceReader::read($raw);
        return $bounce !== null && $this->log->returned($bounce);
    }

    /**
     * Looks into the mailbox, unless that was only just done.
     *
     * @return int how many of the board's e-mails had come back
     * @throws MailException when the mailbox cannot be read; the system page says so as well
     */
    public function collect(bool $now = false): int
    {
        $last = $this->last();
        $at = $this->clock->timestamp();
        if ($this->mailbox === null || (!$now && $last !== null && $last['at'] > $at - self::PAUSE_SECONDS)) {
            return 0;
        }
        $seen = $last === null ? [] : array_fill_keys($last['seen'], true);
        $left = [];
        $count = $read = 0;
        try {
            foreach (array_keys($this->mailbox->messages()) as $id) {
                // Some mailboxes number their messages; as array keys those are integers.
                $id = (string) $id;
                $mark = hash('xxh64', $id);
                if (isset($seen[$mark])) {
                    $left[] = $mark;
                    continue;
                }
                if ($read === self::MAX_MESSAGES) {
                    break;
                }
                $read++;
                $raw = $this->mailbox->read($id);
                if ($raw !== null && $this->take($raw)) {
                    $this->mailbox->delete($id);
                    $count++;
                } else {
                    $left[] = $mark;
                }
            }
            $this->mailbox->close();
        } catch (MailException $e) {
            $this->remember($at, $last['seen'] ?? [], $e->getMessage());
            throw $e;
        }
        $this->remember($at, array_slice($left, -self::MAX_SEEN));
        return $count;
    }

    /**
     * @return array{at: int, error: string, seen: list<string>}|null null when the board has not looked yet
     */
    public function last(): ?array
    {
        $stored = json_decode($this->state->get(self::STATE) ?? '', true);
        return is_array($stored) ? ['at' => Value::int($stored['at'] ?? null), 'error' => Value::string($stored['error'] ?? null), 'seen' => Value::strings($stored['seen'] ?? null)] : null;
    }

    /** @param list<string> $seen */
    private function remember(int $at, array $seen, string $error = ''): void
    {
        $this->state->set(self::STATE, json_encode(['at' => $at, 'error' => mb_substr(mb_scrub($error), 0, 300), 'seen' => $seen], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
