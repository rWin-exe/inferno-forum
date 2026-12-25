<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * What administrators set up and write: settings, texts, pages, the terms,
 * notices, menus and blocks, and comments for other websites.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('options', static function (Blueprint $t): void {
            $t->string('name', 100)->ascii();
            $t->text('value')->nullable();
            $t->timestamp('updated_at');
            $t->primary('name');
        });

        // Texts of the interface and the e-mails that administrators changed, per language.
        $schema->create('phrase_overrides', static function (Blueprint $t): void {
            $t->string('locale', 16);
            $t->string('phrase_key', 190);
            $t->text('text');
            // A fingerprint of the shipped text when this one was written, to find texts whose original changed since.
            $t->string('original_hash', 16);
            $t->integer('updated_by_user_id')->default(0);
            $t->timestamp('updated_at');
            $t->primary(['locale', 'phrase_key']);
        });

        // What administrators named and wrote (forums, groups, notices …) in other languages. The original stays in its
        // own table and is shown wherever a reader's language has no translation.
        $schema->create('content_translations', static function (Blueprint $t): void {
            // What is translated, such as the title of forum 5 (see I18n\Translatable).
            $t->string('content_type', 30)->ascii();
            $t->integer('content_id')->default(0);
            $t->string('field', 40)->ascii();
            $t->string('locale', 20)->ascii();
            $t->longText('text');
            $t->longText('html')->nullable();
            $t->integer('render_version')->default(0);
            // What the original said when it was translated, to find translations whose original changed since.
            $t->longText('source');
            $t->timestamp('updated_at');
            $t->primary(['content_type', 'content_id', 'field', 'locale']);
            $t->index('locale');
        });

        // Pages of the board's own, such as a legal notice, rules or an FAQ, with their text per language and every
        // earlier text.
        $schema->create('pages', static function (Blueprint $t): void {
            $t->id();
            $t->string('slug', 80);
            // everyone, members or staff
            $t->string('audience', 16)->default('everyone');
            // footer, navigation or none
            $t->string('placement', 16)->default('footer');
            $t->integer('display_order')->default(0);
            $t->boolean('is_published');
            $t->timestamp('created_at');
            $t->timestamp('updated_at');
            $t->unique('slug');
        });

        $schema->create('page_translations', static function (Blueprint $t): void {
            $t->integer('page_id');
            $t->string('locale', 16);
            $t->string('title', 150);
            $t->longText('body');
            $t->longText('body_html');
            $t->integer('render_version')->default(0);
            $t->integer('updated_by_user_id')->default(0);
            $t->timestamp('updated_at');
            $t->primary(['page_id', 'locale']);
        });

        $schema->create('page_revisions', static function (Blueprint $t): void {
            $t->id();
            $t->integer('page_id');
            $t->string('locale', 16);
            $t->string('title', 150);
            $t->longText('body');
            $t->integer('user_id')->default(0);
            $t->timestamp('created_at');
            $t->index(['page_id', 'locale', 'id']);
        });

        // Every version of the terms and the privacy policy.
        $schema->create('legal_documents', static function (Blueprint $t): void {
            $t->id();
            $t->string('kind', 16);
            $t->integer('version');
            $t->longText('body');
            $t->longText('body_html');
            $t->integer('render_version')->default(0);
            // What changed, for members asked to accept it and next to earlier versions, which stay readable.
            $t->string('change_note', 500)->default('');
            $t->boolean('requires_acceptance');
            $t->integer('published_by_user_id')->default(0);
            $t->timestamp('published_at');
            $t->unique(['kind', 'version']);
        });

        $schema->create('legal_acceptances', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->string('kind', 16);
            $t->integer('version');
            // Where: at registration, when signing up through a provider, or when asked after a new version.
            $t->string('source', 20)->ascii()->default('');
            $t->timestamp('accepted_at');
            $t->unique(['user_id', 'kind', 'version']);
        });

        // Banners at the top of every page that visitors can dismiss.
        $schema->create('notices', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 150)->default('');
            $t->text('message');
            $t->text('message_html');
            $t->string('style', 16)->default('info');
            $t->string('audience', 16)->default('all');
            $t->string('group_ids', 255)->default('');
            // Members with fewer messages see the notice; 0 for every member.
            $t->integer('max_messages')->default(0);
            $t->boolean('start_page_only');
            $t->boolean('dismissible')->default(true);
            $t->boolean('active')->default(true);
            // Shown from and until these times; 0 for no limit.
            $t->timestamp('starts_at')->default(0);
            $t->timestamp('ends_at')->default(0);
            $t->integer('display_order')->default(0);
            $t->timestamp('created_at');
        });

        $schema->create('notice_dismissals', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('notice_id');
            $t->timestamp('dismissed_at');
            $t->primary(['user_id', 'notice_id']);
            $t->index('notice_id');
        });

        // What the main menu and the footer lead to. The board's pages keep their place and their order in the table
        // pages; both orders count together, so what comes before the pages has a negative one here.
        $schema->create('menu_items', static function (Blueprint $t): void {
            $t->id();
            $t->string('place', 10)->ascii();
            // A link of the board's own (see StandardLink), or empty for an address.
            $t->string('standard', 20)->ascii()->default('');
            $t->string('url', 500)->default('');
            $t->string('title', 60)->default('');
            $t->string('icon', 30)->ascii()->default('');
            $t->string('audience', 10)->ascii()->default('everyone');
            $t->integer('display_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamp('created_at');
        });

        // What stands around the forum list.
        $schema->create('blocks', static function (Blueprint $t): void {
            $t->id();
            $t->string('place', 15)->ascii();
            // One of the board's own, or a text (see BlockKind).
            $t->string('kind', 20)->ascii();
            $t->string('title', 100)->default('');
            $t->text('body')->nullable();
            $t->text('body_html')->nullable();
            $t->smallInteger('items')->default(0);
            $t->string('audience', 10)->ascii()->default('everyone');
            $t->integer('display_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamp('created_at');
        });

        // Other websites that may show comments from this board.
        $schema->create('websites', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 100);
            // The site's addresses ("https://blog.example"), one per line.
            $t->text('origins');
            // The forum its threads go to, and the member who starts them.
            $t->integer('node_id')->default(0);
            $t->integer('user_id')->default(0);
            $t->boolean('starts_early');
            $t->boolean('is_active');
            $t->text('problem')->nullable();
            $t->timestamp('problem_at')->nullable();
            $t->timestamp('created_at');
        });

        // Which thread holds the comments on which page. A page can be known under several addresses, so several rows
        // can name one thread.
        $schema->create('website_pages', static function (Blueprint $t): void {
            $t->id();
            $t->integer('website_id');
            $t->string('url_hash', 64)->ascii();
            $t->string('url', 1000);
            $t->string('title', 200);
            $t->integer('thread_id')->default(0);
            $t->timestamp('created_at');
            $t->unique('url_hash');
            $t->index('thread_id');
            $t->index(['website_id', 'created_at']);
        });
    }
};
