<?php

declare(strict_types=1);

namespace Inferno\Layout;

use Inferno\Database\Connection;
use Inferno\Forum\MessageRenderer;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;

/** Changes the blocks around the forum list. */
final readonly class BlockEditor
{
    public const int MAX_ITEMS = 20;
    public const int MAX_LENGTH = 10_000;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Blocks $blocks,
        private MessageRenderer $renderer,
        private ContentTranslations $translations,
    ) {
    }

    public function find(int $id): ?Block
    {
        $row = $this->db->first('SELECT * FROM blocks WHERE id = ?', [$id]);
        return $row === null ? null : Block::fromRow($row);
    }

    /** @return list<Block> */
    public function in(BlockPlace $place): array
    {
        return array_map(Block::fromRow(...), $this->db->select('SELECT * FROM blocks WHERE place = ? ORDER BY display_order, id', [$place->value]));
    }

    /**
     * The kinds that can be added: a text as often as one likes, the others
     * once.
     *
     * @return list<BlockKind>
     */
    public function missing(): array
    {
        $there = $this->db->strings('SELECT kind FROM blocks');
        return array_values(array_filter(BlockKind::cases(), static fn (BlockKind $kind): bool => $kind === BlockKind::Text || !in_array($kind->value, $there, true)));
    }

    /** A new block goes to the end of its place, as does one that changes it. */
    public function save(?Block $block, BlockPlace $place, BlockKind $kind, string $title, string $body, int $items, Audience $audience, bool $active): int
    {
        $values = [
            'title' => $title,
            'body' => $kind === BlockKind::Text ? $body : null,
            'body_html' => $kind === BlockKind::Text ? $this->renderer->render($body)->html : null,
            'items' => $kind->isList() ? max(1, min(self::MAX_ITEMS, $items)) : 0,
            'audience' => $audience->value,
            'is_active' => $active,
        ];
        if ($block === null || $block->place !== $place) {
            $values['place'] = $place->value;
            $values['display_order'] = 10 + (int) $this->db->scalar('SELECT MAX(display_order) FROM blocks WHERE place = ?', [$place->value]);
        }
        if ($block === null) {
            $id = $this->db->insert('blocks', [...$values, 'kind' => $kind->value, 'created_at' => $this->clock->timestamp()]);
        } else {
            $id = $block->id;
            $this->db->update('blocks', $values, ['id' => $id]);
        }
        $this->blocks->forget();
        return $id;
    }

    public function delete(Block $block): void
    {
        $this->db->transaction(function (Connection $db) use ($block): void {
            $db->delete('blocks', ['id' => $block->id]);
            $this->translations->forget(Translatable::Block, [$block->id]);
        });
        $this->blocks->forget();
    }

    /** @return bool whether there was a place to move to */
    public function move(Block $block, bool $up): bool
    {
        $blocks = $this->in($block->place);
        $at = array_find_key($blocks, static fn (Block $one): bool => $one->id === $block->id);
        if ($at === null) {
            return false;
        }
        $to = $at + ($up ? -1 : 1);
        if (!isset($blocks[$to])) {
            return false;
        }
        [$blocks[$at], $blocks[$to]] = [$blocks[$to], $blocks[$at]];
        $this->db->transaction(static function (Connection $db) use ($blocks): void {
            foreach ($blocks as $position => $one) {
                $db->update('blocks', ['display_order' => ($position + 1) * 10], ['id' => $one->id]);
            }
        });
        $this->blocks->forget();
        return true;
    }
}
