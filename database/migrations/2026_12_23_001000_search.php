<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * Full-text search with each engine's own means:
 *  - SQLite:      an FTS5 table over the entries, kept in step by triggers
 *  - MySQL/Maria: InnoDB FULLTEXT indexes, a second one on the title alone
 *                 for similar threads (MATCH needs one per set of columns)
 *  - PostgreSQL:  a weighted tsvector column with a GIN index, and one on the
 *                 title words of first posts for similar threads
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('search_index', static function (Blueprint $t): void {
            $t->id();
            $t->string('content_type', 20);
            $t->integer('content_id');
            $t->integer('thread_id')->default(0);
            $t->integer('node_id')->default(0);
            $t->integer('user_id')->default(0);
            $t->string('title', 150)->default('');
            $t->longText('body');
            $t->timestamp('created_at');
            $t->unique(['content_type', 'content_id']);
            $t->index(['node_id', 'created_at']);
            $t->index(['user_id', 'created_at']);
            $t->index('created_at');
            // Searching within one thread: PostgreSQL starts from the thread's entries instead of every match on the
            // board.
            $t->index('thread_id');
        });

        match ($schema->dialect()->name()) {
            'sqlite' => $this->sqlite($schema),
            'mysql' => $this->mysql($schema),
            'pgsql' => $this->pgsql($schema),
            default => throw new \LogicException('Unsupported database driver.'),
        };
    }

    private function sqlite(Schema $schema): void
    {
        $schema->raw("CREATE VIRTUAL TABLE search_fts USING fts5(title, body, content='search_index', content_rowid='id', tokenize='unicode61 remove_diacritics 2')");
        $schema->raw('CREATE TRIGGER search_index_ai AFTER INSERT ON search_index BEGIN
            INSERT INTO search_fts(rowid, title, body) VALUES (new.id, new.title, new.body);
        END');
        $schema->raw("CREATE TRIGGER search_index_ad AFTER DELETE ON search_index BEGIN
            INSERT INTO search_fts(search_fts, rowid, title, body) VALUES ('delete', old.id, old.title, old.body);
        END");
        $schema->raw("CREATE TRIGGER search_index_au AFTER UPDATE ON search_index BEGIN
            INSERT INTO search_fts(search_fts, rowid, title, body) VALUES ('delete', old.id, old.title, old.body);
            INSERT INTO search_fts(rowid, title, body) VALUES (new.id, new.title, new.body);
        END");
    }

    private function mysql(Schema $schema): void
    {
        $schema->raw('ALTER TABLE `search_index` ADD FULLTEXT INDEX `search_index_fulltext` (`title`, `body`)');
        $schema->raw('ALTER TABLE `search_index` ADD FULLTEXT INDEX `search_index_title` (`title`)');
    }

    private function pgsql(Schema $schema): void
    {
        $schema->raw("ALTER TABLE search_index ADD COLUMN tsv tsvector GENERATED ALWAYS AS (
            setweight(to_tsvector('simple', coalesce(title, '')), 'A') || setweight(to_tsvector('simple', body), 'B')
        ) STORED");
        $schema->raw('CREATE INDEX search_index_tsv_idx ON search_index USING GIN (tsv)');
        $schema->raw("CREATE INDEX search_index_title_idx ON search_index USING GIN (to_tsvector('simple', title)) WHERE title <> ''");
    }
};
