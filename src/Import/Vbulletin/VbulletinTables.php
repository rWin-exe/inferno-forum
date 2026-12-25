<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

use Generator;
use Inferno\Import\SourceTables;

/** What both ways vBulletin keeps a forum's content have in common. */
abstract class VbulletinTables implements VbulletinContent
{
    public function __construct(protected readonly SourceTables $tables, protected readonly int $now)
    {
    }

    /** What a table calls the number of the post it is about. */
    abstract protected function postColumn(): string;

    /** Text without its HTML, on one line. */
    public static function line(int|float|string|bool|null $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>~i', ' ', (string) $html) ?? (string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * What posts said before each edit, where the forum kept that: it writes
     * down the text after each, and once the one before the first.
     */
    public function versions(): Generator
    {
        $about = $this->postColumn();
        if (!$this->tables->has('postedithistory') || !$this->tables->hasColumn('postedithistory', $about)) {
            return;
        }
        // The version last seen; the next of the same post says until when it stood.
        $last = null;
        foreach ($this->tables->pairs('postedithistory', $about, 'postedithistoryid', '*', 250) as $rows) {
            $batch = [];
            foreach ($rows as $row) {
                if ($last !== null && $last[$about] === $row[$about]) {
                    $batch[] = [
                        'id' => (int) $last['postedithistoryid'], 'post' => (int) $last[$about], 'text' => (string) $last['pagetext'], 'user' => (int) $last['userid'], 'username' => self::line($last['username']),
                        'since' => (int) $last['dateline'], 'until' => (int) $row['dateline'],
                    ];
                }
                $last = $row;
            }
            yield $batch;
        }
    }

    /**
     * Who last edited some posts, and when.
     *
     * @param list<int> $posts
     * @return array<int, array{int, int}>
     */
    protected function edits(array $posts): array
    {
        $about = $this->postColumn();
        $edits = [];
        foreach ($posts !== [] && $this->tables->has('editlog') && $this->tables->hasColumn('editlog', $about) ? $this->tables->select("SELECT * FROM {$this->tables->name('editlog')} WHERE {$about} IN (?) ORDER BY dateline", [$posts]) : [] as $row) {
            $edits[(int) $row[$about]] = [(int) $row['userid'], (int) $row['dateline']];
        }
        return $edits;
    }

    /**
     * Rows by the message and the member they are about.
     *
     * @param list<array<string, scalar|null>> $rows
     * @return array<int, array<int, list<array<string, scalar|null>>>>
     */
    protected static function byMember(array $rows, string $message): array
    {
        $by = [];
        foreach ($rows as $row) {
            $by[(int) $row[$message]][(int) $row['userid']][] = $row;
        }
        return $by;
    }

    /** When a poll ends that says for how many days it runs, or, in some versions, until when. */
    protected static function ends(int $timeout, int $began): int
    {
        return match (true) {
            $timeout <= 0 => 0,
            $timeout > 100_000_000 => $timeout,
            default => $began + $timeout * 86_400,
        };
    }

    /**
     * @param array<string, string> $tables table => what is in it
     * @return array<string, int>
     */
    protected function counted(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table => $what) {
            $counts[$what] = $this->tables->has($table) ? (int) $this->tables->scalar("SELECT COUNT(*) FROM {$this->tables->name($table)}") : 0;
        }
        return $counts;
    }
}
