<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Attachment\Attachment;
use Inferno\Attachment\AttachmentException;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Conversation\ConversationService;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\PostRepository;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\ByteRange;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Http\StreamResponse;
use Inferno\Kernel\Config;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Inferno\Storage\StorageException;
use Inferno\Support\Logger;
use Inferno\Support\Value;
use Inferno\View\Engine;
use Time\Duration;

final class AttachmentController extends Controller
{
    public function __construct(
        private readonly AttachmentService $attachments,
        private readonly PostRepository $posts,
        private readonly ThreadRepository $threads,
        private readonly ForumPolicy $policy,
        private readonly ConversationService $conversations,
        private readonly MessageRenderer $renderer,
        private readonly RateLimiter $limiter,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly Engine $view,
    ) {
    }

    #[Post('/attachments/upload', name: 'attachment.upload', middleware: [RequireMember::class])]
    public function upload(Request $request, Visitor $visitor): Response
    {
        if (!$visitor->canInAnyNode(Permission::UploadAttachments) && !$this->conversations->mayAttach($visitor)) {
            throw new ForbiddenException();
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('upload', (string) $visitor->id), 40, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $key = preg_replace('/[^a-z0-9-]/', '', $request->string('attachment_key')) ?? '';
        $file = $request->file('file');
        if ($key === '' || $file === null) {
            return $this->json(['error' => $this->t('attachments.upload_failed')], 422);
        }

        try {
            $attachment = $this->attachments->upload($visitor->id, $file, $key);
        } catch (AttachmentException $e) {
            return $this->json(['error' => $this->t($e->getMessage(), $e->arguments)], 422);
        }

        $reference = $this->renderer->reference($attachment);
        return $this->json([
            'id' => $attachment->id,
            'filename' => $attachment->filename,
            'is_image' => $attachment->isImage,
            'thumbnail' => $reference->thumbnailUrl,
            'url' => $reference->url,
            'markdown' => '[attach=' . $attachment->id . ']',
            'delete_url' => $this->url('attachment.delete', ['id' => $attachment->id]),
            'html' => $this->view->render('partials/_file-chip', ['file' => $attachment, 'attached' => false, 'removed' => false]),
        ]);
    }

    #[Get('/attachments/{id:int}', name: 'attachment')]
    public function show(Request $request, Visitor $visitor, int $id): Response
    {
        return $this->serve($request, $visitor, $id, thumbnail: false);
    }

    #[Get('/attachments/{id:int}/thumbnail', name: 'attachment.thumbnail')]
    public function thumbnail(Request $request, Visitor $visitor, int $id): Response
    {
        return $this->serve($request, $visitor, $id, thumbnail: true);
    }

    #[Post('/attachments/{id:int}/delete', name: 'attachment.delete', middleware: [RequireMember::class])]
    public function delete(Visitor $visitor, int $id): Response
    {
        $attachment = $this->attachments->find($id);
        // Only pending (not yet posted) uploads can be removed here, by their uploader.
        if ($attachment === null || $attachment->userId !== $visitor->id || $attachment->contentId !== 0) {
            $this->notFound();
        }
        $this->attachments->delete($attachment);
        return $this->json(['deleted' => true]);
    }

    private function serve(Request $request, Visitor $visitor, int $id, bool $thumbnail): Response
    {
        $attachment = $this->attachments->find($id);
        if ($attachment === null || !$this->canView($visitor, $attachment)) {
            $this->notFound();
        }

        $preview = $thumbnail && $attachment->hasThumbnail;
        $etag = '"' . substr($attachment->fileHash, 0, 32) . ($thumbnail ? '-t' : '') . '"';
        $headers = [
            'Content-Type' => $preview ? 'image/webp' : $attachment->mime,
            'Content-Disposition' => ($attachment->isImage ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($attachment->filename),
            'Cache-Control' => 'private, max-age=86400',
            'ETag' => $etag,
            // Files are never interpreted as documents of this origin.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
        if (!$preview) {
            // Players seek in videos and downloads resume with ranges of the file.
            $headers['Accept-Ranges'] = 'bytes';
        }
        if (($request->header('if-none-match') ?? '') === $etag) {
            return new Response('', 304, $headers);
        }
        $range = $preview ? null : ByteRange::fromRequest($request->header('range'), $request->header('if-range'), $etag, $attachment->fileSize);
        if ($range === false) {
            return new Response('', 416, [...$headers, 'Content-Range' => 'bytes */' . $attachment->fileSize]);
        }
        // A video fetched in pieces is one view.
        if (!$thumbnail && ($range === null || $range->first === 0)) {
            $this->attachments->recordView($attachment->id);
        }

        // Let the web server send files kept on this server when configured (nginx X-Accel-Redirect).
        $accelPrefix = Value::string($this->config->get('app.accel_redirect_prefix'));
        $local = $this->attachments->localPath($attachment, $thumbnail);
        if ($accelPrefix !== '' && $local !== null) {
            if (!is_file($local)) {
                $this->notFound();
            }
            $key = $preview ? $attachment->storageKey . '.thumb.webp' : $attachment->storageKey;
            return new Response('', 200, [...$headers, 'X-Accel-Redirect' => rtrim($accelPrefix, '/') . '/' . $key]);
        }

        try {
            $stream = $this->attachments->open($attachment, $thumbnail, $range->first ?? 0, $range?->length);
        } catch (StorageException $e) {
            $this->logger->error('An attachment could not be read from storage.', ['attachment' => $attachment->id, 'error' => $e->getMessage()]);
            return new Response('', 503, ['Retry-After' => '30', 'Cache-Control' => 'no-store']);
        }
        if ($stream === null) {
            $this->notFound();
        }
        $length = $range->length ?? StreamResponse::remaining($stream);
        $headers['Content-Length'] = (string) $length;
        if ($range !== null) {
            return new StreamResponse($stream, $length, 206, [...$headers, 'Content-Range' => $range->contentRange()]);
        }
        return new StreamResponse($stream, $length, 200, $headers);
    }

    private function canView(Visitor $visitor, Attachment $attachment): bool
    {
        if ($attachment->contentId === 0) {
            return $attachment->userId === $visitor->id;
        }
        if ($attachment->contentType === ConversationService::CONTENT_TYPE) {
            return $this->conversations->canOpenFiles($visitor, $attachment->contentId);
        }
        if ($attachment->contentType !== 'post') {
            return false;
        }
        $post = $this->posts->find($attachment->contentId);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        return $post !== null && $thread !== null
            && $this->policy->canViewPost($visitor, $post, $thread)
            && $visitor->can(Permission::ViewAttachments, $thread->nodeId);
    }
}
