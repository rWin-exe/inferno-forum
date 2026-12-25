<?php

declare(strict_types=1);

namespace Inferno\Legal;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Forum\MessageRenderer;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Support\Value;
use Inferno\User\User;
use Inferno\View\Runtime;
use Time\Duration;

/**
 * The board's terms and privacy policy. Every change is published as a new
 * version; a version marked as needing acceptance must be accepted by each
 * member before they continue, and each acceptance is recorded.
 */
final readonly class LegalService
{
    private const string CACHE_KEY = 'legal.current';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Cache $cache,
        private MessageRenderer $renderer,
    ) {
    }

    /**
     * The current version of each document that has been published.
     *
     * @return array<string, LegalDocument> kind => document
     */
    public function current(): array
    {
        $rows = $this->cache->remember(self::CACHE_KEY, Duration::fromHours(1), fn (): array => $this->db->keyed(
            'SELECT d.kind, d.* FROM legal_documents d
             INNER JOIN (SELECT kind, MAX(version) AS version FROM legal_documents GROUP BY kind) m ON m.kind = d.kind AND m.version = d.version',
        ));
        $version = $this->renderer->version();
        $stale = false;
        foreach ($rows as $kind => $row) {
            if ((int) ($row['render_version'] ?? 0) !== $version) {
                // Rendered before the rendering changed (an upgrade, or how images from other sites are shown).
                $row['body_html'] = $this->renderer->render((string) $row['body'])->html;
                $row['render_version'] = $version;
                $this->db->update('legal_documents', ['body_html' => $row['body_html'], 'render_version' => $version], ['id' => (int) $row['id']]);
                $rows[$kind] = $row;
                $stale = true;
            }
        }
        if ($stale) {
            $this->cache->delete(self::CACHE_KEY);
        }
        $documents = [];
        foreach ($rows as $kind => $row) {
            $documents[(string) $kind] = LegalDocument::fromRow($row);
        }
        return $documents;
    }

    public function find(LegalKind $kind): ?LegalDocument
    {
        return $this->current()[$kind->value] ?? null;
    }

    /**
     * The newest version of each document that members must have accepted.
     *
     * @return array<string, int> kind => version
     */
    public function requiredVersions(): array
    {
        return $this->cache->remember(self::CACHE_KEY . '.required', Duration::fromHours(1), function (): array {
            $versions = [];
            foreach ($this->db->pairs('SELECT kind, MAX(version) FROM legal_documents WHERE requires_acceptance = 1 GROUP BY kind') as $kind => $version) {
                $versions[(string) $kind] = (int) $version;
            }
            return $versions;
        });
    }

    /**
     * The documents the member still has to accept.
     *
     * @return list<LegalKind>
     */
    public function pendingFor(User $user): array
    {
        $required = $this->requiredVersions();
        return array_values(array_filter(
            LegalKind::cases(),
            static fn (LegalKind $kind): bool => $user->acceptedVersion($kind) < ($required[$kind->value] ?? 0),
        ));
    }

    /**
     * Whether the versions a form showed (kind => version, from its hidden
     * fields) are the current ones: a version published while the member was
     * reading is not accepted unseen.
     */
    public function shownAreCurrent(mixed $shown): bool
    {
        $shown = is_array($shown) ? $shown : [];
        foreach ($this->current() as $kind => $document) {
            if (Value::int($shown[$kind] ?? null) !== $document->version) {
                return false;
            }
        }
        return true;
    }

    /**
     * Records that the member accepts the current version of every published
     * document (check shownAreCurrent() first).
     *
     * @param string $source where: registration, provider, prompt, or published (an administrator who published the version)
     */
    public function accept(User $user, string $source): void
    {
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($user, $now, $source): void {
            foreach ($this->current() as $document) {
                $db->insertIgnore('legal_acceptances', [
                    'user_id' => $user->id,
                    'kind' => $document->kind->value,
                    'version' => $document->version,
                    'accepted_at' => $now,
                    'source' => $source,
                ], ['user_id', 'kind', 'version']);
                $db->update('users', [$document->kind->userColumn() => $document->version], ['id' => $user->id]);
            }
        });
    }

    /**
     * Publishes a new version. Without $requireAcceptance members are not
     * asked again (for corrections that change nothing of substance).
     */
    public function publish(Visitor $admin, LegalKind $kind, string $body, bool $requireAcceptance, string $changeNote = ''): LegalDocument
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        $changeNote = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $changeNote)), 0, 500);
        if ($body === '' || mb_strlen($body) > 200_000) {
            throw new ValidationException([$kind->value . '_body' => Runtime::translator()->get('legal.error_body')]);
        }
        $id = $this->db->transaction(function (Connection $db) use ($admin, $kind, $body, $requireAcceptance, $changeNote): int {
            $version = (int) $db->scalar('SELECT COALESCE(MAX(version), 0) FROM legal_documents WHERE kind = ?', [$kind->value]) + 1;
            return $db->insert('legal_documents', [
                'kind' => $kind->value,
                'version' => $version,
                'body' => $body,
                'body_html' => $this->renderer->render($body)->html,
                'render_version' => $this->renderer->version(),
                'requires_acceptance' => $requireAcceptance,
                'change_note' => $changeNote,
                'published_by_user_id' => $admin->id,
                'published_at' => $this->clock->timestamp(),
            ]);
        });
        $this->forget();
        // Whoever publishes a version has read it.
        if ($admin->user !== null) {
            $this->accept($admin->user, 'published');
        }
        return LegalDocument::fromRow($this->db->first('SELECT * FROM legal_documents WHERE id = ?', [$id]) ?? throw new \LogicException('Document vanished.'));
    }

    /**
     * @return list<LegalDocument> newest first
     */
    public function history(LegalKind $kind, int $limit = 20): array
    {
        return array_map(LegalDocument::fromRow(...), $this->db->select(
            'SELECT * FROM legal_documents WHERE kind = ? ORDER BY version DESC LIMIT ' . max(1, $limit),
            [$kind->value],
        ));
    }

    /** One version of a document, current or earlier, or null. */
    public function version(LegalKind $kind, int $version): ?LegalDocument
    {
        $row = $this->db->first('SELECT * FROM legal_documents WHERE kind = ? AND version = ?', [$kind->value, $version]);
        return $row === null ? null : LegalDocument::fromRow($row);
    }

    /**
     * How many members accepted each version, version => count.
     *
     * @return array<int, int>
     */
    public function acceptanceCounts(LegalKind $kind): array
    {
        $counts = [];
        foreach ($this->db->select('SELECT version, COUNT(*) AS members FROM legal_acceptances WHERE kind = ? GROUP BY version', [$kind->value]) as $row) {
            $counts[(int) $row['version']] = (int) $row['members'];
        }
        return $counts;
    }

    /** When the member accepted this version (0: not yet). */
    public function acceptedAt(int $userId, LegalKind $kind, int $version): int
    {
        return (int) $this->db->scalar('SELECT accepted_at FROM legal_acceptances WHERE user_id = ? AND kind = ? AND version = ?', [$userId, $kind->value, $version]);
    }

    public function forget(): void
    {
        $this->cache->delete(self::CACHE_KEY);
        $this->cache->delete(self::CACHE_KEY . '.required');
    }
}
