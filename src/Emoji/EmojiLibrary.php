<?php

declare(strict_types=1);

namespace Inferno\Emoji;

use Inferno\Appearance\LookFiles;
use Inferno\Database\Connection;
use Inferno\Database\UniqueConstraintViolation;
use Inferno\Formatter\Formatter;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Storage\StorageException;
use Inferno\Support\Str;

/**
 * Adding, changing and removing the board's own emoji. Messages are not
 * touched: they keep ":name:", and show whatever stands for it now.
 */
final readonly class EmojiLibrary
{
    public const int MAX = 1000;
    public const int MAX_NAME = 60;
    public const int MAX_CATEGORY = 40;
    public const int MAX_SHORTCODE = 32;

    public function __construct(
        private Connection $db,
        private EmojiRepository $emoji,
        private LookFiles $files,
        private Clock $clock,
        private Translator $translator,
    ) {
    }

    /**
     * Adds the picture at $path. A code made from a file's name may be taken:
     * with $anyCode the next free one ("fox_2") is used instead of refusing.
     *
     * @throws EmojiException when the picture cannot be used, or the code
     * @throws StorageException when the store cannot be reached
     */
    public function add(string $path, string $shortcode, string $category = '', string $name = '', int $order = 0, bool $anyCode = false): CustomEmoji
    {
        if (count($this->emoji->all()) >= self::MAX) {
            throw new EmojiException('emoji.too_many', ['max' => self::MAX]);
        }
        $problem = $this->problemWith($shortcode, null);
        if ($anyCode && $problem !== null && self::isValid($shortcode)) {
            $shortcode = $this->freeCode($shortcode);
            $problem = null;
        }
        if ($problem !== null) {
            throw $problem;
        }
        $image = EmojiImage::store($path, $this->files);
        try {
            $id = $this->db->insert('custom_emoji', [
                'shortcode' => $shortcode,
                'name' => Str::limit(Str::clean($name, multiline: false), self::MAX_NAME),
                'category' => Str::limit(Str::clean($category, multiline: false), self::MAX_CATEGORY),
                'file' => $image->file,
                'still' => $image->still,
                'width' => $image->width,
                'height' => $image->height,
                'display_order' => $order,
                'created_at' => $this->clock->timestamp(),
            ]);
        } catch (UniqueConstraintViolation) {
            // Somebody else added the same code a moment ago.
            $this->emoji->forget();
            $this->discard($image->files());
            throw new EmojiException('emoji.code_taken', ['code' => $shortcode]);
        }
        $this->emoji->forget();
        return $this->emoji->find($id) ?? throw new EmojiException('emoji.code_taken', ['code' => $shortcode]);
    }

    /**
     * Changes an emoji, with a new picture if $path is given. Messages that
     * name the old code show it as text from then on.
     *
     * @throws ValidationException
     * @throws StorageException when the store cannot be reached
     */
    public function update(CustomEmoji $emoji, string $shortcode, string $name, string $category, int $order, ?string $path = null): CustomEmoji
    {
        $problem = $this->problemWith($shortcode, $emoji->id);
        if ($problem !== null) {
            throw new ValidationException(['shortcode' => $this->explain($problem)]);
        }
        $values = ['shortcode' => $shortcode, 'name' => $name, 'category' => $category, 'display_order' => $order];
        if ($path !== null) {
            try {
                $image = EmojiImage::store($path, $this->files);
            } catch (EmojiException $e) {
                throw new ValidationException(['picture' => $this->explain($e)]);
            }
            $values += ['file' => $image->file, 'still' => $image->still, 'width' => $image->width, 'height' => $image->height];
        }
        $this->db->update('custom_emoji', $values, ['id' => $emoji->id]);
        $this->emoji->forget();
        $this->discard($emoji->files());
        return $this->emoji->find($emoji->id) ?? $emoji;
    }

    public function delete(CustomEmoji $emoji): void
    {
        $this->db->delete('custom_emoji', ['id' => $emoji->id]);
        $this->emoji->forget();
        $this->discard($emoji->files());
    }

    public function explain(EmojiException $problem): string
    {
        return $this->translator->get($problem->getMessage(), $problem->arguments);
    }

    /** A code made from the name of a file or an old smiley: "Party Parrot!.gif" is "party_parrot". */
    public static function codeFrom(string $name): string
    {
        $code = trim(str_replace('-', '_', Str::slug($name, self::MAX_SHORTCODE)), '_');
        return match (true) {
            $code === '' || $code === '0' => '',
            // Numbers alone are times and scores: "12:30:45".
            preg_match('/[a-z]/', $code) !== 1 => substr('emoji_' . $code, 0, self::MAX_SHORTCODE),
            default => strlen($code) < 2 ? $code . '_' . $code : $code,
        };
    }

    /** Whether messages can name an emoji like this. */
    public static function isValid(string $shortcode): bool
    {
        return preg_match('/^(?=[^a-z]*[a-z])[a-z0-9_+\-]{2,' . self::MAX_SHORTCODE . '}$/D', $shortcode) === 1;
    }

    private function problemWith(string $shortcode, ?int $exceptId): ?EmojiException
    {
        if (!self::isValid($shortcode)) {
            return new EmojiException('emoji.code_invalid', ['max' => self::MAX_SHORTCODE]);
        }
        $builtIn = Formatter::emojiShortcodes()[$shortcode] ?? null;
        if ($builtIn !== null) {
            return new EmojiException('emoji.code_built_in', ['code' => $shortcode, 'emoji' => $builtIn]);
        }
        $taken = $this->emoji->all()[$shortcode] ?? null;
        return $taken !== null && $taken->id !== $exceptId ? new EmojiException('emoji.code_taken', ['code' => $shortcode]) : null;
    }

    private function freeCode(string $shortcode): string
    {
        for ($i = 2; $this->problemWith($code = substr($shortcode, 0, self::MAX_SHORTCODE - strlen("_{$i}")) . "_{$i}", null) !== null; $i++) {
        }
        return $code;
    }

    /**
     * Removes files no emoji uses any more (two can share one picture).
     *
     * @param list<string> $files
     */
    private function discard(array $files): void
    {
        $unused = array_diff($files, $this->emoji->files());
        if ($unused !== []) {
            $this->files->remove(...array_values($unused));
        }
    }
}
