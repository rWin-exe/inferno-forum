<?php

declare(strict_types=1);

namespace Inferno\Alert;

use Inferno\Forum\SuggestionStatus;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\I18n\Translator;
use Inferno\User\UserSummary;

final class Alert
{
    /**
     * @param array<string, scalar> $data
     */
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly ?UserSummary $actor,
        public readonly AlertType $type,
        public readonly string $contentType,
        public readonly int $contentId,
        public readonly array $data,
        public readonly int $createdAt,
        public readonly int $viewedAt,
        public readonly int $readAt,
    ) {
    }

    public bool $isNew {
        get => $this->viewedAt === 0;
    }

    /** Members besides the one named who did the same, in a grouped alert (replies, reactions). */
    public int $others {
        get => in_array($this->type, [AlertType::Reply, AlertType::Reaction], true) ? max(0, (int) ($this->data['others'] ?? 0)) : 0;
    }

    /**
     * Where the alert leads: a route with its parameters and query, so that
     * the website and the API link to the same place.
     *
     * @return array{0: string, 1: array<string, int>, 2: array<string, string>}
     */
    public function target(): array
    {
        return match ($this->type) {
            AlertType::Reply => ['thread.unread', ['id' => $this->contentId], []],
            AlertType::ThreadMoved => ['thread', ['id' => $this->contentId], []],
            AlertType::Warning, AlertType::WarningWithdrawn => ['account.warnings', [], []],
            AlertType::ReportAssigned => ['mod.report', ['id' => $this->contentId], []],
            AlertType::Trophy => ['member', ['id' => $this->userId], ['tab' => 'trophies']],
            AlertType::Expert => ['forum', ['id' => $this->contentId], []],
            AlertType::ScheduledFailed => ['scheduled', [], []],
            AlertType::EarlyPostFailed => ['early-posts', [], []],
            AlertType::ProfileCleaned => ['account', [], []],
            // What was removed is gone for its author: a reply leads to its thread, a thread to its forum.
            AlertType::ContentDeleted, AlertType::ContentRejected => match (true) {
                ($this->data['thread_id'] ?? 0) > 0 => ['thread', ['id' => (int) $this->data['thread_id']], []],
                ($this->data['forum_id'] ?? 0) > 0 => ['forum', ['id' => (int) $this->data['forum_id']], []],
                default => ['alerts', [], []],
            },
            // The profile of the follower or the new member, while the account exists.
            AlertType::Follow, AlertType::Invited => ($this->actor->id ?? 0) > 0 ? ['member', ['id' => $this->actor->id ?? 0], []] : ['alerts', [], []],
            default => match ($this->contentType) {
                'thread' => ['thread', ['id' => $this->contentId], []],
                'profile_post' => ['profile-post', ['id' => $this->contentId], []],
                'group' => ['group', ['id' => $this->contentId], []],
                default => ['post', ['id' => $this->contentId], []],
            },
        };
    }

    /** The alert as a sentence, in the translator's current language. */
    public function text(Translator $translator, ContentTranslations $translations): string
    {
        // What administrators named is kept as they wrote it, and told in the reader's language.
        $named = fn (string $key, Translatable $type, int $id): string => $translations->text($type, $id, 'title', (string) ($this->data[$key] ?? ''));
        $key = match (true) {
            // A mention in a profile post names the profile instead of a thread.
            $this->type === AlertType::Mention && $this->contentType === 'profile_post' => 'mention_profile',
            in_array($this->type, [AlertType::ContentDeleted, AlertType::ContentRejected], true) && $this->contentType === 'thread' => $this->type->value . '_thread',
            // Each status is a sentence of its own.
            $this->type === AlertType::SuggestionStatus => 'suggestion_' . (SuggestionStatus::tryFrom((string) ($this->data['status'] ?? '')) ?? SuggestionStatus::Open)->value,
            $this->others > 0 => $this->type->value . '_others',
            default => $this->type->value,
        };
        $text = $translator->get('alerts.type_' . $key, [
            'others' => $this->others,
            'name' => $this->actor->username ?? $translator->get('common.unknown_member'),
            'title' => $this->type === AlertType::Trophy ? $named('title', Translatable::Trophy, $this->contentId) : (string) ($this->data['title'] ?? ''),
            'emoji' => (string) ($this->data['emoji'] ?? ''),
            'forum' => $named('forum', Translatable::Forum, $this->type === AlertType::Expert ? $this->contentId : (int) ($this->data['forum_id'] ?? 0)),
            'tag' => (string) ($this->data['tag'] ?? ''),
            'group' => $named('group', Translatable::Group, $this->contentType === 'group' ? $this->contentId : (int) ($this->data['group_id'] ?? 0)),
            'part' => (string) ($this->data['part'] ?? ''),
            'field' => $named('field', Translatable::ProfileField, (int) ($this->data['field_id'] ?? 0)),
            'reply' => (string) ($this->data['reply'] ?? ''),
            'count' => (int) ($this->data['count'] ?? 1),
        ]);
        $reason = (string) ($this->data['reason'] ?? '');
        return $reason === '' ? $text : $translator->get('alerts.with_reason', ['text' => $text, 'reason' => $reason]);
    }
}
