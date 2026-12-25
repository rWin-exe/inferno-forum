<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * Checks every HTML page an integration test receives for mistakes that a
 * browser forgives but a screen reader does not: ids used twice, labels and
 * ARIA references that point nowhere, and controls without a name. It runs on
 * each response, so a template change is checked by every test that renders it.
 */
final class HtmlChecker
{
    /** Attributes that hold one id. */
    private const array SINGLE_REFERENCES = ['for', 'list', 'form', 'popovertarget', 'aria-activedescendant'];

    /** Attributes that hold a space-separated list of ids. */
    private const array LIST_REFERENCES = ['aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-owns', 'aria-details', 'aria-errormessage'];

    /**
     * @return list<string> what is wrong, empty when nothing is
     */
    public static function problems(string $html): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $problems = [];

        $ids = [];
        foreach ($document->querySelectorAll('[id]') as $element) {
            $id = $element->getAttribute('id') ?? '';
            if ($id === '') {
                $problems[] = 'empty id on ' . self::describe($element);
            } elseif (isset($ids[$id])) {
                $problems[] = "id \"{$id}\" is used more than once (" . self::describe($element) . ')';
            }
            $ids[$id] = true;
        }

        foreach (self::SINGLE_REFERENCES as $attribute) {
            foreach ($document->querySelectorAll("[{$attribute}]") as $element) {
                $id = $element->getAttribute($attribute) ?? '';
                // <link> and <meta> use "for"/"list"-like names for other things; only form controls and popovers matter.
                if ($id !== '' && !isset($ids[$id]) && !in_array($element->localName, ['link', 'meta', 'script'], true)) {
                    $problems[] = "{$attribute}=\"{$id}\" points to no element (" . self::describe($element) . ')';
                }
            }
        }
        foreach (self::LIST_REFERENCES as $attribute) {
            foreach ($document->querySelectorAll("[{$attribute}]") as $element) {
                foreach (preg_split('/\s+/', trim($element->getAttribute($attribute) ?? ''), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
                    if (!isset($ids[$id])) {
                        $problems[] = "{$attribute} names \"{$id}\", which is not on the page (" . self::describe($element) . ')';
                    }
                }
            }
        }

        foreach ($document->querySelectorAll('button, a[href], input, select, textarea') as $control) {
            // A control that is itself hidden is neither shown nor read out (a username field for password managers).
            if ($control->hasAttribute('hidden')) {
                continue;
            }
            // Nor is one kept from screen readers, such as a picture that links where the title beside it leads. Then the keyboard must pass it by as well.
            if ($control->closest('[aria-hidden="true"]') !== null) {
                if ($control->getAttribute('tabindex') !== '-1') {
                    $problems[] = 'hidden from screen readers, but not from the keyboard: ' . self::describe($control);
                }
                continue;
            }
            if (!self::isNamed($control, $document)) {
                $problems[] = 'no accessible name: ' . self::describe($control);
            }
        }

        return $problems;
    }

    private static function isNamed(Element $control, HTMLDocument $document): bool
    {
        $type = strtolower($control->getAttribute('type') ?? '');
        if ($control->localName === 'input' && in_array($type, ['hidden', 'submit', 'reset', 'button', 'image'], true)) {
            // Buttons made of inputs are named by their value (or alt for images); hidden fields need nothing.
            return $type === 'hidden' || trim($control->getAttribute($type === 'image' ? 'alt' : 'value') ?? '') !== '' || $type === 'submit' || $type === 'reset';
        }
        if (self::hasNonEmpty($control, ['aria-label', 'aria-labelledby', 'title'])) {
            return true;
        }
        if (in_array($control->localName, ['input', 'select', 'textarea'], true)) {
            $id = $control->getAttribute('id') ?? '';
            if ($id !== '' && $document->querySelector('label[for="' . self::escapeAttribute($id) . '"]') !== null) {
                return true;
            }
            return $control->closest('label') !== null;
        }
        // Buttons and links: their text, or the alternative text of an image inside.
        if (trim((string) $control->textContent) !== '') {
            return true;
        }
        foreach ($control->querySelectorAll('img[alt], svg[aria-label], [role="img"][aria-label]') as $image) {
            if (trim($image->getAttribute('alt') ?? $image->getAttribute('aria-label') ?? '') !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $attributes
     */
    private static function hasNonEmpty(Element $element, array $attributes): bool
    {
        foreach ($attributes as $attribute) {
            if (trim($element->getAttribute($attribute) ?? '') !== '') {
                return true;
            }
        }
        return false;
    }

    private static function escapeAttribute(string $value): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }

    private static function describe(Element $element): string
    {
        $html = preg_replace('/\s+/', ' ', $element->outerHTML) ?? $element->outerHTML;
        return mb_strimwidth($html, 0, 160, '…');
    }
}
