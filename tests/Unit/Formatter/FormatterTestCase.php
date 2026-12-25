<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node as DomNode;
use Inferno\Formatter\AttachmentRef;
use Inferno\Formatter\FormatOptions;
use Inferno\Formatter\FormattedMessage;
use Inferno\Formatter\Formatter;
use Inferno\Formatter\MentionResolver;
use Inferno\User\UserSummary;
use PHPUnit\Framework\TestCase;

abstract class FormatterTestCase extends TestCase
{
    /**
     * Elements the formatter may emit, and the attributes allowed on each.
     */
    protected const array ALLOWED = [
        'p' => ['data-link-card', 'data-embed', 'data-embed-id', 'data-embed-start'], 'br' => [], 'strong' => [], 'em' => [], 'del' => [], 'hr' => [], 'pre' => ['tabindex', 'dir'],
        'code' => ['class', 'data-lang'],
        'a' => ['href', 'rel', 'title', 'class', 'data-user-id'],
        'img' => ['src', 'alt', 'title', 'loading', 'decoding', 'referrerpolicy', 'width', 'height'],
        'ul' => ['dir'], 'ol' => ['start', 'dir'], 'bdi' => [], 'li' => ['class'],
        'input' => ['type', 'disabled', 'checked'],
        'label' => [],
        'blockquote' => ['class', 'data-post-id', 'dir'],
        'div' => ['class'],
        'span' => ['class', 'tabindex', 'data-user-id', 'data-image', 'data-image-host', 'data-image-alt', 'data-emoji', 'title'],
        'details' => ['class', 'dir'], 'summary' => [],
        'h3' => [], 'h4' => [], 'h5' => [],
        'table' => ['class', 'dir'], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => ['class'], 'td' => ['class'],
    ];

    /** Void elements in the formatter's output. */
    private const array VOID = ['br', 'hr', 'img', 'input'];

    protected static function resolver(): MentionResolver
    {
        return new class implements MentionResolver {
            /** @var list<list<string>> */
            public array $calls = [];

            public function resolve(array $names): array
            {
                $this->calls[] = $names;
                $known = ['bob' => 7, 'lisa marie' => 8, 'zoë' => 9, 'o.neil' => 10];
                $result = [];
                foreach ($names as $name) {
                    $key = mb_strtolower($name);
                    if (isset($known[$key])) {
                        $result[$key] = new UserSummary($known[$key], $key === 'lisa marie' ? 'Lisa Marie' : ucfirst($key));
                    }
                }
                return $result;
            }
        };
    }

    protected static function options(bool $inline = false, bool $allowImages = true, bool $nofollow = true): FormatOptions
    {
        return new FormatOptions(
            inline: $inline,
            allowImages: $allowImages,
            nofollowLinks: $nofollow,
            memberUrl: static fn (UserSummary $user): string => '/members/' . $user->id,
            postUrl: static fn (int $id): string => '/posts/' . $id,
            attachment: static fn (int $id): ?AttachmentRef => match ($id) {
                5 => new AttachmentRef(5, '/attachments/5', '/attachments/5/thumb', 'cat.png', true, 800, 600),
                6 => new AttachmentRef(6, '/attachments/6', '', 'report.pdf', false),
                7 => new AttachmentRef(7, 'javascript:alert(1)', '', 'evil.png', true),
                default => null,
            },
            siteHost: 'forum.example',
        );
    }

    protected function format(string $source, ?FormatOptions $options = null, ?MentionResolver $resolver = null): FormattedMessage
    {
        return new Formatter($resolver ?? self::resolver())->format($source, $options ?? self::options());
    }

    protected function html(string $source, ?FormatOptions $options = null): string
    {
        return $this->format($source, $options)->html;
    }

    /**
     * Asserts that $html only contains allowed elements/attributes, safe URLs,
     * and that the browser parse tree is exactly the tree we emitted (i.e. the
     * HTML parser did not have to repair or restructure anything).
     */
    protected function assertSafeHtml(string $html, string $context = ''): void
    {
        $message = $context !== '' ? "Input: {$context}\nOutput: {$html}" : $html;

        self::assertDoesNotMatchRegularExpression('/<\s*(script|style|iframe|object|embed|svg|math|meta|link|base|form|textarea|noscript|template|body|html)\b/i', $html, $message);
        self::assertDoesNotMatchRegularExpression('/<[a-z][^>]*\sstyle\s*=/i', $html, $message);
        self::assertDoesNotMatchRegularExpression('/<[a-z][^>]*\sid\s*=/i', $html, $message);

        $document = HTMLDocument::createFromString('<!doctype html><html><head></head><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $body = $document->body;
        self::assertNotNull($body);

        $tree = [];
        $this->walk($body, 0, $tree, $message);
        self::assertSame($this->emittedStructure($html), $tree, "HTML parser restructured the output.\n" . $message);
    }

    /**
     * @param list<string> $tree
     */
    private function walk(DomNode $node, int $depth, array &$tree, string $message): void
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof Element) {
                continue;
            }
            $name = strtolower($child->localName);
            self::assertArrayHasKey($name, self::ALLOWED, "Disallowed element <{$name}>.\n" . $message);
            foreach ($child->attributes as $attribute) {
                $attr = strtolower($attribute->name);
                self::assertContains($attr, self::ALLOWED[$name], "Disallowed attribute {$attr} on <{$name}>.\n" . $message);
                self::assertDoesNotMatchRegularExpression('/^on/i', $attr, $message);
                if ($attr === 'href' || $attr === 'src') {
                    $this->assertSafeUrl($attribute->value, $attr === 'src', $message);
                }
            }
            if ($name === 'input') {
                self::assertSame('checkbox', $child->getAttribute('type'), $message);
                self::assertTrue($child->hasAttribute('disabled'), $message);
            }
            $tree[] = str_repeat(' ', $depth) . $name;
            $this->walk($child, $depth + 1, $tree, $message);
        }
    }

    private function assertSafeUrl(string $url, bool $image, string $message): void
    {
        $value = strtolower(trim($url));
        self::assertDoesNotMatchRegularExpression('/^\s*(javascript|vbscript|data|file):/i', $value, $message);
        $allowed = $image
            ? preg_match('~^(https?://|/(?![/\\\\]))~', $value)
            : preg_match('~^(https?://|mailto:|/(?![/\\\\]))~', $value);
        self::assertSame(1, $allowed, "Unexpected URL '{$url}'.\n" . $message);
    }

    /**
     * Element structure as emitted (we never output raw "<" in text, so a
     * simple tag scanner is exact for our own output).
     *
     * @return list<string>
     */
    private function emittedStructure(string $html): array
    {
        preg_match_all('~<(/?)([a-z][a-z0-9]*)\b[^>]*>~i', $html, $matches, PREG_SET_ORDER);
        $tree = [];
        $depth = 0;
        foreach ($matches as $match) {
            $name = strtolower($match[2]);
            if ($match[1] === '/') {
                $depth--;
                continue;
            }
            $tree[] = str_repeat(' ', $depth) . $name;
            if (!in_array($name, self::VOID, true)) {
                $depth++;
            }
        }
        return $tree;
    }
}
