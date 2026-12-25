<?php

declare(strict_types=1);

namespace Inferno\View;

use Closure;
use InvalidArgumentException;

/**
 * The places in the board's templates that extensions can fill
 * (`@hook('post.author', [...])`), and what fills them: an extension's view,
 * given the hook's data and what its data provider adds, or a closure that
 * returns text (escaped) or SafeHtml (as it is).
 */
final class Hooks
{
    /** Every hook the templates offer, and what each is given besides the page's shared data. */
    public const array NAMES = [
        'layout.head',          // inside <head>: stylesheets, scripts (with @nonce), meta tags
        'layout.end',           // before </body>
        'layout.navigation',    // the main navigation, shown twice: in the header and the menu drawer
        'layout.footer',        // the footer's links
        'forum.index.top',      // the start page, above the forums
        'forum.index.sidebar',  // the start page's sidebar, below the board's boxes
        'thread.top',           // a thread, above its posts: thread, node
        'post.author',          // a post's author column, below the statistics: post, thread, author
        'post.after_message',   // below a post's message and attachments: post, thread
        'member.profile',       // a member's profile, below its header: member
        'account.navigation',   // the account settings menu: section
        'admin.navigation',     // the Admin control panel's menu: section
    ];

    /** @var array<string, list<array{owner: string, handler: string|Closure(array<string, mixed>): mixed, data: Closure|array{0: class-string, 1: string}|null}>> */
    private array $handlers = [];

    /**
     * @param string|Closure(array<string, mixed>): mixed $handler a view name ("acme/hello::badge") or a closure
     *        given the hook's data
     * @param Closure|array{0: class-string, 1: string}|null $data for a view: what it gets besides the hook's data,
     *        from a closure or [Class::class, 'method'] (built by the container) given the hook's data, called
     *        only when the hook is rendered; it returns an array of variables
     */
    public function add(string $hook, string|Closure $handler, string $owner = 'core', Closure|array|null $data = null): void
    {
        if (!in_array($hook, self::NAMES, true)) {
            throw new InvalidArgumentException("The board has no template hook \"{$hook}\".");
        }
        $this->handlers[$hook][] = ['owner' => $owner, 'handler' => $handler, 'data' => $data];
    }

    /**
     * @return list<array{owner: string, handler: string|Closure(array<string, mixed>): mixed, data: Closure|array{0: class-string, 1: string}|null}>
     */
    public function handlers(string $hook): array
    {
        return $this->handlers[$hook] ?? [];
    }
}
