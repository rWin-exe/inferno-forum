<?php

declare(strict_types=1);

namespace Inferno\Formatter;

use Closure;
use Inferno\User\GroupMention;
use Inferno\User\UserSummary;

/**
 * Rendering options for one format() call.
 *
 * The closures connect the formatter to the application without coupling it
 * to the router: memberUrl(UserSummary): string, groupUrl(GroupMention):
 * string, postUrl(int): string, attachment(int): ?AttachmentRef,
 * and imageProxy(string $url): string, the board's address that serves an
 * image from another site.
 */
final readonly class FormatOptions
{
    /**
     * @param (Closure(UserSummary): string)|null $memberUrl
     * @param (Closure(int): string)|null $postUrl
     * @param (Closure(int): ?AttachmentRef)|null $attachment
     * @param (Closure(string): string)|null $imageProxy
     * @param (Closure(GroupMention): string)|null $groupUrl
     */
    public function __construct(
        /** Signature mode: inline markup and line breaks only. */
        public bool $inline = false,
        public bool $allowImages = true,
        /** rel="nofollow ugc noopener" on external links (noopener is always added). */
        public bool $nofollowLinks = true,
        public ?Closure $memberUrl = null,
        public ?Closure $postUrl = null,
        public ?Closure $attachment = null,
        /** Host of this board; links to it are treated as internal. */
        public string $siteHost = '',
        /** The directory of the website this board is in; a link to "/pages/rules" leads there. */
        public string $directory = '',
        public ExternalImages $externalImages = ExternalImages::Direct,
        public ?Closure $imageProxy = null,
        /** Whether "@name" may name a group as well as a member (forum posts). */
        public bool $groupMentions = false,
        public ?Closure $groupUrl = null,
    ) {
    }
}
