<?php

declare(strict_types=1);

namespace Inferno\Website;

use Inferno\Auth\ActingMember;
use Inferno\Database\Connection;
use Inferno\Formatter\Formatter;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PostingService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\ThreadType;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Support\Str;

/**
 * Starts the thread that holds the comments on a page: named after the page,
 * with its description and a link to it, by the member the administrators
 * chose for the website and with that member's rights.
 */
final readonly class PageDiscussions
{
    private const int TITLE_LENGTH = 150;

    public function __construct(
        private Connection $db,
        private Websites $websites,
        private WebsitePages $pages,
        private PageReader $reader,
        private NodeRepository $nodes,
        private ThreadRepository $threads,
        private ForumPolicy $policy,
        private PostingService $posting,
        private ActingMember $members,
    ) {
    }

    /** The thread with the comments on a page, whatever its state; null when it has none yet. */
    public function find(string $address): ?Thread
    {
        $id = $this->pages->threadOf($address);
        return $id > 0 ? $this->threads->find($id) : null;
    }

    /**
     * The page's thread, started if it has none. Why that was not possible
     * is kept for the administrators.
     *
     * @throws WebsiteException
     */
    public function start(Website $site, string $address): Thread
    {
        $thread = $this->find($address);
        if ($thread !== null) {
            return $thread;
        }
        try {
            $thread = $this->open($site, $address);
        } catch (WebsiteException $e) {
            $this->websites->note($site, new WebsiteProblem($e->problem->kind, $e->problem->details, $address));
            throw $e;
        }
        $this->websites->note($site, null);
        return $thread;
    }

    /** @throws WebsiteException */
    private function open(Website $site, string $address): Thread
    {
        $node = $this->nodes->tree()->get($site->nodeId);
        if ($node === null || $node->type !== NodeType::Forum) {
            throw WebsiteException::because('no_forum');
        }
        $author = $this->members->visitor($site->userId);
        if ($author === null) {
            throw WebsiteException::because('no_account');
        }
        if (!$this->policy->canPostThread($author, $node)) {
            throw WebsiteException::because('not_allowed', ['member' => $author->user->username ?? '', 'forum' => $node->title]);
        }
        $page = $this->reader->read($site, $address);

        try {
            return $this->db->transaction(function () use ($site, $node, $author, $page): Thread {
                $existing = $this->pages->claim($site, $page->addresses[0], $page->title);
                $thread = $existing > 0 ? $this->threads->find($existing) : null;
                $thread ??= $this->posting->createThread(
                    $author,
                    $node,
                    Str::limit($page->title, self::TITLE_LENGTH, '…'),
                    ($page->description !== '' ? Formatter::escapeText($page->description) . "\n\n" : '') . $page->addresses[0],
                    type: $node->mode->typeFor(ThreadType::Discussion),
                    flood: false,
                );
                $this->pages->remember($site, $page->addresses, $page->title, $thread->id);
                return $thread;
            });
        } catch (ForbiddenException) {
            throw WebsiteException::because('not_allowed', ['member' => $author->user->username ?? '', 'forum' => $node->title]);
        } catch (ValidationException $e) {
            throw WebsiteException::because('refused', ['reason' => (string) (array_first($e->errors) ?? $e->getMessage())]);
        }
    }
}
