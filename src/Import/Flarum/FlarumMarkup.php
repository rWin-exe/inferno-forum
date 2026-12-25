<?php

declare(strict_types=1);

namespace Inferno\Import\Flarum;

use Closure;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Import\Markup\S9eXmlParser;

/**
 * Flarum's stored text as the board's Markdown+. Flarum keeps every post
 * as the XML of s9e/TextFormatter, written by its Markdown and BBCode
 * extensions, mentions, emoji and fof/upload's file tags. Mentions of
 * members become @mentions of their names here, mentions of posts ("reply
 * to") a link to the post, mentions of groups and tags their names as
 * text, and files of fof/upload that the import brought over [attach=…].
 */
final class FlarumMarkup
{
    /** The path of a file fof/upload stored itself, in its address. */
    private const string FILE_ADDRESS = '~/assets/files/([^\s?#"\'<>]+)~';

    /** fof/upload's tags for a file in a post. */
    private const array UPLOAD_TAGS = ['upl-file', 'upl-image', 'upl-image-preview', 'upl-text-preview'];

    /**
     * @param Closure(int): ?string $member the board's name of a Flarum member, by their id
     * @param Closure(int): ?array{id: int, username: string} $post a Flarum post as imported: its id here
     *        and the name it is shown under
     */
    public function __construct(private readonly Closure $member, private readonly Closure $post)
    {
    }

    public function parse(string $stored): MarkupNode
    {
        if (S9eXmlParser::isXml($stored)) {
            return new S9eXmlParser()->parse($stored);
        }
        $root = new MarkupNode();
        $root->append($stored);
        return $root;
    }

    /**
     * The files of fof/upload a text shows, in the order they appear: by
     * their id ("uuid:…", from fof/upload's tags) and by the path in their
     * address ("path:…", from images and links to them).
     *
     * @return list<string>
     */
    public function uploads(MarkupNode $tree): array
    {
        $found = [];
        foreach ($tree->children as $child) {
            if (!$child instanceof MarkupNode) {
                continue;
            }
            if (in_array($child->tag, self::UPLOAD_TAGS, true) && $child->attribute('uuid') !== '') {
                $found['uuid:' . $child->attribute('uuid')] = true;
            }
            $path = match ($child->tag) {
                'img' => self::path($child->attribute('src') ?: $child->text()),
                'url' => self::path($child->attribute('url')),
                'upl-image', 'upl-image-preview', 'upl-text-preview' => self::path($child->attribute('url')),
                default => null,
            };
            if ($path !== null) {
                $found[$path] = true;
            }
            foreach ($this->uploads($child) as $inner) {
                $found[$inner] = true;
            }
        }
        return array_keys($found);
    }

    /**
     * @param array<string, int> $files a file as uploads() names it => the board's attachment
     * @param array<string, string> $addresses a file not brought over ("uuid:…") => where it was
     */
    public function write(MarkupNode $tree, array $files = [], array $addresses = []): string
    {
        return new MarkdownWriter(
            attachment: static fn (array $attributes, string $text): ?int => isset($attributes['id']) ? (int) $attributes['id'] : null,
            member: fn (string $id, string $text): ?string => ctype_digit($id) ? ($this->member)((int) $id) : null,
        )->write($this->convert($tree, $files, $addresses));
    }

    /** Words without any formatting (a member's bio, say). */
    public function plain(string $stored): string
    {
        return trim(preg_replace('/[ \t]+/u', ' ', $this->parse($stored)->text()) ?? '');
    }

    /**
     * @param array<string, int> $files
     * @param array<string, string> $addresses
     */
    private function convert(MarkupNode $node, array $files, array $addresses): MarkupNode
    {
        $copy = new MarkupNode($node->tag, $node->attributes, $node->source);
        foreach ($node->children as $child) {
            $copy->append(is_string($child) ? $child : $this->element($child, $files, $addresses));
        }
        return $copy;
    }

    /**
     * @param array<string, int> $files
     * @param array<string, string> $addresses
     */
    private function element(MarkupNode $node, array $files, array $addresses): MarkupNode|string
    {
        switch ($node->tag) {
            case 'usermention':
                $name = $node->attribute('displayname') ?: ltrim(trim($node->text()), '@"');
                // The board's name of the member, or this text when they were not imported.
                $mention = new MarkupNode('member', ['default' => $node->attribute('id')]);
                $mention->append('@' . $name);
                return $mention;
            case 'postmention':
                // A reply to a post: a link to it, under its author's name here.
                $post = ctype_digit($node->attribute('id')) ? ($this->post)((int) $node->attribute('id')) : null;
                $label = '@' . ($post['username'] ?? ($node->attribute('displayname') ?: ltrim(trim($node->text()), '@"')));
                if ($post === null) {
                    return self::nobody($label);
                }
                $link = new MarkupNode('url', ['url' => '/posts/' . $post['id']]);
                $link->append($label);
                return $link;
            case 'groupmention':
                // The board has no mentions of groups.
                return self::nobody('@' . ($node->attribute('groupname') ?: ltrim(trim($node->text()), '@"')));
            case 'tagmention':
                return '#' . ($node->attribute('tagname') ?: ltrim(trim($node->text()), '#'));
            case 'emoji':
                return self::emoji($node);
            case 'img':
                $attachment = $files[self::path($node->attribute('src') ?: $node->text()) ?? ''] ?? null;
                return $attachment !== null ? new MarkupNode('attachment', ['id' => (string) $attachment]) : $this->convert($node, $files, $addresses);
            case 'url':
                $attachment = $files[self::path($node->attribute('url')) ?? ''] ?? null;
                return $attachment !== null ? new MarkupNode('attachment', ['id' => (string) $attachment]) : $this->convert($node, $files, $addresses);
            default:
                return in_array($node->tag, self::UPLOAD_TAGS, true) ? self::upload($node, $files, $addresses) : $this->convert($node, $files, $addresses);
        }
    }

    /**
     * A file of fof/upload: the board's attachment when it was brought over;
     * otherwise an image or a link to where it was (its tag names that for
     * images; fof/upload's table for other files), or its name.
     *
     * @param array<string, int> $files
     * @param array<string, string> $addresses
     */
    private static function upload(MarkupNode $node, array $files, array $addresses): MarkupNode|string
    {
        $attachment = $files['uuid:' . $node->attribute('uuid')] ?? $files[self::path($node->attribute('url')) ?? ''] ?? null;
        if ($attachment !== null) {
            return new MarkupNode('attachment', ['id' => (string) $attachment]);
        }
        $url = $node->attribute('url') ?: ($addresses['uuid:' . $node->attribute('uuid')] ?? '');
        $name = trim($node->text()) ?: $node->attribute('alt');
        if ($url !== '' && in_array($node->tag, ['upl-image', 'upl-image-preview'], true)) {
            return new MarkupNode('img', ['src' => $url]);
        }
        if ($url === '') {
            return $name;
        }
        $link = new MarkupNode('url', ['url' => $url]);
        $link->append($name !== '' ? $name : $url);
        return $link;
    }

    /** A mention that names no member here: its text, which the writer keeps from being taken for a mention. */
    private static function nobody(string $text): MarkupNode
    {
        $node = new MarkupNode('member', ['default' => '']);
        $node->append($text);
        return $node;
    }

    /**
     * An emoji as the character it stands for: s9e keeps an emoji typed as
     * a shortcut (":)") with its code points ("1f642") beside it.
     */
    private static function emoji(MarkupNode $node): string
    {
        $text = $node->text();
        $sequence = $node->attribute('seq', 'tseq');
        if (preg_match('/[^\x00-\x7F]/', $text) === 1 || preg_match('/^[0-9a-f]{2,6}(?:-[0-9a-f]{2,6})*$/i', $sequence) !== 1) {
            return $text;
        }
        $characters = '';
        foreach (explode('-', $sequence) as $hex) {
            $codePoint = (int) hexdec($hex);
            if ($codePoint > 0x10FFFF || ($codePoint >= 0xD800 && $codePoint <= 0xDFFF)) {
                return $text;
            }
            $characters .= mb_chr($codePoint, 'UTF-8');
        }
        return $characters;
    }

    /** "path:2024-01-15/name.png" for the address of a file fof/upload stored itself, else null. */
    private static function path(string $address): ?string
    {
        return preg_match(self::FILE_ADDRESS, $address, $m) === 1 ? 'path:' . rawurldecode($m[1]) : null;
    }
}
