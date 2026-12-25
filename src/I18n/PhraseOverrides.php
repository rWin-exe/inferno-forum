<?php

declare(strict_types=1);

namespace Inferno\I18n;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;

/**
 * Texts of the interface and the e-mails that administrators changed, per
 * language. The translator lays them over the shipped phrases when it builds
 * a language's catalogue, so a page pays nothing for them; a change gives
 * the overrides a new version, which every server sees in the settings and
 * answers by building the catalogue again.
 *
 * Each override remembers what the original said when it was written, so
 * that after an update the list can show where the original changed since.
 */
final readonly class PhraseOverrides implements OverrideSource
{
    public const int MAX_LENGTH = 5000;

    public function __construct(
        private Connection $db,
        private Settings $settings,
        private Clock $clock,
    ) {
    }

    #[\Override]
    public function version(): string
    {
        return $this->settings->string(Setting::PhraseVersion);
    }

    #[\Override]
    public function phrases(string $locale): array
    {
        $phrases = [];
        foreach ($this->db->select('SELECT phrase_key, text FROM phrase_overrides WHERE locale = ?', [$locale]) as $row) {
            $phrases[Value::string($row['phrase_key'])] = Value::string($row['text']);
        }
        return $phrases;
    }

    /**
     * The overrides of a language, by phrase key.
     *
     * @return array<string, array{text: string, original_hash: string, updated_at: int, updated_by_user_id: int}>
     */
    public function all(string $locale): array
    {
        $overrides = [];
        foreach ($this->db->select('SELECT * FROM phrase_overrides WHERE locale = ?', [$locale]) as $row) {
            $overrides[Value::string($row['phrase_key'])] = [
                'text' => Value::string($row['text']),
                'original_hash' => Value::string($row['original_hash']),
                'updated_at' => Value::int($row['updated_at']),
                'updated_by_user_id' => Value::int($row['updated_by_user_id']),
            ];
        }
        return $overrides;
    }

    /** Whether the original has changed since the override was written (after an update). */
    public static function outdated(string $original, string $originalHash): bool
    {
        return self::hash($original) !== $originalHash;
    }

    /**
     * Replaces a text. A text equal to the original removes the override.
     *
     * @throws ValidationException when the text is empty, too long, not a valid
     *         message, or uses an argument the original does not have
     */
    public function save(Visitor $admin, string $locale, string $key, string $original, string $text): void
    {
        $text = str_replace("\r\n", "\n", $text);
        if ($text === $original) {
            $this->reset($locale, $key);
            return;
        }
        $this->validate($locale, $original, $text);
        $this->db->upsert('phrase_overrides', [
            'locale' => $locale,
            'phrase_key' => $key,
            'text' => $text,
            'original_hash' => self::hash($original),
            'updated_by_user_id' => $admin->id,
            'updated_at' => $this->clock->timestamp(),
        ], ['locale', 'phrase_key']);
        $this->bump();
    }

    /** Back to the shipped text. */
    public function reset(string $locale, string $key): void
    {
        if ($this->db->execute('DELETE FROM phrase_overrides WHERE locale = ? AND phrase_key = ?', [$locale, $key]) > 0) {
            $this->bump();
        }
    }

    /**
     * @throws ValidationException
     */
    private function validate(string $locale, string $original, string $text): void
    {
        $translator = \Inferno\View\Runtime::translator();
        if (trim($text) === '') {
            throw new ValidationException(['text' => $translator->get('validation.required')]);
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw new ValidationException(['text' => $translator->get('validation.max_length', ['max' => self::MAX_LENGTH])]);
        }
        // Only messages with arguments are parsed by ICU; plain text is shown as it is.
        if (str_contains($text, '{') && !Translator::accepts($locale, $text)) {
            throw new ValidationException(['text' => $translator->get('phrases.invalid_message')]);
        }
        $unknown = array_diff(PhrasePlaceholders::names($text), PhrasePlaceholders::names($original));
        if ($unknown !== []) {
            throw new ValidationException(['text' => $translator->get('phrases.unknown_placeholders', [
                'names' => implode(', ', array_map(static fn (string $name): string => '{' . $name . '}', $unknown)),
            ])]);
        }
    }

    /** A new version: every server builds its catalogues again, and cached guest pages are stale. */
    private function bump(): void
    {
        $this->settings->save([Setting::PhraseVersion->value => substr(bin2hex(random_bytes(6)), 0, 12)]);
    }

    private static function hash(string $text): string
    {
        return substr(hash('xxh128', $text), 0, 16);
    }
}
