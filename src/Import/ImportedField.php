<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Profile\ProfileField;
use Inferno\Profile\ProfileFieldService;
use Inferno\Support\Str;

/**
 * A profile field of the old forum, as the board can hold it. The board
 * knows text, longer text, web addresses and one choice out of several;
 * several choices at once become text.
 */
final readonly class ImportedField
{
    /**
     * @param 'text'|'textarea'|'url'|'choice' $type
     * @param list<string> $choices the options of a choice field
     * @param 'everyone'|'members'|'staff' $audience who reads what members entered (they always see their own)
     */
    public function __construct(
        /** Its number in the old forum, or its place among the fields of one that only names them. */
        public int $oldId,
        public string $title,
        public string $type = 'text',
        public string $description = '',
        public array $choices = [],
        public int $maxLength = 0,
        public bool $isRequired = false,
        public string $audience = 'everyone',
        public bool $showInPosts = false,
        /** The software came with it: worth a field here only when somebody filled it in. */
        public bool $onlyIfUsed = false,
    ) {
    }

    /** @return list<string> */
    public function options(): array
    {
        return ProfileField::lines(implode("\n", $this->choices));
    }

    public function length(): int
    {
        $default = match ($this->type) {
            'textarea' => ProfileFieldService::MAX_LENGTH,
            'url' => 500,
            default => 255,
        };
        return $this->maxLength > 0 ? min($this->maxLength, ProfileFieldService::MAX_LENGTH) : $default;
    }

    /** What a member entered, as the board keeps it; null when this field cannot hold it. */
    public function answer(string $value): ?string
    {
        $value = $this->type === 'textarea' ? mb_trim(Str::clean($value)) : Str::squish(Str::clean($value, multiline: false));
        return match (true) {
            $value === '' => null,
            $this->type === 'choice' => in_array($value, $this->options(), true) ? $value : null,
            $this->type === 'url' => $this->address($value),
            default => mb_substr($value, 0, $this->length()),
        };
    }

    /** A web address, also one written without "https://". */
    private function address(string $value): ?string
    {
        $address = ProfileFieldService::webAddress($value)
            ?? (preg_match('~^[^\s/:@]+\.[a-z]{2,}(?:[/?#]|$)~i', $value) === 1 ? ProfileFieldService::webAddress('https://' . $value) : null);
        return $address !== null && strlen($address) <= $this->length() ? $address : null;
    }
}
