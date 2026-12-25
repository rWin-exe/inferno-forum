<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Http\Exception\ConflictException;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Permission\PermissionService;
use Inferno\Support\Str;
use Inferno\Validation\Field;
use Inferno\Validation\Validator;
use Inferno\View\Runtime;
use Inferno\Website\Websites;

use function Inferno\View\safe_url;

/**
 * Creates, changes and deletes categories, forums and links, for the Admin
 * control panel and the REST API. The caller checks that the visitor may
 * manage forums.
 */
final readonly class NodeEditor
{
    public function __construct(
        private Connection $db,
        private NodeRepository $nodes,
        private PermissionService $permissions,
        private LanguageSections $languages,
        private ThreadFieldRepository $threadFields,
        private Websites $websites,
        private ContentTranslations $translations,
        private MessageRenderer $renderer,
        private AdminLog $log,
        private Clock $clock,
    ) {
    }

    /**
     * @param array<array-key, mixed> $sent as the form sends it
     * @return int the new node's id
     * @throws ValidationException
     */
    public function create(Visitor $visitor, array $sent): int
    {
        $values = $this->values($sent, null);
        $id = $this->db->insert('nodes', [...$values, ...$this->rules($sent, null), 'created_at' => $this->clock->timestamp()]);
        $this->afterChange();
        $this->log->record($visitor, 'node_create', 'node', $id, label: $values['title']);
        return $id;
    }

    /**
     * @param array<array-key, mixed> $sent as the form sends it: everything, not only what changes
     * @throws ValidationException
     */
    public function update(Visitor $visitor, Node $node, array $sent): void
    {
        $values = $this->values($sent, $node);
        $before = $this->logState($node->id);
        $this->db->update('nodes', [...$values, ...$this->rules($sent, $node)], ['id' => $node->id]);
        $this->afterChange();
        $this->log->record($visitor, 'node_update', 'node', $node->id, changes: Changes::between($before, $this->logState($node->id)), label: $values['title']);
    }

    /** @throws ConflictException while threads or other forums are in it */
    public function delete(Visitor $visitor, Node $node): void
    {
        $threads = (int) $this->db->scalar('SELECT COUNT(*) FROM threads WHERE node_id = ?', [$node->id]);
        if ($threads > 0 || $this->nodes->tree()->children($node->id) !== []) {
            throw new ConflictException(Runtime::translator()->get('admin.node_not_empty'));
        }
        $this->db->transaction(function (Connection $db) use ($node): void {
            $db->delete('nodes', ['id' => $node->id]);
            $this->translations->forget(Translatable::Forum, [$node->id]);
            $db->delete('permission_entries', ['node_id' => $node->id]);
            $db->delete('node_reads', ['node_id' => $node->id]);
            $db->delete('node_watches', ['node_id' => $node->id]);
            $db->delete('node_ignores', ['node_id' => $node->id]);
            $db->delete('node_prefixes', ['node_id' => $node->id]);
            $db->delete('thread_field_nodes', ['node_id' => $node->id]);
            $db->delete('node_rule_acceptances', ['node_id' => $node->id]);
            $db->delete('thread_announcements', ['node_id' => $node->id]);
            $this->websites->forgetForum($node->id);
        });
        $this->threadFields->forget();
        $this->afterChange();
        $this->log->record($visitor, 'node_delete', 'node', $node->id, label: $node->title);
    }

    /**
     * What the form would send for a node that stays as it is, for changes
     * that name only a part.
     *
     * @return array<string, scalar|null>
     */
    public function current(Node $node): array
    {
        return $this->db->first(
            'SELECT title, description, node_type, parent_id, display_order, icon, link_url, allow_posting, moderate_threads, moderate_replies, count_messages,
                require_prefix, forum_mode, vote_limit, language, default_sort, rules, rules_ack, thread_template FROM nodes WHERE id = ?',
            [$node->id],
        ) ?? [];
    }

    /** After anything that changes the tree of forums. */
    public function afterChange(): void
    {
        $this->nodes->forget();
        $this->languages->forget();
        $this->permissions->rebuildAll();
    }

    /**
     * @param array<array-key, mixed> $sent
     * @return array{title: string, slug: string, description: string, node_type: string, parent_id: int, display_order: int, icon: string, link_url: string, allow_posting: bool, moderate_threads: bool, moderate_replies: bool, count_messages: bool, require_prefix: bool, forum_mode: string, vote_limit: int, default_sort: string, language: string}
     */
    private function values(array $sent, ?Node $node): array
    {
        $translator = Runtime::translator();
        $input = Validator::validate($sent, [
            'title' => Field::text()->required()->max(150),
            'description' => Field::textarea()->max(2000),
            'node_type' => Field::choice(['category', 'forum', 'link'])->required(),
            'parent_id' => Field::int()->min(0)->default(0),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(0),
            'icon' => Field::text()->max(50)->pattern('/^[a-z0-9-]*$/', 'validation.invalid'),
            'link_url' => Field::text()->max(500),
            'allow_posting' => Field::bool(),
            'moderate_threads' => Field::bool(),
            'moderate_replies' => Field::bool(),
            'count_messages' => Field::bool(),
            'require_prefix' => Field::bool(),
            'forum_mode' => Field::choice(array_map(static fn (ForumMode $m): string => $m->value, ForumMode::cases()))->default(ForumMode::Discussions->value),
            'vote_limit' => Field::int()->min(0)->max(1000)->default(0),
            'language' => Field::choice(['', ...array_keys($this->languages->choices())])->default(''),
            'default_sort' => Field::choice(array_map(static fn (ThreadSort $s): string => $s->value, ThreadSort::cases()))->default(ThreadSort::LastPost->value),
        ]);

        $parentId = $input->int('parent_id');
        $parent = $parentId !== 0 ? $this->nodes->find($parentId) : null;
        // A link leads elsewhere: nothing can live inside it.
        if ($parentId !== 0 && ($parent === null || $parent->type === NodeType::Link
            || ($node !== null && in_array($parentId, [$node->id, ...$this->nodes->tree()->descendantIds($node->id)], true)))) {
            throw new ValidationException(['parent_id' => $translator->get('admin.invalid_parent')]);
        }
        // Everything in a category of one language is in that language.
        $above = $parentId !== 0 ? $this->languages->of($parentId) : '';
        if ($above !== '' && !in_array($input->string('language'), ['', $above], true)) {
            throw new ValidationException(['language' => $translator->get('admin.node_language_above', ['language' => $this->languages->choices()[$above] ?? $above])]);
        }
        if ($node !== null && $input->string('node_type') !== $node->type->value) {
            // A forum's threads would be stranded in a category or a link, and a link's children in nothing.
            if ($node->type === NodeType::Forum && (int) $this->db->scalar('SELECT COUNT(*) FROM threads WHERE node_id = ?', [$node->id]) > 0) {
                throw new ValidationException(['node_type' => $translator->get('admin.node_type_has_threads')]);
            }
            if ($input->string('node_type') === NodeType::Link->value && $this->nodes->tree()->descendantIds($node->id) !== []) {
                throw new ValidationException(['node_type' => $translator->get('admin.node_type_has_children')]);
            }
        }
        if ($input->string('node_type') === 'link' && safe_url($input->string('link_url')) === null && !str_starts_with($input->string('link_url'), '/')) {
            throw new ValidationException(['link_url' => $translator->get('validation.url')]);
        }
        return [
            'title' => $input->string('title'),
            'slug' => Str::slug($input->string('title')),
            'description' => $input->string('description'),
            'node_type' => $input->string('node_type'),
            'parent_id' => $parentId,
            'display_order' => $input->int('display_order'),
            'icon' => $input->string('icon'),
            'link_url' => $input->string('link_url'),
            'allow_posting' => $input->bool('allow_posting'),
            'moderate_threads' => $input->bool('moderate_threads'),
            'moderate_replies' => $input->bool('moderate_replies'),
            'count_messages' => $input->bool('count_messages'),
            'require_prefix' => $input->bool('require_prefix'),
            'forum_mode' => $input->string('forum_mode'),
            'vote_limit' => $input->int('vote_limit'),
            'language' => $input->string('language'),
            'default_sort' => self::defaultSort($input->string('default_sort'), ForumMode::from($input->string('forum_mode')), $node),
        ];
    }

    /**
     * A forum that becomes one of another kind takes over the order that
     * suits it (suggestions by votes, articles by date), unless the form
     * chose another order as well. Only suggestions have votes to go by.
     */
    private static function defaultSort(string $chosen, ForumMode $mode, ?Node $node): string
    {
        $suited = $mode->naturalSort();
        $untouched = $chosen === ($node->defaultSort ?? ThreadSort::LastPost->value);
        return match (true) {
            $untouched && $suited !== ($node->mode ?? ForumMode::Discussions)->naturalSort() => $suited->value,
            !$mode->hasSuggestions() && $chosen === ThreadSort::Votes->value => $suited->value,
            default => $chosen,
        };
    }

    /**
     * The forum's rules and thread template. The rules get a new version
     * when first written, and when changed with "ask again".
     *
     * @param array<array-key, mixed> $sent
     * @return array{rules: string, rules_html: string, rules_version: int, rules_ack: bool, thread_template: string}
     */
    private function rules(array $sent, ?Node $node): array
    {
        $input = Validator::validate($sent, [
            'rules' => Field::textarea()->max(20_000),
            'rules_ack' => Field::bool(),
            'rules_again' => Field::bool(),
            'thread_template' => Field::textarea()->max(10_000),
        ]);
        $rules = trim(str_replace(["\r\n", "\r"], "\n", $input->string('rules')));
        $version = $node->rulesVersion ?? 0;
        if ($rules !== '' && $rules !== ($node->rules ?? '') && ($version === 0 || $input->bool('rules_again'))) {
            $version++;
        }
        return [
            'rules' => $rules,
            'rules_html' => $rules === '' ? '' : $this->renderer->render($rules)->html,
            'rules_version' => $version,
            'rules_ack' => $rules !== '' && $input->bool('rules_ack'),
            'thread_template' => trim(str_replace(["\r\n", "\r"], "\n", $input->string('thread_template'))),
        ];
    }

    /**
     * The forum as the admin log compares it, with its parent by title.
     *
     * @return array<string, scalar|null>
     */
    private function logState(int $id): array
    {
        $state = $this->log->snapshot('nodes', $id);
        $parent = (int) ($state['parent_id'] ?? 0);
        $state['parent'] = $parent === 0 ? '' : (string) $this->db->scalar('SELECT title FROM nodes WHERE id = ?', [$parent]);
        unset($state['parent_id']);
        return $state;
    }
}
