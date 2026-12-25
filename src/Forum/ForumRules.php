<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\View\Runtime;

/**
 * A forum's own rules, shown above its threads and when writing there. A
 * forum can ask members to accept them before their first message in it,
 * and again after a change its administrators call substantial (a new
 * version). What a member accepted, and when, is kept per forum.
 */
final readonly class ForumRules
{
    public function __construct(private Connection $db, private Clock $clock)
    {
    }

    /** Whether the forum has rules to be accepted before a first message there. */
    public static function wantConsent(Node $node): bool
    {
        return $node->rulesAck && $node->rulesVersion > 0 && $node->rules !== '';
    }

    /** Whether the member has yet to accept this forum's current rules before writing there. */
    public function mustAccept(Visitor $visitor, Node $node): bool
    {
        if (!self::wantConsent($node) || $visitor->isGuest) {
            return false;
        }
        $accepted = $this->db->scalar('SELECT version FROM node_rule_acceptances WHERE user_id = ? AND node_id = ?', [$visitor->id, $node->id]);
        return (int) $accepted < $node->rulesVersion;
    }

    /**
     * Before a message is saved: refuses it while the rules wait to be
     * accepted and the member did not tick the box, and records the consent
     * when they did.
     *
     * @throws ValidationException naming the field accept_rules
     */
    public function confirm(Visitor $visitor, Node $node, bool $consent): void
    {
        if (!$this->mustAccept($visitor, $node)) {
            return;
        }
        if (!$consent) {
            throw self::consentMissing($node);
        }
        $this->db->upsert(
            'node_rule_acceptances',
            ['user_id' => $visitor->id, 'node_id' => $node->id, 'version' => $node->rulesVersion, 'accepted_at' => $this->clock->timestamp()],
            ['user_id', 'node_id'],
        );
    }

    public static function consentMissing(Node $node): ValidationException
    {
        return new ValidationException(['accept_rules' => Runtime::translator()->get('forum.rules_accept_required', ['forum' => $node->title])]);
    }
}
