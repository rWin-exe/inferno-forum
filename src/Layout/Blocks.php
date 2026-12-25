<?php

declare(strict_types=1);

namespace Inferno\Layout;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Forum\BoardStats;
use Inferno\Forum\FeaturedThreads;
use Inferno\Forum\NodeTree;
use Inferno\Forum\PopularThreads;
use Inferno\Forum\PostRepository;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\ThreadRepository;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Member\Birthdays;
use Inferno\Member\OnlineService;
use Inferno\Permission\Permission;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;
use Time\Duration;

use function Inferno\View\now_local;

/**
 * The blocks around the forum list. What none of them shows is not looked
 * up, so a board without them has a faster page.
 *
 * @phpstan-type ShownBlock array{block: Block, data: array<string, mixed>}
 */
final readonly class Blocks
{
    private const string CACHE_KEY = 'blocks';

    public function __construct(
        private Connection $db,
        private Cache $cache,
        private ContentTranslations $translations,
        private BoardStats $stats,
        private OnlineService $online,
        private Birthdays $birthdays,
        private FeaturedThreads $featured,
        private PopularThreads $popular,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private ReadTracker $reads,
        private Settings $settings,
    ) {
    }

    /**
     * The blocks this visitor gets, with what they show; those that have
     * nothing to show are left out.
     *
     * @param NodeTree $forums the forums on the page
     * @return array<value-of<BlockPlace>, list<ShownBlock>>
     */
    public function for(Visitor $visitor, NodeTree $forums): array
    {
        $shown = array_fill_keys(array_column(BlockPlace::cases(), 'value'), []);
        foreach ($this->active() as $block) {
            if (!$block->audience->includes($visitor)) {
                continue;
            }
            $data = $this->data($block, $visitor, $forums);
            if ($data !== null) {
                $shown[$block->place->value][] = ['block' => $block, 'data' => $data];
            }
        }
        return $shown;
    }

    public function forget(): void
    {
        $this->cache->delete(self::CACHE_KEY);
    }

    /** @return list<Block> */
    private function active(): array
    {
        $rows = $this->cache->remember(self::CACHE_KEY, Duration::fromHours(1), fn (): array => $this->db->select(
            'SELECT id, place, kind, title, body, body_html, items, audience, display_order, is_active FROM blocks WHERE is_active = 1 ORDER BY display_order, id',
        ));
        $blocks = [];
        foreach (Value::list($rows) as $row) {
            $row = array_filter(Value::map($row), static fn (mixed $value): bool => $value === null || is_scalar($value));
            // The cache has the originals: another reader has another language.
            $blocks[] = Block::fromRow($this->translations->row(Translatable::Block, $row));
        }
        return $blocks;
    }

    /**
     * What a block shows this visitor; null for nothing.
     *
     * @return array<string, mixed>|null
     */
    private function data(Block $block, Visitor $visitor, NodeTree $forums): ?array
    {
        $readable = static fn (): array => $forums->readableForumIds($visitor->permissions);
        return match ($block->kind) {
            BlockKind::Text => $block->bodyHtml === '' ? null : [],
            BlockKind::Featured => self::unlessEmpty('featured', $this->featured->forVisitor($visitor, $this->reads->cutoff($visitor->user), $this->settings->int(Setting::FeaturedOnIndex))),
            BlockKind::Online => $visitor->can(Permission::ViewOnline) ? ['online' => $this->online->summary()] : null,
            BlockKind::Birthdays => $visitor->can(Permission::ViewProfiles) ? $this->birthdays($this->birthdays->on(now_local())) : null,
            BlockKind::LatestPosts => self::unlessEmpty('latestPosts', $this->posts->latestInNodes($readable(), $block->items)),
            BlockKind::Popular => self::unlessEmpty('threads', $this->threads->listed(
                array_slice($this->threads->rankedAmong(array_keys($this->popular->ranking(PopularThreads::DEFAULT_PERIOD)), $readable()), 0, $block->items),
                $visitor->id,
                $this->reads->cutoff($visitor->user),
            )),
            BlockKind::Unanswered => self::unlessEmpty('threads', $this->threads->unanswered($readable(), $block->items, $visitor->id, $this->reads->cutoff($visitor->user))),
            BlockKind::Statistics => ['stats' => $this->stats->get(), 'onlineRecord' => $this->online->record()],
        };
    }

    /**
     * @param array<array-key, mixed> $list
     * @return array<string, mixed>|null
     */
    private static function unlessEmpty(string $name, array $list): ?array
    {
        return $list === [] ? null : [$name => $list];
    }

    /**
     * @param array{members: list<mixed>, more: int} $birthdays
     * @return array<string, mixed>|null
     */
    private function birthdays(array $birthdays): ?array
    {
        return $birthdays['members'] === [] ? null : ['birthdays' => $birthdays];
    }
}
