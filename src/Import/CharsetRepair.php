<?php

declare(strict_types=1);

namespace Inferno\Import;

/**
 * Texts of a forum whose database takes them for Western European ones
 * (MySQL's "latin1", long its usual setting), when the forum wrote another
 * character set into it: "Ïðèâåò" for "Привет", "Ã¼" for "ü". The bytes
 * are the right ones, so nothing is lost: they are read again as what the
 * forum's language says they are.
 */
final readonly class CharsetRepair
{
    /** MySQL's latin1 is Windows-1252, but for five bytes that stand for themselves. */
    private const array UNASSIGNED = ["\u{81}" => "\x81", "\u{8D}" => "\x8D", "\u{8F}" => "\x8F", "\u{90}" => "\x90", "\u{9D}" => "\x9D"];

    /** Character sets that latin1 reads right. */
    private const array WESTERN = ['iso-8859-1', 'latin1', 'windows-1252', 'cp1252', 'us-ascii', 'ascii', ''];

    private function __construct(private string $charset)
    {
    }

    /**
     * What a forum's texts need, going by some of them; null for nothing.
     * One character that latin1 does not have shows that the database knows
     * better, and so does text that makes no sense in the forum's own set.
     *
     * @param string $charset as the forum's language calls it ("windows-1251", "UTF-8")
     * @param iterable<string> $samples
     */
    public static function for(string $charset, iterable $samples): ?self
    {
        $charset = strtolower(trim($charset));
        if (in_array($charset, self::WESTERN, true) || !self::known($charset)) {
            return null;
        }
        $repair = new self($charset);
        $wrong = 0;
        foreach ($samples as $text) {
            if (preg_match('/[^\x00-\x7F]/', $text) !== 1) {
                continue;
            }
            $read = $repair->again($text);
            if ($read === null) {
                return null;
            }
            $wrong++;
        }
        return $wrong > 0 ? $repair : null;
    }

    private static function known(string $charset): bool
    {
        return $charset === 'utf-8' || $charset === 'utf8' || @iconv($charset, 'UTF-8', 'a') === 'a';
    }

    /**
     * @param array<string, scalar|null> $row
     * @return array<string, scalar|null>
     */
    public function row(array $row): array
    {
        return array_map(fn (int|float|string|bool|null $value): int|float|string|bool|null => is_string($value) ? $this->text($value) : $value, $row);
    }

    public function text(string $text): string
    {
        return preg_match('/[^\x00-\x7F]/', $text) === 1 ? $this->again($text) ?? $text : $text;
    }

    /** The bytes of a text in the forum's own character set; null when latin1 cannot have been in between. */
    private function again(string $text): ?string
    {
        $bytes = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
            $byte = strlen($character) === 1 ? $character : self::UNASSIGNED[$character] ?? @iconv('UTF-8', 'WINDOWS-1252', $character);
            if ($byte === false || strlen($byte) !== 1) {
                return null;
            }
            $bytes .= $byte;
        }
        if ($this->charset === 'utf-8' || $this->charset === 'utf8') {
            return mb_check_encoding($bytes, 'UTF-8') ? $bytes : null;
        }
        $read = @iconv($this->charset, 'UTF-8//IGNORE', $bytes);
        return $read === false ? null : $read;
    }
}
