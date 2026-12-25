<?php

declare(strict_types=1);

namespace Inferno\EarlyPost;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\ActingMember;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\ContentState;
use Inferno\Forum\DraftService;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\ForumRules;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PostingService;
use Inferno\Forum\PostRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Legal\LegalService;
use Inferno\Moderation\ReplyBans;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\View\Runtime;
use Throwable;

/**
 * Posts early posts once their author's account is active: right after they
 * signed in, or when the address is confirmed or the team approves the
 * account (JoinNotifier). Each is posted as its author, with the rights they
 * have at that moment, through every check a post of theirs goes through.
 */
final readonly class EarlyPublisher
{
    public function __construct(
        private Connection $db,
        private EarlyPosts $early,
        private UserRepository $users,
        private ActingMember $acting,
        private NodeRepository $nodes,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private PostingService $posting,
        private ForumPolicy $policy,
        private ForumRules $rules,
        private ReplyBans $replyBans,
        private DraftService $drafts,
        private AttachmentService $attachments,
        private LegalService $legal,
        private AlertService $alerts,
        private Settings $settings,
        private Logger $logger,
    ) {
    }

    /**
     * Posts what waits for a member, if their account is active and they have
     * accepted the board's documents. An alert tells them of a text that
     * could not be posted.
     */
    public function publishFor(int $userId): EarlyOutcome
    {
        $texts = $this->early->waitingFor($userId);
        $user = $texts !== [] ? $this->users->find($userId) : null;
        if ($user === null) {
            return new EarlyOutcome();
        }
        if ($user->state === UserState::EmailPending || $user->state === UserState::Moderated) {
            return new EarlyOutcome(waiting: $texts);
        }
        if ($this->legal->pendingFor($user) !== []) {
            return new EarlyOutcome(waiting: $texts, documents: true);
        }
        $posted = [];
        $failed = 0;
        foreach ($texts as $early) {
            $result = $this->publish($early);
            if ($result instanceof PostedText) {
                $posted[] = $result;
                $this->forgetDraft($early);
            } elseif ($result !== null && $this->fail($early, $result)) {
                $failed++;
            }
        }
        return new EarlyOutcome($posted, $failed);
    }

    /**
     * Leaves what waits with an account for its owner to look at instead of
     * posting it. A password reset gives an account to whoever receives its
     * mail; as the first proof of the address, it leaves open whether they
     * also wrote what was sent before.
     *
     * @return int how many texts
     */
    public function holdBack(int $userId): int
    {
        return count(array_filter($this->early->waitingFor($userId), fn (EarlyPost $early): bool => $this->fail($early, 'reset')));
    }

    /** Whether its author could post it by hand now, in the editor it was meant for. */
    public function isOpenTo(Visitor $author, EarlyPost $early): bool
    {
        return is_array($this->placeFor($author, $early));
    }

    /**
     * Puts a text into its author's draft for the same place, below what the
     * draft holds already, so that they can change it and post it by hand.
     *
     * @return Thread|Node|null the thread or forum whose editor holds it now, null when they cannot write there
     * @throws ValidationException when the draft has no room for it
     */
    public function moveToDraft(Visitor $author, EarlyPost $early): Thread|Node|null
    {
        $place = $this->placeFor($author, $early);
        if (!is_array($place)) {
            return null;
        }
        [$node, $thread] = $place;
        $key = self::draftKey($node, $thread);
        $draft = $this->drafts->get($early->userId, $key);
        $written = mb_trim($draft['message'] ?? '');
        $message = $written === '' || $written === mb_trim($early->message) ? $early->message : $written . "\n\n" . $early->message;
        if ($written !== '' && mb_strlen($message) > $this->settings->int(Setting::MaxMessageLength)) {
            throw new ValidationException(['message' => Runtime::translator()->get('early.draft_full')]);
        }
        $title = $draft['extra']['title'] ?? '';
        $title = is_string($title) && trim($title) !== '' ? $title : $early->title;
        // The files of both wait together from now on.
        $files = ($draft['attachment_key'] ?? '') !== '' ? $draft['attachment_key'] : $early->attachmentKey;
        $this->db->transaction(function () use ($early, $key, $message, $thread, $title, $files): void {
            if ($early->attachmentKey !== '' && $early->attachmentKey !== $files) {
                $this->attachments->joinPending($early->attachmentKey, $files, $early->userId);
            }
            $this->drafts->save($early->userId, $key, $message, $thread !== null ? [] : ['title' => $title], $files);
            $this->early->delete($early->userId, $early->id);
        });
        return $thread ?? $node;
    }

    /**
     * Posts one text as its author. Whoever takes the text posts it, in the
     * same transaction: it is never posted twice, and stays as it was when
     * posting fails.
     *
     * @return PostedText|string|null the post, or why it failed (EarlyPost::FAILURES),
     *         or null when another request posted or removed it first
     */
    private function publish(EarlyPost $early): PostedText|string|null
    {
        $author = $this->acting->visitor($early->userId, $early->ip);
        if ($author === null) {
            return 'author';
        }
        $place = $this->placeFor($author, $early);
        if (!is_array($place)) {
            return $place;
        }
        [$node, $thread] = $place;
        // The rules they accepted with the text count, unless a new version came since.
        $consent = $early->rulesVersion > 0 && $early->rulesVersion === $node->rulesVersion;
        if (!$consent && $this->rules->mustAccept($author, $node)) {
            return 'rules';
        }
        try {
            return $this->db->transaction(function () use ($early, $author, $node, $thread, $consent): ?PostedText {
                if (!$this->early->take($early)) {
                    return null;
                }
                $this->rules->confirm($author, $node, $consent);
                if ($thread !== null) {
                    $post = $this->posting->reply($author, $thread, $node, $early->message, $early->attachmentKey, flood: false);
                    return new PostedText($thread, $post, isThread: false, isHeld: $post->state === ContentState::Moderated);
                }
                $started = $this->posting->createThread(
                    $author,
                    $node,
                    $early->title,
                    $early->message,
                    $early->attachmentKey,
                    prefixId: $early->prefixId,
                    type: $early->type,
                    tags: $this->policy->canTag($author, $node) ? $early->tags : [],
                    flood: false,
                    answers: $early->answers,
                );
                $post = $this->posts->find($started->firstPostId) ?? throw new \LogicException('Post vanished during creation.');
                return new PostedText($started, $post, isThread: true, isHeld: $started->state === ContentState::Moderated);
            });
        } catch (ForbiddenException) {
            return 'permission';
        } catch (ValidationException) {
            return 'invalid';
        } catch (Throwable $e) {
            $this->logger->error("A text written before signing in could not be posted: {$e->getMessage()}", ['exception' => $e, 'early_post' => $early->id]);
            return 'error';
        }
    }

    /** Keeps a text that is not posted, with the reason, and tells its author. */
    private function fail(EarlyPost $early, string $reason): bool
    {
        if (!$this->early->markFailed($early, $reason)) {
            return false;
        }
        $this->logger->info('A text written before signing in was not posted.', ['early_post' => $early->id, 'reason' => $reason]);
        $this->alerts->send($early->userId, null, AlertType::EarlyPostFailed, 'early_post', $early->id, ['title' => $early->title, 'reply' => $early->isReply() ? 1 : 0]);
        return true;
    }

    /**
     * Where a text belongs, if its author may write there now.
     *
     * @return array{Node, Thread|null}|string the forum and, for a reply, the
     *         thread; or why they may not (EarlyPost::FAILURES)
     */
    private function placeFor(Visitor $author, EarlyPost $early): array|string
    {
        if (!$early->isReply()) {
            $node = $this->nodes->find($early->nodeId);
            return match (true) {
                $node === null || $node->type !== NodeType::Forum || !$this->policy->canViewNode($author, $node) => 'gone',
                $this->policy->canPostThread($author, $node) => [$node, null],
                default => $node->allowPosting ? 'permission' : 'closed',
            };
        }
        // The thread may have been merged into another one, or moved to another forum.
        $thread = $this->threads->find($early->threadId) ?? $this->threads->find($this->threads->redirectTarget($early->threadId) ?? 0);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        return match (true) {
            $thread === null || $node === null || !$this->policy->canViewThread($author, $thread) => 'gone',
            !$this->policy->canReply($author, $thread, $node) => $thread->isLocked || !$node->allowPosting ? 'closed' : 'permission',
            $this->replyBans->against($author, $thread) !== null => 'permission',
            default => [$node, $thread],
        };
    }

    /** The draft a member has for a place (DraftService). */
    private static function draftKey(Node $node, ?Thread $thread): string
    {
        return $thread !== null ? 'thread:' . $thread->id : 'node:' . $node->id;
    }

    /** The draft a member's browser saved of the same text would only invite them to post it again. */
    private function forgetDraft(EarlyPost $early): void
    {
        $key = $early->isReply() ? 'thread:' . $early->threadId : 'node:' . $early->nodeId;
        $draft = mb_trim($this->drafts->get($early->userId, $key)['message'] ?? '');
        if ($draft !== '' && str_starts_with(mb_trim($early->message), $draft)) {
            $this->drafts->delete($early->userId, $key);
        }
    }
}
