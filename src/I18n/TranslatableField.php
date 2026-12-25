<?php

declare(strict_types=1);

namespace Inferno\I18n;

/** A text of a forum, group and so on that can be written in several languages. */
final readonly class TranslatableField
{
    private function __construct(
        /** Its column, or the name of the setting. */
        public string $name,
        /** The phrase of its label. */
        public string $label,
        public int $maxLength,
        /** Whether it may have several lines. */
        public bool $multiline = false,
        /** Whether it is Markdown, kept rendered as well. */
        public bool $markdown = false,
        /** Whether it is a list, one entry per line, whose translation has as many lines. */
        public bool $list = false,
    ) {
    }

    public static function line(string $name, string $label, int $maxLength): self
    {
        return new self($name, $label, $maxLength);
    }

    public static function text(string $name, string $label, int $maxLength): self
    {
        return new self($name, $label, $maxLength, multiline: true);
    }

    public static function markdown(string $name, string $label, int $maxLength): self
    {
        return new self($name, $label, $maxLength, multiline: true, markdown: true);
    }

    public static function list(string $name, string $label, int $maxLength): self
    {
        return new self($name, $label, $maxLength, multiline: true, list: true);
    }
}
