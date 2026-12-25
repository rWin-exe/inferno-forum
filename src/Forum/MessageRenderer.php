<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Attachment\Attachment;
use Inferno\Attachment\AttachmentService;
use Inferno\Formatter\AttachmentRef;
use Inferno\Formatter\ExternalImages;
use Inferno\Formatter\FormatOptions;
use Inferno\Formatter\FormattedMessage;
use Inferno\Formatter\Formatter;
use Inferno\Kernel\BoardAddress;
use Inferno\Media\ImageProxy;
use Inferno\Routing\Router;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\GroupMention;
use Inferno\User\UserSummary;

/**
 * Bridges the formatter with board specifics: member/post URLs, attachment
 * lookups, the site host for link classification and how images from other
 * sites appear (Setting::ExternalImages).
 */
final readonly class MessageRenderer
{
    public function __construct(
        private Formatter $formatter,
        private Router $router,
        private AttachmentService $attachments,
        private BoardAddress $address,
        private Settings $settings,
        private ImageProxy $imageProxy,
    ) {
    }

    /**
     * The version stored with rendered HTML: the formatter's, combined with
     * how images from other sites are shown and the directory of the website
     * the board is in, which links and files begin with. Messages rendered
     * with another version are rendered again when they are next shown.
     */
    public function version(): int
    {
        $version = Formatter::VERSION * 10 + match ($this->externalImages()) {
            ExternalImages::Proxy, ExternalImages::Direct => 0,
            ExternalImages::Consent => 1,
            ExternalImages::Links => 2,
        };
        return $this->address->path === '' ? $version : $version + 10_000 * (1 + crc32($this->address->path) % 200_000);
    }

    public function externalImages(): ExternalImages
    {
        return match ($this->settings->string(Setting::ExternalImages)) {
            'consent' => ExternalImages::Consent,
            'links' => ExternalImages::Links,
            default => ExternalImages::Proxy,
        };
    }

    /**
     * @param list<Attachment> $available attachments the message may embed
     * @param bool $groupMentions whether "@name" may name a group (forum posts)
     */
    public function render(string $source, array $available = [], bool $inline = false, bool $allowImages = true, bool $groupMentions = false): FormattedMessage
    {
        $byId = [];
        foreach ($available as $attachment) {
            $byId[$attachment->id] = $attachment;
        }

        $options = new FormatOptions(
            inline: $inline,
            allowImages: $allowImages,
            nofollowLinks: true,
            memberUrl: fn (UserSummary $u): string => $this->router->url('member', ['id' => $u->id, 'slug' => Str::slug($u->username)]),
            postUrl: fn (int $postId): string => $this->router->url('post', ['id' => $postId]),
            attachment: fn (int $id): ?AttachmentRef => isset($byId[$id]) ? $this->reference($byId[$id]) : null,
            siteHost: \Uri\Rfc3986\Uri::parse($this->address->origin)?->getHost() ?? '',
            directory: $this->address->path,
            externalImages: $this->externalImages(),
            imageProxy: $this->imageProxy->url(...),
            groupMentions: $groupMentions,
            groupUrl: fn (GroupMention $group): string => $this->router->url('members', [], ['group' => $group->id]),
        );
        return $this->formatter->format($source, $options);
    }

    public function reference(Attachment $attachment): AttachmentRef
    {
        $url = $this->router->url('attachment', ['id' => $attachment->id]);
        return new AttachmentRef(
            id: $attachment->id,
            url: $url,
            thumbnailUrl: $attachment->hasThumbnail ? $this->router->url('attachment.thumbnail', ['id' => $attachment->id]) : $url,
            filename: $attachment->filename,
            isImage: $attachment->isImage,
            width: $attachment->width,
            height: $attachment->height,
            animated: $attachment->animated,
        );
    }

    public function attachments(): AttachmentService
    {
        return $this->attachments;
    }
}
