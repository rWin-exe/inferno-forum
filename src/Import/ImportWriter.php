<?php

declare(strict_types=1);

namespace Inferno\Import;

use DateTimeImmutable;
use Inferno\Admin\Maintenance;
use Inferno\Attachment\Attachment;
use Inferno\Attachment\AttachmentException;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Oidc\Providers;
use Inferno\Cache\Cache;
use Inferno\Cache\GuestPageVersion;
use Inferno\Console\Output;
use Inferno\Conversation\ConversationFolders;
use Inferno\Conversation\ConversationService;
use Inferno\Database\Connection;
use Inferno\Emoji\CustomEmoji;
use Inferno\Emoji\EmojiException;
use Inferno\Emoji\EmojiLibrary;
use Inferno\Emoji\EmojiRepository;
use Inferno\Formatter\Internal\Emoji;
use Inferno\Forum\ForumMode;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\PrefixStyle;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\TagService;
use Inferno\Forum\ThreadSort;
use Inferno\Group\GroupAccess;
use Inferno\Group\GroupMembership;
use Inferno\Group\RequestState;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Moderation\MacroSteps;
use Inferno\Page\PageAudience;
use Inferno\Page\PagePlacement;
use Inferno\Page\PageService;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Poll\PollResults;
use Inferno\Profile\ProfileFieldService;
use Inferno\Profile\ProfilePost;
use Inferno\Profile\ProfilePostService;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Statistics\DailyStatistics;
use Inferno\Support\Str;
use Inferno\Support\TimeZones;
use Inferno\User\AvatarService;
use Inferno\User\Birthday;
use Inferno\User\GroupStyle;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Inferno\User\UsernamePolicy;
use Inferno\Validation\Validator;
use Inferno\View\Runtime;
use Inferno\Website\Website;
use Inferno\Website\WebsitePages;
use Inferno\Website\Websites;
use SensitiveParameter;

/**
 * Everything an import writes into the board, whichever forum it comes
 * from: members with unique names and addresses, groups, forums and who may
 * see them, threads, posts with their attachments, polls, conversations,
 * bans, watches and bookmarks. Counters, positions and the search index are
 * built once at the end (finish()), as the board's own tools build them.
 */
final class ImportWriter
{
    /** The kind of entry in import_map that marks an old member as an account the board had already. */
    private const string KNOWN_BEFORE = 'user_known_before';
    /** Short names of emoji close to one of the board's own reactions. */
    private const array REACTION_ALIASES = [
        'thumbsup' => '👍', '+1' => '👍', 'thumbs_up' => '👍',
        'hearts' => '❤️', 'heart_eyes' => '❤️', 'sparkling_heart' => '❤️', 'red_heart' => '❤️',
        'laughing' => '😂', 'rofl' => '😂', 'sweat_smile' => '😂', 'smile' => '😂', 'grinning' => '😂',
        'astonished' => '😮', 'scream' => '😮', 'hushed' => '😮', 'exploding_head' => '😮', 'open_mouth' => '😮',
        'sob' => '😢', 'disappointed' => '😢', 'pensive' => '😢', 'slightly_frowning_face' => '😢',
    ];

    private IdMap $map;
    private ImportReport $report;
    private int $now;
    /** @var array<int, string> */
    private array $usernameCache = [];
    /** @var array<int, bool> whether a node is a category, by id */
    private array $categories = [];
    /** @var array<int, bool> whether a member belongs to the team, by id */
    private array $staff = [];
    /** @var array<int, GroupAccess> how members get into a group, by its id here */
    private array $groupAccess = [];
    /** @var array<string, int> the sign-in provider of each service, by its name */
    private array $signInProviders = [];
    /** @var list<int>|null accounts the board had before the import; null until they are needed */
    private ?array $knownBefore = null;
    private bool $reactions = false;
    private bool $tags = false;
    /** The board's first administrator, who unpins threads when their time comes. */
    private ?int $administrator = null;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly UsernamePolicy $usernames,
        private readonly UserRepository $users,
        private readonly MessageRenderer $renderer,
        private readonly AttachmentService $attachments,
        private readonly AvatarService $avatars,
        private readonly PermissionService $permissions,
        private readonly Maintenance $maintenance,
        private readonly Cache $cache,
        private readonly GuestPageVersion $guestPages,
        private readonly LocaleNegotiator $locales,
        private readonly Providers $providers,
        private readonly EmojiLibrary $emojiLibrary,
        private readonly EmojiRepository $emoji,
        private readonly Websites $websites,
        private readonly WebsitePages $websitePages,
        private readonly Settings $settings,
        private readonly ProfileFieldService $profileFields,
        private readonly PageService $pages,
    ) {
    }

    public function begin(IdMap $map, ImportReport $report): void
    {
        $this->map = $map;
        $this->report = $report;
        $this->now = $this->clock->timestamp();
    }

    public function map(): IdMap
    {
        return $this->map;
    }

    /** The board's time now, which the import compares the old forum's times with. */
    public function now(): int
    {
        return $this->now;
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function transaction(\Closure $work): mixed
    {
        return $this->db->transaction(static fn (): mixed => $work());
    }

    /**
     * A picture of the old forum's as an emoji of the board's own, under the
     * next free name like $code; null when the file is missing or cannot be
     * an emoji.
     */
    public function emoji(string $path, string $code, string $name = '', string $category = '', int $order = 0): ?CustomEmoji
    {
        if (!is_file($path)) {
            $this->report->count('smilies whose picture is missing');
            return null;
        }
        try {
            return $this->emojiLibrary->add($path, $code, $category, $name, max(0, min($order, 1_000_000)), anyCode: true);
        } catch (EmojiException) {
            $this->report->count('smilies whose picture could not be used');
            return null;
        }
    }

    /** The name of an emoji an earlier run brought over, if the board still has it. */
    public function emojiCode(int $id): ?string
    {
        return $this->emoji->find($id)?->shortcode;
    }

    public function report(): ImportReport
    {
        return $this->report;
    }

    /**
     * An import goes into a board without content of its own (a fresh
     * installation), or continues one into the same board.
     *
     * @throws ImportException
     */
    public function assertReady(): void
    {
        if ($this->map->count('forum') > 0) {
            return;
        }
        foreach (['threads' => 'threads', 'posts' => 'posts', 'conversations' => 'conversations'] as $table => $what) {
            if ((int) $this->db->scalar("SELECT COUNT(*) FROM {$table}") > 0) {
                throw new ImportException("This board already has {$what}. Import into a freshly installed board.");
            }
        }
    }

    /** Removes the forums the installer created, so the imported ones take their place. */
    public function removeDefaultForums(): void
    {
        if ($this->map->count('forum') > 0) {
            return;
        }
        $this->db->transaction(function (Connection $db): void {
            $db->execute('DELETE FROM permission_entries WHERE node_id > 0');
            $db->execute('DELETE FROM node_prefixes');
            $db->execute('DELETE FROM node_watches');
            $db->execute('DELETE FROM node_ignores');
            $db->execute('DELETE FROM node_reads');
            $db->execute('DELETE FROM node_rule_acceptances');
            $db->execute('DELETE FROM nodes');
            $db->execute('DELETE FROM content_translations WHERE content_type = ?', [Translatable::Forum->value]);
        });
    }

    /**
     * A group of the source's own, with the board's colour closest to the one
     * its members' names had there. Members get into it as they did there,
     * unless it was a group with staff powers: administrators alone decide
     * about those here, so the importer leaves $access as it is.
     */
    public function group(int $oldId, string $title, GroupStyle $style = GroupStyle::None, GroupAccess $access = GroupAccess::Internal, string $description = ''): int
    {
        $existing = $this->map->get('group', $oldId);
        if ($existing !== null) {
            return $existing;
        }
        $id = $this->db->insert('user_groups', [
            'title' => $this->uniqueGroupTitle(mb_substr(trim($title) !== '' ? trim($title) : "Group {$oldId}", 0, 95)),
            'user_title' => '', 'style' => $style->value, 'display_priority' => 0,
            'is_system' => false, 'is_staff' => false, 'created_at' => $this->now,
            'access' => $access->value,
        ]);
        $this->map->set('group', $oldId, $id);
        $this->groupAccess[$id] = $access;
        $this->groupDescription($id, $description);
        return $id;
    }

    /** What a group is about, unless it says so already. Where it may mention members, it comes after them. */
    public function groupDescription(int $groupId, string $description): void
    {
        $description = mb_substr(trim(Str::clean($description)), 0, 5000);
        if ($description !== '') {
            // Rendered when first shown.
            $this->db->execute('UPDATE user_groups SET description = ? WHERE id = ? AND description IS NULL', [$description, $groupId]);
        }
    }

    /**
     * A member who led a group in the old forum. Groups that administrators
     * alone decide about here have no leaders.
     */
    public function groupLeader(int $groupId, int $userId): bool
    {
        return $this->accessTo($groupId) !== GroupAccess::Internal
            && $this->db->insertIgnore('group_leaders', ['group_id' => $groupId, 'user_id' => $userId, 'created_at' => $this->now], ['group_id', 'user_id']);
    }

    /** By whose invitation or recommendation a member had come to the old forum. */
    public function invitedBy(int $userId, int $inviterId, int $at): bool
    {
        return $userId !== $inviterId && $this->db->insertIgnore('invited_members', [
            'user_id' => $userId, 'invitation_id' => 0, 'inviter_user_id' => $inviterId, 'skips_approval' => false, 'created_at' => $at,
        ], ['user_id']);
    }

    /**
     * The account at another service a member signed in to the old forum with. It works here once
     * an administrator has set the service up (see Providers::forImport()). Never for an account
     * the board had before the import: that one was found by its e-mail address, which the old
     * forum may never have checked, so the connection might be a stranger's.
     *
     * @return bool false when nothing was added: it is connected already, cannot be an account
     *              there, or the member or somebody else has it (one per member and service)
     */
    public function signInAccount(int $userId, SignInService $service, string $subject, int $connectedAt, int $lastUsedAt = 0): bool
    {
        if (!$service->kind()->isSubject($subject) || $this->wasKnownBefore($userId)) {
            $this->report->count('accounts at other services that could not be connected');
            return false;
        }
        $provider = $this->signInProviders[$service->value] ??= $this->providers->forImport($service->kind(), $service->value, $service->issuer());
        $existing = $this->db->select('SELECT user_id, subject FROM user_identities WHERE provider_id = ? AND (subject = ? OR user_id = ?)', [$provider, $subject, $userId]);
        if ($existing !== []) {
            if (!array_any($existing, static fn (array $row): bool => (int) $row['user_id'] === $userId && $row['subject'] === $subject)) {
                $this->report->count('accounts at other services that could not be connected');
            }
            return false;
        }
        $this->db->insert('user_identities', [
            'provider_id' => $provider,
            'subject' => $subject,
            'user_id' => $userId,
            'created_at' => $connectedAt > 0 ? $connectedAt : $this->now,
            'last_used_at' => $lastUsedAt,
        ]);
        return true;
    }

    /** Whether the board had this account before the import, which then found it by its e-mail address. */
    private function wasKnownBefore(int $userId): bool
    {
        $this->knownBefore ??= $this->db->ints('SELECT new_id FROM import_map WHERE source = ? AND content_type = ?', [$this->map->source, self::KNOWN_BEFORE]);
        return in_array($userId, $this->knownBefore, true);
    }

    /** A member who had asked to be let into a group, or was invited, without an answer so far. */
    public function groupRequest(int $groupId, int $userId, string $note, int $createdAt, bool $invited): bool
    {
        if ($this->accessTo($groupId) === GroupAccess::Internal || $this->db->scalar('SELECT 1 FROM user_group_members WHERE group_id = ? AND user_id = ?', [$groupId, $userId]) !== null) {
            return false;
        }
        return $this->db->insertIgnore('group_requests', [
            'group_id' => $groupId, 'user_id' => $userId,
            'state' => ($invited ? RequestState::Invited : RequestState::Requested)->value,
            'note' => mb_substr(trim(Str::clean($note)), 0, $invited ? GroupMembership::REASON_MAX : GroupMembership::NOTE_MAX),
            'created_at' => $createdAt > 0 ? $createdAt : $this->now,
        ], ['group_id', 'user_id']);
    }

    private function accessTo(int $groupId): GroupAccess
    {
        return $this->groupAccess[$groupId] ??= GroupAccess::tryFrom((string) $this->db->scalar('SELECT access FROM user_groups WHERE id = ?', [$groupId])) ?? GroupAccess::Internal;
    }

    /** A group's title, numbered when the board has a group of that name ("Moderators (2)"). */
    private function uniqueGroupTitle(string $title): string
    {
        for ($n = 1; ; $n++) {
            $candidate = $n === 1 ? $title : "{$title} ({$n})";
            if ($this->db->scalar('SELECT 1 FROM user_groups WHERE LOWER(title) = ?', [mb_strtolower($candidate)]) === null) {
                if ($n > 1) {
                    $this->report->warn("Group \"{$title}\" is now \"{$candidate}\": the board has a group of that name.");
                }
                return $candidate;
            }
        }
    }

    public function groupTitle(int $groupId): string
    {
        return (string) ($this->db->scalar('SELECT title FROM user_groups WHERE id = ?', [$groupId]) ?? '');
    }

    /** Maps a group of the source onto one of the board's own (Administrators, Registered, …). */
    public function systemGroup(int $oldId, SystemGroup $group): void
    {
        if ($this->map->get('group', $oldId) === null) {
            $this->map->set('group', $oldId, $group->value);
        }
    }

    /**
     * @param list<int> $groupIds the board's groups the member belongs to (primary included or not)
     * @param array{int, int, int}|null $birthday day, month and year (0 for one the old forum did not show); null unless others saw it
     * @return int the board's id of the member
     */
    public function user(
        int $oldId,
        string $username,
        string $email,
        #[SensitiveParameter] string $passwordHash,
        int $primaryGroupId,
        array $groupIds,
        int $createdAt,
        int $lastActivityAt = 0,
        string $state = 'valid',
        string $signature = '',
        string $website = '',
        string $location = '',
        string $timezone = '',
        string $locale = 'en',
        bool $showOnline = true,
        bool $allowConversations = true,
        string $customTitle = '',
        ?string $avatarPath = null,
        string $about = '',
        ?array $birthday = null,
        string $profilePostsFrom = 'members',
    ): int {
        $existing = $this->map->get('user', $oldId);
        if ($existing !== null) {
            return $existing;
        }
        $email = mb_strtolower(trim($email));
        // The same person as an account the board had before the import (usually the administrator who
        // installed it). Two members of the old board with one address stay two members.
        $own = $email === '' ? null : $this->db->scalar(
            "SELECT u.id FROM users u WHERE u.email = ? AND NOT EXISTS (SELECT 1 FROM import_map m WHERE m.content_type = 'user' AND m.new_id = u.id)",
            [$email],
        );
        if ($own !== null) {
            $this->map->set('user', $oldId, (int) $own);
            $this->map->set(self::KNOWN_BEFORE, $oldId, (int) $own);
            $this->knownBefore = null;
            $this->report->note("Member \"{$username}\" is the board's existing account with the same e-mail address.");
            return (int) $own;
        }

        $name = $this->uniqueName($username, $oldId);
        if (!Validator::isEmail($email) || $this->db->scalar('SELECT 1 FROM users WHERE email = ?', [$email]) !== null) {
            $this->report->warn("Member \"{$name}\" had an e-mail address that is missing, invalid or used by another member; they cannot reset their password until an administrator sets one.");
            $email = "member-{$oldId}@import.invalid";
        }
        $website = filter_var($website, FILTER_VALIDATE_URL) !== false && preg_match('~^https?://~i', $website) === 1 ? mb_substr($website, 0, 255) : '';

        $id = $this->db->insert('users', [
            'username' => $name,
            'username_key' => $this->usernames->key($name),
            'username_skeleton' => $this->usernames->skeleton($name),
            'email' => $email,
            'password_hash' => $passwordHash,
            'primary_group_id' => $primaryGroupId,
            'state' => in_array($state, ['valid', 'email_pending', 'moderated', 'disabled'], true) ? $state : 'valid',
            'is_banned' => false,
            'is_staff' => false,
            'custom_title' => mb_substr($customTitle, 0, 100),
            'about' => trim($about) !== '' ? mb_substr(trim($about), 0, 5000) : null,
            'signature' => $signature !== '' ? $signature : null,
            'signature_render_version' => 0,
            'location' => mb_substr($location, 0, 100),
            'website' => $website,
            // Until they come back: from then on their browser says it, better than a forum that kept only an offset.
            'timezone' => TimeZones::known($timezone) ?? $this->settings->string(Setting::DefaultTimezone),
            'timezone_auto' => true,
            'locale' => $locale,
            'created_at' => $createdAt > 0 ? $createdAt : $this->now,
            'last_activity_at' => max($lastActivityAt, $createdAt),
            // Everything there is at the time of the import counts as read.
            'forum_read_at' => $this->now,
            'email_verified_at' => $state === 'email_pending' ? 0 : max(1, $createdAt),
            'show_online' => $showOnline,
            'allow_conversations' => $allowConversations,
            'profile_posts_from' => in_array($profilePostsFrom, ['members', 'followed', 'nobody'], true) ? $profilePostsFrom : 'members',
            ...Birthday::columns($this->birthday(...$birthday ?? [0, 0, 0])),
        ]);
        $this->users->setGroups($id, $primaryGroupId, array_values(array_unique([SystemGroup::Registered->value, ...$groupIds])));
        $this->map->set('user', $oldId, $id);
        $this->usernameCache[$id] = $name;

        if ($avatarPath !== null && ($user = $this->users->find($id)) !== null && !$this->avatars->import($user, $avatarPath)) {
            $this->report->count('avatars skipped');
        } elseif ($avatarPath !== null) {
            $this->report->count('avatars');
        }
        return $id;
    }

    /** A date of birth the form for it would take, without the year when only that is not one. */
    private function birthday(int $day, int $month, int $year): ?Birthday
    {
        if ($day <= 0 || $month <= 0) {
            return null;
        }
        $today = new DateTimeImmutable('@' . $this->now);
        foreach ([$year > 0 ? (string) $year : '', ''] as $shown) {
            $birthday = Birthday::fromInput((string) $day, (string) $month, $shown, $today);
            if ($birthday instanceof Birthday) {
                return $birthday;
            }
        }
        return null;
    }

    /**
     * A profile field of the old forum's; one that a run before this one
     * made is kept.
     *
     * @return ?int the board's field, or null when the board has no room for another
     */
    public function profileField(ImportedField $field, int $displayOrder): ?int
    {
        $existing = $this->map->get('profile-field', $field->oldId);
        if ($existing !== null) {
            return $existing;
        }
        $title = Str::squish(Str::clean($field->title, multiline: false));
        if ((int) $this->db->scalar('SELECT COUNT(*) FROM profile_fields') >= ProfileFieldService::MAX_FIELDS) {
            $this->report->warn("The profile field \"{$title}\" was left out: the board can have " . ProfileFieldService::MAX_FIELDS . '.');
            return null;
        }
        $id = $this->profileFields->save(null, [
            'title' => mb_substr($title !== '' ? $title : "Field {$field->oldId}", 0, 60),
            'description' => mb_substr(Str::squish(Str::clean($field->description, multiline: false)), 0, 255),
            'type' => $field->type,
            'choices' => implode("\n", $field->options()),
            'maxLength' => $field->length(),
            'isRequired' => $field->isRequired,
            'audience' => $field->audience,
            'showInPosts' => $field->showInPosts,
            'displayOrder' => $displayOrder,
        ]);
        $this->map->set('profile-field', $field->oldId, $id);
        return $id;
    }

    /**
     * The options of a field that was a box to tick, in the board's language.
     *
     * @return array{string, string} yes and no
     */
    public function yesAndNo(): array
    {
        $phrases = Runtime::translator()->defaults($this->locales->defaultLocale());
        return [$phrases['common.yes'] ?? 'Yes', $phrases['common.no'] ?? 'No'];
    }

    /** What a member had entered in a profile field (see ImportedField::answer()). */
    public function profileAnswer(int $userId, int $fieldId, string $answer): void
    {
        $this->db->insertIgnore('user_field_values', ['user_id' => $userId, 'field_id' => $fieldId, 'value' => $answer], ['user_id', 'field_id']);
    }

    /** Whether guests may open members' profiles here; they may until an administrator takes that from them. */
    public function guestsSeeProfiles(): bool
    {
        return $this->permissions->forGuests()->has(Permission::ViewProfiles);
    }

    /** A name a member had before, which the board shows for a while and keeps others from taking. */
    public function formerName(int $userId, string $old, string $new, int $changedAt, int $changedByUserId = 0): bool
    {
        if ($this->db->scalar('SELECT 1 FROM username_changes WHERE user_id = ? AND created_at = ? AND old_name = ?', [$userId, $changedAt, mb_substr($old, 0, 50)]) !== null) {
            return false;
        }
        $this->db->insert('username_changes', [
            'user_id' => $userId, 'old_name' => mb_substr($old, 0, 50), 'old_key' => $this->usernames->key(mb_substr($old, 0, 50)), 'old_skeleton' => $this->usernames->skeleton(mb_substr($old, 0, 50)),
            'new_name' => mb_substr($new, 0, 50), 'changed_by_user_id' => $changedByUserId, 'created_at' => $changedAt,
        ]);
        return true;
    }

    /** One member follows another, as "Follow" on a profile does; nobody hears of it. */
    public function follow(int $userId, int $followedUserId, int $createdAt): bool
    {
        return $userId !== $followedUserId && $this->db->insertIgnore('member_follows', [
            'user_id' => $userId, 'followed_user_id' => $followedUserId, 'created_at' => $createdAt > 0 ? $createdAt : $this->now,
        ], ['user_id', 'followed_user_id']);
    }

    /**
     * Remembers a name the old forum used in its addresses (NodeBB's
     * /user/jane-doe) for what it became here, for redirects and for
     * mentions in imported posts.
     */
    public function name(string $type, string $oldName, int $newId): void
    {
        $oldName = mb_substr($oldName, 0, 150);
        if ($oldName !== '') {
            $this->db->insertIgnore('import_names', ['source' => $this->map->source, 'content_type' => $type, 'old_name' => $oldName, 'new_id' => $newId], ['source', 'content_type', 'old_name']);
        }
    }

    /** What a name of the old forum became here (see name()). */
    public function named(string $type, string $oldName): ?int
    {
        $id = $this->db->scalar('SELECT new_id FROM import_names WHERE source = ? AND content_type = ? AND old_name = ?', [$this->map->source, $type, mb_substr($oldName, 0, 150)]);
        return $id !== null ? (int) $id : null;
    }

    /**
     * Many names of one kind at once (see name()); those a run before this
     * one wrote stay as they are.
     *
     * @param array<string, int> $names old name => what it became here
     */
    public function names(string $type, array $names): void
    {
        $rows = [];
        foreach ($names as $oldName => $newId) {
            $oldName = mb_substr((string) $oldName, 0, 150);
            if ($oldName !== '') {
                $rows[$oldName] = ['source' => $this->map->source, 'content_type' => $type, 'old_name' => $oldName, 'new_id' => $newId];
            }
        }
        // Names a run before this one wrote (an import that continues) stay as they are.
        foreach (array_chunk(array_map(strval(...), array_keys($rows)), 500) as $chunk) {
            foreach ($this->db->column('SELECT old_name FROM import_names WHERE source = ? AND content_type = ? AND old_name IN (?)', [$this->map->source, $type, $chunk]) as $known) {
                unset($rows[(string) $known]);
            }
        }
        $this->db->insertMany('import_names', array_values($rows));
    }

    /** The member's name, made unique on this board ("Name 2" when "Name" is taken or looks alike). */
    private function uniqueName(string $username, int $oldId): string
    {
        $base = $this->usernames->normalize($username);
        $base = mb_substr($base !== '' ? $base : "Member {$oldId}", 0, 44);
        for ($n = 1; ; $n++) {
            $candidate = $n === 1 ? $base : $base . ' ' . $n;
            $taken = $this->db->scalar(
                'SELECT 1 FROM users WHERE username_key = ? OR username_skeleton = ?',
                [$this->usernames->key($candidate), $this->usernames->skeleton($candidate)],
            );
            if ($taken === null) {
                if ($n > 1) {
                    $this->report->warn("Member \"{$base}\" is now \"{$candidate}\": another member's name was the same or looked alike.");
                }
                return $candidate;
            }
        }
    }

    /**
     * A category, forum or link of the old forum. $mapAs keeps categories apart from forums where the
     * old forum numbers them separately (SMF).
     */
    public function node(
        int $oldId,
        string $type,
        string $title,
        int $parentId,
        int $displayOrder,
        string $description = '',
        string $linkUrl = '',
        bool $allowPosting = true,
        bool $requirePrefix = false,
        string $mapAs = 'forum',
        string $rules = '',
        string $threadTemplate = '',
        bool $countMessages = true,
        ThreadSort $sort = ThreadSort::LastPost,
        string $language = '',
    ): int {
        $existing = $this->map->get($mapAs, $oldId);
        if ($existing !== null) {
            return $existing;
        }
        $title = mb_substr(trim($title) !== '' ? trim($title) : "Forum {$oldId}", 0, 150);
        $id = $this->db->insert('nodes', [
            'parent_id' => $parentId,
            'node_type' => in_array($type, ['category', 'forum', 'link'], true) ? $type : 'forum',
            'title' => $title,
            'slug' => mb_substr(Str::slug($title), 0, 150),
            'description' => mb_substr(trim($description), 0, 2000),
            'display_order' => $displayOrder,
            'language' => $language,
            'link_url' => mb_substr($linkUrl, 0, 500),
            'allow_posting' => $allowPosting,
            'require_prefix' => $requirePrefix,
            // Shown as they were; whether members must accept them is the administrators' choice here.
            'rules' => mb_substr(trim($rules), 0, 20_000),
            'rules_html' => trim($rules) === '' ? '' : $this->renderer->render(mb_substr(trim($rules), 0, 20_000))->html,
            'rules_version' => trim($rules) === '' ? 0 : 1,
            'thread_template' => mb_substr(trim($threadTemplate), 0, 10_000),
            'count_messages' => $countMessages,
            'default_sort' => $sort->value,
            'moderate_threads' => false,
            'moderate_replies' => false,
            'created_at' => $this->now,
        ]);
        $this->map->set($mapAs, $oldId, $id);
        return $id;
    }

    /**
     * Who may see a forum, read its threads and write there, as the source
     * allowed it. Groups that could not are refused here (Deny: only for
     * that group, so a member of another group that may still can); groups
     * that could are allowed. What a group refuses whatever else its
     * members may ("never") is refused the same way here (Never),
     * administrators in it included. Administrators otherwise always keep
     * access, and guests never write.
     *
     * @param array<int, ForumAccess> $access the board's group id => what it may
     */
    public function nodeAccess(int $nodeId, array $access): void
    {
        $members = $access[SystemGroup::Registered->value] ?? null;
        foreach ($access as $groupId => $may) {
            // The members of every group are registered members too, so they may write where those can read.
            $reads = ($may->view && $may->read) || ($members !== null && $members->view && $members->read);
            if (!$reads || $groupId === SystemGroup::Guest->value) {
                $access[$groupId] = $may->silent();
            }
        }
        $access[SystemGroup::Administrator->value] = ForumAccess::all();
        // Nobody writes in a category or a link; what a forum made below it later says is the administrators' choice.
        $writing = $this->db->scalar('SELECT node_type FROM nodes WHERE id = ?', [$nodeId]) === 'forum'
            && array_any(array_diff_key($access, [SystemGroup::Administrator->value => true]), static fn (ForumAccess $may): bool => $may->start !== null || $may->reply !== null);
        $free = $writing ? $this->approval($nodeId, $access) : [];
        $rows = [];
        $rights = array_values(array_filter(ForumRight::cases(), static fn (ForumRight $right): bool => $writing || !$right->isWriting()));
        foreach ($access as $groupId => $may) {
            foreach ($rights as $right) {
                $value = match (true) {
                    $may->refuses($right) => PermissionValue::Never,
                    // Whether somebody reads there may be another group's to say.
                    $right === ForumRight::Start => $may->start === true ? PermissionValue::Allow : PermissionValue::Deny,
                    $right === ForumRight::Reply => $may->reply === true ? PermissionValue::Allow : PermissionValue::Deny,
                    default => $may->may($right) ? PermissionValue::Allow : PermissionValue::Deny,
                };
                $rows[] = ['group_id' => $groupId, 'node_id' => $nodeId, 'permission' => $right->permission()->value, 'value' => $value->value];
            }
        }
        foreach ($free as $groupId) {
            $rows[] = ['group_id' => $groupId, 'node_id' => $nodeId, 'permission' => Permission::BypassModeration->value, 'value' => PermissionValue::Allow->value];
        }
        $written = [...array_map(static fn (ForumRight $right): Permission => $right->permission(), $rights), ...($writing ? [Permission::BypassModeration] : [])];
        $this->db->execute('DELETE FROM permission_entries WHERE node_id = ? AND permission IN (?)', [$nodeId, array_map(static fn (Permission $p): string => $p->value, $written)]);
        $this->db->insertMany('permission_entries', $rows);
    }

    /**
     * What members wrote in a forum waited for approval: so it does here.
     * Everybody with an account is a registered member, so that group
     * decides where it may write.
     *
     * @param array<int, ForumAccess> $access
     * @return list<int> the groups whose threads and replies did not wait
     */
    private function approval(int $nodeId, array $access): array
    {
        $writers = array_filter(
            array_diff_key($access, [SystemGroup::Administrator->value => true]),
            static fn (ForumAccess $may): bool => $may->start === true || $may->reply === true,
        );
        $members = $writers[SystemGroup::Registered->value] ?? null;
        $threads = $members?->start === true ? $members->threadsHeld : array_any($writers, static fn (ForumAccess $may): bool => $may->start === true && $may->threadsHeld);
        $replies = $members?->reply === true ? $members->repliesHeld : array_any($writers, static fn (ForumAccess $may): bool => $may->reply === true && $may->repliesHeld);
        if (!$threads && !$replies) {
            return [];
        }
        $this->db->update('nodes', ['moderate_threads' => $threads, 'moderate_replies' => $replies], ['id' => $nodeId]);
        unset($writers[SystemGroup::Registered->value]);
        return array_keys(array_filter(
            $writers,
            static fn (ForumAccess $may): bool => !($threads && $may->start === true && $may->threadsHeld) && !($replies && $may->reply === true && $may->repliesHeld),
        ));
    }

    public function thread(
        int $oldId,
        int $nodeId,
        int $userId,
        string $username,
        string $title,
        int $createdAt,
        int $viewCount = 0,
        bool $sticky = false,
        bool $locked = false,
        string $state = 'visible',
        int $prefixId = 0,
        bool $sunk = false,
        int $stickyUntil = 0,
        string $mapAs = 'thread',
        int $locksAt = 0,
        int $unlocksAt = 0,
    ): int {
        $title = mb_substr(trim(preg_replace('/\s+/u', ' ', $title) ?? $title), 0, 150);
        $id = $this->db->insert('threads', [
            'node_id' => $nodeId,
            'user_id' => $userId,
            'username' => mb_substr($username, 0, 50),
            'title' => $title !== '' ? $title : "Thread {$oldId}",
            'created_at' => $createdAt,
            'view_count' => max(0, $viewCount),
            'last_post_at' => $createdAt,
            'bumped_at' => $createdAt,
            'is_sticky' => $sticky,
            'is_locked' => $locked,
            'is_sunk' => $sunk,
            'state' => $state,
            'prefix_id' => $prefixId,
        ]);
        $this->map->set($mapAs, $oldId, $id);
        foreach (['unstick' => $sticky ? $stickyUntil : 0, 'lock' => $locksAt, 'unlock' => $unlocksAt] as $action => $at) {
            if ($at > $this->now) {
                // The board makes planned changes as whoever planned them, with the rights they have then.
                $this->db->insert('thread_schedules', [
                    'thread_id' => $id, 'action' => $action, 'run_at' => $at, 'created_at' => $this->now,
                    'created_by_user_id' => $this->administrator ??= (int) $this->db->scalar('SELECT MIN(id) FROM users WHERE primary_group_id = ?', [SystemGroup::Administrator->value]),
                ]);
            }
        }
        return $id;
    }

    /**
     * A thread prefix and the forums that offer it.
     *
     * @param list<int> $nodeIds the board's forums
     */
    public function prefix(int $oldId, string $title, PrefixStyle $style, array $nodeIds, int $displayOrder): int
    {
        $existing = $this->map->get('prefix', $oldId);
        if ($existing !== null) {
            return $existing;
        }
        $title = mb_substr(trim(preg_replace('/\s+/u', ' ', $title) ?? $title), 0, 50);
        $id = $this->db->insert('thread_prefixes', [
            'title' => $title !== '' ? $title : "Prefix {$oldId}",
            'style' => $style->value,
            'display_order' => $displayOrder,
            'created_at' => $this->now,
        ]);
        $this->db->insertMany('node_prefixes', array_map(static fn (int $nodeId): array => ['node_id' => $nodeId, 'prefix_id' => $id], array_values(array_unique($nodeIds))));
        $this->map->set('prefix', $oldId, $id);
        return $id;
    }

    /**
     * A moderation macro, from the old board's tools for moderators.
     *
     * @param list<int> $nodeIds the board's forums it is offered in; empty for all of them
     */
    public function macro(int $oldId, string $title, string $description, array $nodeIds, MacroSteps $steps, int $displayOrder): int
    {
        $existing = $this->map->get('macro', $oldId);
        if ($existing !== null) {
            return $existing;
        }
        $title = mb_substr(trim(preg_replace('/\s+/u', ' ', $title) ?? $title), 0, 100);
        $id = $this->db->insert('mod_macros', [
            'title' => $title !== '' ? $title : "Macro {$oldId}",
            'description' => mb_substr(trim($description), 0, 255),
            'node_ids' => $nodeIds === [] ? null : json_encode(array_values(array_unique($nodeIds)), JSON_THROW_ON_ERROR),
            'steps' => $steps->toJson(),
            'display_order' => $displayOrder,
            'created_at' => $this->now,
        ]);
        $this->map->set('macro', $oldId, $id);
        return $id;
    }

    /**
     * Tags a thread. Names the board would not accept as tags (too long, or
     * with other signs than its tags allow) are left out; use counts follow in finish().
     *
     * @param list<string> $names
     * @return int how many tags the thread got
     */
    public function tags(int $threadId, int $userId, array $names, int $createdAt): int
    {
        $tags = $this->validTags($names);
        foreach ($tags as $key => $name) {
            $this->db->insertIgnore('tags', ['name' => $name, 'name_key' => $key, 'use_count' => 0, 'created_at' => $createdAt, 'last_used_at' => $createdAt], ['name_key']);
            $tagId = (int) ($this->db->scalar('SELECT id FROM tags WHERE name_key = ?', [$key]) ?? 0);
            $this->db->insertIgnore('thread_tags', ['thread_id' => $threadId, 'tag_id' => $tagId, 'user_id' => $userId, 'created_at' => $createdAt], ['thread_id', 'tag_id']);
        }
        $this->tags = $this->tags || $tags !== [];
        return count($tags);
    }

    /**
     * Those of a thread's tags that can be tags here; the report counts the others.
     *
     * @param list<string> $names
     * @return array<array-key, string> key => name
     */
    private function validTags(array $names): array
    {
        $tags = [];
        foreach ($names as $raw) {
            $name = Str::squish(Str::clean($raw, multiline: false));
            if ($name === '' || isset($tags[TagService::key($name)])) {
                continue;
            }
            if (TagService::isValid($name)) {
                $tags[TagService::key($name)] = $name;
            } else {
                $this->report->count('tags left out');
            }
        }
        return $tags;
    }

    /**
     * A page the administrators had written (a legal notice, rules), linked
     * in the footer once it is published.
     */
    public function page(int $oldId, string $slug, string $title, string $body, bool $published, PageAudience $audience = PageAudience::Everyone): int
    {
        $existing = $this->map->get('page', $oldId);
        if ($existing !== null) {
            return $existing;
        }
        $title = mb_substr(Str::squish(Str::clean($title, multiline: false)), 0, 150);
        $title = $title !== '' ? $title : "Page {$oldId}";
        $base = trim(mb_substr(Str::slug(trim($slug) !== '' ? $slug : $title), 0, 70), '-');
        $base = preg_match(PageService::SLUG_PATTERN, $base) === 1 ? $base : "page-{$oldId}";
        for ($number = 1, $slug = $base; $this->pages->slugTaken($slug); $slug = $base . '-' . ++$number);
        $page = $this->pages->save(null, $slug, $audience, PagePlacement::Footer, $oldId, $published, $this->locales->defaultLocale(), $title, $body, 0);
        $this->map->set('page', $oldId, $page->id);
        return $page->id;
    }

    /**
     * A thread the old forum was to publish later: the board does, at the
     * same time and with the rights its author has then.
     *
     * @param string $attachmentKey the key its files wait under
     * @param list<string> $tags
     */
    public function scheduledThread(int $oldId, int $nodeId, int $userId, string $title, string $message, int $publishAt, string $attachmentKey = '', array $tags = [], bool $isQuestion = false, string $ip = ''): void
    {
        $tags = array_values($this->validTags($tags));
        $id = $this->db->insert('scheduled_threads', [
            'node_id' => $nodeId,
            'user_id' => $userId,
            'title' => mb_substr(Str::squish(Str::clean($title, multiline: false)), 0, 150),
            'message' => $message,
            'attachment_key' => $attachmentKey,
            'thread_type' => $isQuestion ? 'question' : 'discussion',
            'tags' => $tags === [] ? null : json_encode($tags, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip' => $ip,
            'publish_at' => $publishAt,
            'created_at' => $this->now,
        ]);
        $this->map->set('scheduled', $oldId, $id);
    }

    /**
     * Makes a thread a question, solved by one of its posts (0: not yet),
     * and lets its forum hold questions. Members' counts of solutions follow in finish().
     */
    public function question(int $threadId, int $solutionPostId = 0): void
    {
        $this->db->update('threads', ['thread_type' => 'question', 'solution_post_id' => $solutionPostId], ['id' => $threadId]);
        $this->allowKinds($threadId);
    }

    /**
     * Makes a thread a suggestion with the status it had and the votes for it.
     * Its author's own is left out, as nobody votes for their own here.
     *
     * @param array<int, int> $votes who voted for it, and when
     * @param int $duplicateOf the thread it is a duplicate of, if the status says that it is one
     */
    public function suggestion(int $threadId, SuggestionStatus $status, array $votes, int $duplicateOf = 0): void
    {
        unset($votes[0], $votes[(int) $this->db->scalar('SELECT user_id FROM threads WHERE id = ?', [$threadId])]);
        foreach ($votes as $userId => $votedAt) {
            $this->db->insertIgnore('thread_votes', ['thread_id' => $threadId, 'user_id' => $userId, 'created_at' => $votedAt], ['thread_id', 'user_id']);
        }
        $this->db->update('threads', [
            'thread_type' => 'suggestion',
            'suggestion_status' => $status->value,
            'duplicate_of' => $status === SuggestionStatus::Duplicate && $duplicateOf !== $threadId ? $duplicateOf : 0,
            'vote_count' => (int) $this->db->scalar('SELECT COUNT(*) FROM thread_votes WHERE thread_id = ?', [$threadId]),
        ], ['id' => $threadId]);
        $this->allowKinds($threadId);
    }

    /** What new threads of a forum are; one for suggestions lists those with the most votes first. */
    public function forumMode(int $nodeId, ForumMode $mode): void
    {
        $this->db->update('nodes', ['forum_mode' => $mode->value] + ($mode === ForumMode::Suggestions ? ['default_sort' => ThreadSort::Votes->value] : []), ['id' => $nodeId]);
    }

    /** A forum for discussions lets members choose the kind of a thread once it holds one of another kind. */
    private function allowKinds(int $threadId): void
    {
        $this->db->execute("UPDATE nodes SET forum_mode = 'mixed' WHERE forum_mode = 'discussions' AND id = (SELECT node_id FROM threads WHERE id = ?)", [$threadId]);
    }

    /**
     * Announces a thread beyond its own forum: in one more forum, or in all of
     * them (0), until a time (0: no end). Ended announcements are left out.
     */
    public function announce(int $threadId, int $nodeId, int $startsAt, int $endsAt = 0): bool
    {
        if ($endsAt !== 0 && $endsAt <= $this->now()) {
            return false;
        }
        return $this->db->insertIgnore('thread_announcements', [
            'thread_id' => $threadId,
            'node_id' => $nodeId,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ], ['thread_id', 'node_id']);
    }

    /** The board's tag of this name, if a thread or a member's watch has brought it in. */
    public function tagId(string $name): ?int
    {
        $id = $this->db->scalar('SELECT id FROM tags WHERE name_key = ?', [TagService::key(Str::squish(Str::clean($name, multiline: false)))]);
        return $id !== null ? (int) $id : null;
    }

    /**
     * A member follows a tag (new threads with it notify them). A tag no
     * thread has yet is created for it.
     *
     * @return bool whether the member follows it now
     */
    public function watchTag(int $userId, string $name, int $createdAt): bool
    {
        $name = Str::squish(Str::clean($name, multiline: false));
        if ($name === '' || !TagService::isValid($name)) {
            return false;
        }
        $key = TagService::key($name);
        $this->db->insertIgnore('tags', ['name' => $name, 'name_key' => $key, 'use_count' => 0, 'created_at' => $createdAt, 'last_used_at' => 0], ['name_key']);
        $tagId = (int) ($this->db->scalar('SELECT id FROM tags WHERE name_key = ?', [$key]) ?? 0);
        $this->db->insertIgnore('tag_watches', ['user_id' => $userId, 'tag_id' => $tagId, 'created_at' => $createdAt], ['user_id', 'tag_id']);
        return true;
    }

    /** The board's "like": its first reaction, for what other forums kept as likes or thanks. */
    public function likeReaction(): ?int
    {
        $id = $this->db->scalar('SELECT id FROM reactions WHERE is_active = ? ORDER BY display_order, id LIMIT 1', [true]);
        return $id !== null ? (int) $id : null;
    }

    /**
     * The board's reaction that shows this emoji (the variation selector
     * aside: "❤" is "❤️"), or null when it has none.
     */
    public function reactionByEmoji(string $emoji): ?int
    {
        $wanted = str_replace("\u{FE0F}", '', $emoji);
        foreach ($this->db->select('SELECT id, emoji FROM reactions WHERE is_active = ? ORDER BY display_order, id', [true]) as $row) {
            if (str_replace("\u{FE0F}", '', (string) $row['emoji']) === $wanted) {
                return (int) $row['id'];
            }
        }
        return null;
    }

    /**
     * The board's reaction for an emoji's short name ("thumbsup", as
     * NodeBB's and Flarum's reaction plugins name them), or, when the board
     * has not that emoji, one close to it ("laughing" 😆 is the board's 😂);
     * null when it has neither.
     */
    public function reactionByName(string $name): ?int
    {
        $exact = $this->reactionByEmoji(Emoji::MAP[$name] ?? $name);
        $alias = self::REACTION_ALIASES[$name] ?? null;
        return $exact ?? ($alias !== null ? $this->reactionByEmoji($alias) : null);
    }

    /**
     * A member's reaction to a post; counts follow in finish(). Without a
     * time of its own ($createdAt 0) it takes the post's. A member reacts to
     * a post once, and not to their own.
     *
     * @return bool whether the reaction was added
     */
    public function reaction(int $postId, int $userId, int $reactionId, int $createdAt): bool
    {
        $post = $this->db->first('SELECT user_id, created_at FROM posts WHERE id = ?', [$postId]);
        if ($post === null || (int) $post['user_id'] === $userId) {
            return false;
        }
        $this->reactions = true;
        return $this->db->insertIgnore('post_reactions', [
            'post_id' => $postId, 'user_id' => $userId, 'reaction_id' => $reactionId,
            'post_user_id' => (int) $post['user_id'], 'created_at' => $createdAt > 0 ? $createdAt : (int) $post['created_at'],
        ], ['post_id', 'user_id']);
    }

    /**
     * @param list<Attachment> $attachments the post's attachments, imported before it (by their temp key)
     * @param string $mapAs what $oldId counts: "post", or a kind of its own where the old forum numbers opening posts apart
     */
    public function post(
        int $oldId,
        int $threadId,
        int $userId,
        string $username,
        int $createdAt,
        string $message,
        array $attachments = [],
        string $state = 'visible',
        int $editCount = 0,
        int $lastEditAt = 0,
        int $lastEditUserId = 0,
        string $ip = '',
        string $mapAs = 'post',
    ): int {
        $html = $this->renderer->render($message, $attachments, groupMentions: true)->html;
        $id = $this->db->insert('posts', [
            'thread_id' => $threadId,
            'user_id' => $userId,
            'username' => mb_substr($username, 0, 50),
            'created_at' => $createdAt,
            'state' => $state,
            'message' => $message,
            'message_html' => $html,
            'render_version' => $this->renderer->version(),
            'edit_count' => max(0, $editCount),
            'last_edit_at' => $lastEditAt,
            'last_edit_user_id' => $lastEditUserId,
            'attach_count' => count($attachments),
            'ip' => mb_substr($ip, 0, 45),
        ]);
        $this->claim($attachments, 'post', $id);
        $this->map->set($mapAs, $oldId, $id);
        return $id;
    }

    /** What a member wrote on their own profile, or on somebody else's ($profileUserId). */
    public function profilePost(int $oldId, int $profileUserId, int $userId, string $username, string $message, int $createdAt, string $ip = ''): int
    {
        $message = Str::limit($message, ProfilePostService::MAX_LENGTH, '…');
        $id = $this->db->insert('profile_posts', [
            'profile_user_id' => $profileUserId,
            'user_id' => $userId,
            'username' => mb_substr($username, 0, 50),
            'message' => $message,
            'message_html' => $this->renderer->render($message, inline: true, allowImages: false)->html,
            'render_version' => $this->renderer->version(),
            'state' => ProfilePost::VISIBLE,
            'ip' => mb_substr($ip, 0, 45),
            'created_at' => $createdAt,
        ]);
        $this->map->set('profile_post', $oldId, $id);
        return $id;
    }

    /**
     * @param list<Attachment> $files
     */
    private function claim(array $files, string $contentType, int $contentId): void
    {
        if ($files !== []) {
            $this->db->update('attachments', ['content_type' => $contentType, 'content_id' => $contentId, 'temp_key' => ''], ['id' => array_map(static fn (Attachment $file): int => $file->id, $files)]);
        }
    }

    /** The board's name of a member (as imported, perhaps renamed), for the posts they wrote. */
    public function usernameOf(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        return $this->usernameCache[$userId] ??= (string) ($this->db->scalar('SELECT username FROM users WHERE id = ?', [$userId]) ?? '');
    }

    /**
     * The thread an imported post is in, and the name it is shown under.
     *
     * @return array{thread: int, username: string}|null
     */
    public function postInfo(int $postId): ?array
    {
        $row = $this->db->first('SELECT thread_id, username FROM posts WHERE id = ?', [$postId]);
        return $row !== null ? ['thread' => (int) $row['thread_id'], 'username' => (string) $row['username']] : null;
    }

    /** The board's language closest to a source's language code ("de_x_sie" → "de"). */
    public function locale(string $code): string
    {
        $available = $this->locales->available();
        $wanted = strtolower(substr(trim($code), 0, 2));
        return in_array($wanted, $available, true) ? $wanted : $this->locales->defaultLocale();
    }

    /** Records who removed a thread or post the source kept as deleted. */
    public function deletion(string $contentType, int $contentId, int $userId, int $deletedAt, string $reason = ''): void
    {
        $username = $userId > 0 ? (string) ($this->db->scalar('SELECT username FROM users WHERE id = ?', [$userId]) ?? '') : '';
        $this->db->insertIgnore('deletion_log', [
            'content_type' => $contentType, 'content_id' => $contentId, 'user_id' => $userId,
            'username' => $username, 'reason' => mb_substr($reason, 0, 255), 'deleted_at' => $deletedAt,
        ], ['content_type', 'content_id']);
    }

    /**
     * Copies an attachment's file into the board. The post or private message
     * it belongs to is imported later and claims it by its key; what nothing
     * claims is removed in the end. An attachment without an id
     * in the old forum (null) is not remembered: discardPending() removes
     * what an interrupted import left of it.
     */
    public function attachment(?int $oldId, string $path, string $filename, int $userId, string $key, int $createdAt, int $downloads = 0): ?int
    {
        $existing = $oldId !== null ? $this->map->get('attachment', $oldId) : null;
        if ($existing !== null) {
            return $existing;
        }
        if (!is_file($path)) {
            $this->report->count('attachment files missing');
            return null;
        }
        try {
            $attachment = $this->attachments->import($path, $filename, $userId, $key, $createdAt, $downloads);
        } catch (AttachmentException) {
            $this->report->warn("Attachment \"{$filename}\" was left out: the board does not serve files of its type, or the image is damaged.");
            return null;
        }
        if ($oldId !== null) {
            $this->map->set('attachment', $oldId, $attachment->id);
        }
        return $attachment->id;
    }

    /** Removes the attachments still waiting for a post under this key, with their files. */
    public function discardPending(string $key): void
    {
        foreach ($this->pendingAttachments($key) as $attachment) {
            $this->attachments->delete($attachment);
        }
    }

    /** Lets the attachments waiting under one key wait under another, for what claims them later. */
    public function keepFor(string $key, string $newKey): int
    {
        return $this->db->update('attachments', ['temp_key' => $newKey], ['temp_key' => $key]);
    }

    /** Removes the files whose posts or private messages were left out. */
    private function discardUnclaimed(): int
    {
        $count = 0;
        foreach ($this->db->select("SELECT * FROM attachments WHERE content_id = 0 AND temp_key LIKE 'import:%'") as $row) {
            $this->attachments->delete(Attachment::fromRow($row));
            $count++;
        }
        return $count;
    }

    /**
     * @return list<Attachment> attachments waiting for a post, in the order they were imported
     */
    public function pendingAttachments(string $key): array
    {
        return array_map(Attachment::fromRow(...), $this->db->select('SELECT * FROM attachments WHERE temp_key = ? ORDER BY id', [$key]));
    }

    /**
     * @param list<string> $options
     * @param list<array{user: int, option: int, at: int}> $votes option is an index into $options
     * @return bool whether the thread got the poll (a thread has one)
     */
    public function poll(int $threadId, string $question, array $options, array $votes, int $maxChoices, bool $changeVote, int $closeAt, int $createdAt, PollResults $results = PollResults::Always): bool
    {
        if ($options === [] || $this->db->scalar('SELECT 1 FROM polls WHERE thread_id = ?', [$threadId]) !== null) {
            return false;
        }
        $optionIds = [];
        foreach ($options as $index => $label) {
            $optionIds[$index] = $this->db->insert('poll_options', [
                'thread_id' => $threadId, 'display_order' => $index, 'label' => mb_substr(trim($label) !== '' ? trim($label) : '…', 0, 150), 'vote_count' => 0,
            ]);
        }
        $rows = [];
        $seen = [];
        foreach ($votes as $vote) {
            $optionId = $optionIds[$vote['option']] ?? null;
            if ($optionId === null || $vote['user'] <= 0 || isset($seen[$vote['user'] . ':' . $optionId])) {
                continue;
            }
            $seen[$vote['user'] . ':' . $optionId] = true;
            $rows[] = ['thread_id' => $threadId, 'user_id' => $vote['user'], 'option_id' => $optionId, 'voted_at' => $vote['at']];
        }
        $this->db->insertMany('poll_votes', $rows);
        foreach ($optionIds as $optionId) {
            $this->db->execute('UPDATE poll_options SET vote_count = (SELECT COUNT(*) FROM poll_votes WHERE option_id = ?) WHERE id = ?', [$optionId, $optionId]);
        }
        $this->db->insert('polls', [
            'thread_id' => $threadId,
            'question' => mb_substr(trim($question) !== '' ? trim($question) : '…', 0, 200),
            'max_choices' => max(0, min(255, $maxChoices)),
            'change_vote' => $changeVote,
            'results' => $results->value,
            'close_at' => $closeAt,
            'voter_count' => count(array_unique(array_column($rows, 'user_id'))),
            'created_at' => $createdAt,
        ], idColumn: null);
        $this->db->update('threads', ['has_poll' => true], ['id' => $threadId]);
        return true;
    }

    /**
     * A conversation with its messages, oldest first.
     *
     * @param array<int, bool> $participants the board's member id => has read everything
     * @param list<array{user: int, username: string, at: int, message: string, ip: string, files?: string}> $messages
     *        files: the key the message's files wait under (see attachment())
     * @param list<int> $left participants who deleted the conversation in the old forum: it is out of their
     *        list until someone writes again
     * @param int|null $oldId null for a conversation that has no id of its own in the old forum (written in
     *        the same transaction as one that has)
     * @param list<int> $starred participants who marked it with a star
     */
    public function conversation(?int $oldId, string $title, array $participants, array $messages, array $left = [], bool $isOpen = true, array $starred = []): ?int
    {
        if ($messages === [] || ($oldId !== null && $this->map->get('conversation', $oldId) !== null)) {
            return null;
        }
        $first = $messages[0];
        $last = $messages[array_key_last($messages)];
        $id = $this->db->insert('conversations', [
            'title' => mb_substr(trim($title) !== '' ? trim($title) : '…', 0, 150),
            'starter_user_id' => $first['user'],
            'starter_username' => mb_substr($first['username'], 0, 50),
            'created_at' => $first['at'],
            'reply_count' => count($messages) - 1,
            'participant_count' => count($participants),
            'last_message_at' => $last['at'],
            'last_message_user_id' => $last['user'],
            'last_message_username' => mb_substr($last['username'], 0, 50),
            'is_open' => $isOpen,
        ]);
        $messageIds = [];
        foreach ($messages as $message) {
            $key = $message['files'] ?? '';
            $files = $key !== '' ? $this->pendingAttachments($key) : [];
            $messageId = $this->db->insert('conversation_messages', [
                'conversation_id' => $id,
                'user_id' => $message['user'],
                'username' => mb_substr($message['username'], 0, 50),
                'created_at' => $message['at'],
                'message' => $message['message'],
                'message_html' => $this->renderer->render($message['message'], $files)->html,
                'render_version' => $this->renderer->version(),
                'attach_count' => count($files),
                'ip' => mb_substr($message['ip'], 0, 45),
            ]);
            $this->claim($files, ConversationService::CONTENT_TYPE, $messageId);
            $messageIds[] = $messageId;
        }
        $this->db->update('conversations', ['first_message_id' => $messageIds[0], 'last_message_id' => $messageIds[array_key_last($messageIds)]], ['id' => $id]);
        $this->db->insertMany('conversation_participants', array_map(static fn (int $userId, bool $read): array => [
            'conversation_id' => $id, 'user_id' => $userId, 'state' => in_array($userId, $left, true) ? 'left' : 'active', 'is_unread' => !$read && !in_array($userId, $left, true),
            'last_read_at' => $read ? $last['at'] : 0, 'last_message_at' => $last['at'], 'joined_at' => $first['at'], 'is_starred' => in_array($userId, $starred, true),
        ], array_keys($participants), array_values($participants)));
        if ($oldId !== null) {
            $this->map->set('conversation', $oldId, $id);
        }
        return $id;
    }

    /**
     * Puts a conversation into the folder of this name that the participant
     * has, or gets by it. Past the most folders a member can have, it stays
     * in the inbox.
     */
    public function fileConversation(int $conversationId, int $userId, string $folder): void
    {
        $title = trim(mb_substr(trim($folder), 0, ConversationFolders::TITLE_LENGTH));
        if ($title === '' || $userId <= 0) {
            return;
        }
        $folders = array_map(static fn (mixed $name): string => mb_strtolower((string) $name), $this->db->pairs('SELECT id, title FROM conversation_folders WHERE user_id = ? ORDER BY id', [$userId]));
        $id = array_search(mb_strtolower($title), $folders, true);
        if ($id === false) {
            if (count($folders) >= ConversationFolders::MAX) {
                return;
            }
            $id = $this->db->insert('conversation_folders', ['user_id' => $userId, 'title' => $title, 'created_at' => $this->clock->timestamp()]);
        }
        $this->db->update('conversation_participants', ['folder_id' => (int) $id], ['conversation_id' => $conversationId, 'user_id' => $userId]);
    }

    /**
     * Bans a member until $expiresAt (0: for good); a ban that has ended
     * is left out.
     *
     * @return bool whether the member is banned
     */
    public function ban(int $userId, string $reason, int $createdAt, int $expiresAt): bool
    {
        if ($expiresAt > 0 && $expiresAt <= $this->now) {
            return false;
        }
        $this->db->insertIgnore('bans', [
            'user_id' => $userId, 'banned_by_user_id' => 0, 'reason' => mb_substr($reason, 0, 255),
            'created_at' => $createdAt, 'expires_at' => $expiresAt,
        ], ['user_id']);
        $this->db->update('users', ['is_banned' => true], ['id' => $userId]);
        return true;
    }

    public function watchThread(int $userId, int $threadId, bool $email): void
    {
        $this->db->insertIgnore('thread_watches', ['user_id' => $userId, 'thread_id' => $threadId, 'notify_email' => $email, 'created_at' => $this->now], ['user_id', 'thread_id']);
    }

    /** A watched forum; a watched category is watched with all its forums, as the board does it. */
    public function watchNode(int $userId, int $nodeId, bool $email, bool $everyMessage = false): void
    {
        $this->categories[$nodeId] ??= $this->db->scalar('SELECT node_type FROM nodes WHERE id = ?', [$nodeId]) === 'category';
        $this->db->insertIgnore('node_watches', [
            'user_id' => $userId, 'node_id' => $nodeId, 'notify_on' => $everyMessage ? 'message' : 'thread', 'notify_email' => $email,
            'include_children' => $this->categories[$nodeId], 'created_at' => $this->now,
        ], ['user_id', 'node_id']);
    }

    /** A forum the member ignored (or muted) on the old board; settled against their watches in finish(). */
    public function ignoreNode(int $userId, int $nodeId): void
    {
        $this->db->insertIgnore('node_ignores', ['user_id' => $userId, 'node_id' => $nodeId, 'created_at' => $this->now], ['user_id', 'node_id']);
    }

    public function bookmark(int $userId, int $postId, int $createdAt, string $note = ''): void
    {
        $this->db->insertIgnore('bookmarks', ['user_id' => $userId, 'post_id' => $postId, 'note' => mb_substr(Str::squish($note), 0, 250), 'created_at' => $createdAt], ['user_id', 'post_id']);
    }

    /** A bookmark of a whole thread, which the board keeps as one of its first post. */
    public function bookmarkThread(int $userId, int $threadId, int $createdAt, string $note = ''): void
    {
        // Not always the one that came over first: a merged thread holds older posts of another.
        $first = $this->db->scalar('SELECT id FROM posts WHERE thread_id = ? ORDER BY created_at, id LIMIT 1', [$threadId]);
        if ($first !== null) {
            $this->bookmark($userId, (int) $first, $createdAt, $note);
        }
    }

    /** A member the other one ignores (NodeBB's blocks). */
    public function ignore(int $userId, int $ignoredUserId, int $createdAt): bool
    {
        $this->staff[$ignoredUserId] ??= (bool) $this->db->scalar('SELECT is_staff FROM users WHERE id = ?', [$ignoredUserId]);
        return $userId !== $ignoredUserId && !$this->staff[$ignoredUserId]
            && $this->db->insertIgnore('user_ignores', ['user_id' => $userId, 'ignored_user_id' => $ignoredUserId, 'created_at' => $createdAt], ['user_id', 'ignored_user_id']);
    }

    /**
     * A website that showed comments from the old forum below its pages. One
     * the board knows already stays as it is.
     *
     * @param non-empty-list<string> $origins such as "https://blog.example"
     */
    public function website(int $oldId, array $origins, int $nodeId, int $userId, bool $startsEarly): int
    {
        $known = $this->map->get('website', $oldId)
            ?? array_find($this->websites->all(), static fn (Website $site): bool => array_intersect($site->origins, $origins) !== [])?->id;
        if ($known !== null) {
            return $known;
        }
        $id = $this->websites->create([
            'title' => Str::limit(WebsitePages::host($origins[0]), 100, '…'),
            'origins' => $origins,
            'node_id' => $nodeId,
            'user_id' => $userId,
            'starts_early' => $startsEarly,
            'is_active' => true,
        ]);
        $this->map->set('website', $oldId, $id);
        return $id;
    }

    /**
     * The threads with the comments on a website's pages. The old forum kept
     * the addresses in small letters, so capitals make no difference here.
     *
     * @param array<string, int> $threads address => thread
     */
    public function websitePages(int $websiteId, array $threads): int
    {
        $site = $this->websites->find($websiteId);
        if ($site === null || $threads === []) {
            return 0;
        }
        $titles = $this->db->pairs('SELECT id, title FROM threads WHERE id IN (?)', [array_values($threads)]);
        foreach ($threads as $address => $threadId) {
            $this->websitePages->remember($site, [$address], (string) ($titles[$threadId] ?? $address), $threadId, anyCase: true);
        }
        return count($threads);
    }

    /** The counter queries that follow are planned by the size of these tables. */
    private function lookAtTables(): int
    {
        $filled = ['users', 'user_group_members', 'nodes', 'threads', 'posts', 'attachments', 'polls', 'poll_votes', 'conversations',
            'conversation_messages', 'conversation_participants', 'post_reactions', 'thread_watches', 'node_watches', 'import_map',
            'tags', 'thread_tags', 'thread_votes'];
        return $this->db->refreshStatistics($filled) ? count($filled) : 0;
    }

    /** The reaction counts and scores of every post with imported reactions; members' scores follow from them. */
    private function recountReactions(): int
    {
        $counted = 0;
        $last = 0;
        while (true) {
            $postIds = array_map(intval(...), $this->db->column('SELECT DISTINCT post_id FROM post_reactions WHERE post_id > ? ORDER BY post_id LIMIT 1000', [$last]));
            if ($postIds === []) {
                return $counted;
            }
            $last = $postIds[array_key_last($postIds)];
            $counts = [];
            $scores = [];
            foreach ($this->db->select(
                'SELECT pr.post_id, pr.reaction_id, COUNT(*) AS n, MAX(r.score) AS score FROM post_reactions pr INNER JOIN reactions r ON r.id = pr.reaction_id WHERE pr.post_id IN (?) GROUP BY pr.post_id, pr.reaction_id',
                [$postIds],
            ) as $row) {
                $counts[(int) $row['post_id']][(int) $row['reaction_id']] = (int) $row['n'];
                $scores[(int) $row['post_id']] = ($scores[(int) $row['post_id']] ?? 0) + (int) $row['n'] * (int) $row['score'];
            }
            $this->db->transaction(function (Connection $db) use ($postIds, $counts, $scores): void {
                foreach ($postIds as $postId) {
                    $db->update('posts', [
                        'reaction_counts' => isset($counts[$postId]) ? json_encode((object) $counts[$postId], JSON_THROW_ON_ERROR) : '',
                        'reaction_score' => $scores[$postId] ?? 0,
                    ], ['id' => $postId]);
                }
            });
            $counted += count($postIds);
        }
    }

    /**
     * Ignoring a forum covers its sub-forums here, and watching and ignoring
     * exclude each other. Where a member watched a forum on the old board that
     * one of their ignored forums covers, the watch wins (it is the wish to
     * hear more) and that ignore is dropped. Returns the ignores kept.
     */
    private function settleIgnoredForums(): int
    {
        $ignored = [];
        foreach ($this->db->select('SELECT user_id, node_id FROM node_ignores') as $row) {
            $ignored[(int) $row['user_id']][(int) $row['node_id']] = true;
        }
        if ($ignored === []) {
            return 0;
        }
        $parents = [];
        foreach ($this->db->select('SELECT id, parent_id FROM nodes') as $row) {
            $parents[(int) $row['id']] = (int) $row['parent_id'];
        }
        foreach (array_chunk(array_keys($ignored), 500) as $users) {
            foreach ($this->db->select('SELECT user_id, node_id FROM node_watches WHERE user_id IN (?)', [$users]) as $watch) {
                $user = (int) $watch['user_id'];
                // The watched forum and everything above it (a bounded walk: the tree has no cycles, but imported data is not trusted).
                for ($node = (int) $watch['node_id'], $depth = 0; $node > 0 && $depth < 64; $node = $parents[$node] ?? 0, $depth++) {
                    if (isset($ignored[$user][$node])) {
                        $this->db->execute('DELETE FROM node_ignores WHERE user_id = ? AND node_id = ?', [$user, $node]);
                        unset($ignored[$user][$node]);
                    }
                }
            }
        }
        return array_sum(array_map(count(...), $ignored));
    }

    /**
     * A thread that waits for approval, or was deleted, hides all that is in
     * it, and its first post has no state of its own here. Other forums give
     * that one the same state: it would stay hidden once the thread is back.
     */
    private function showFirstPosts(): int
    {
        $posts = $this->db->ints(
            "SELECT f.id FROM (
                SELECT p.id, p.state, ROW_NUMBER() OVER (PARTITION BY p.thread_id ORDER BY p.created_at, p.id) AS place
                FROM posts p INNER JOIN threads t ON t.id = p.thread_id WHERE t.state <> 'visible'
             ) f WHERE f.place = 1 AND f.state <> 'visible'",
        );
        foreach (array_chunk($posts, 500) as $ids) {
            $this->db->execute("UPDATE posts SET state = 'visible' WHERE id IN (?)", [$ids]);
            $this->db->execute("DELETE FROM deletion_log WHERE content_type = 'post' AND content_id IN (?)", [$ids]);
        }
        return count($posts);
    }

    /** Counters, positions, permissions, signatures and the search index, once everything is in. */
    public function finish(Output $output): void
    {
        $steps = [
            'Database statistics' => $this->lookAtTables(...),
            // The days of what came in are counted with cron's next run.
            'Daily statistics' => function (): int {
                DailyStatistics::forget($this->db);
                return 0;
            },
            'First posts of hidden threads' => $this->showFirstPosts(...),
            'Thread positions and counters' => fn (): int => $this->maintenance->rebuildThreads(),
            'Reactions' => fn (): int => $this->reactions ? $this->recountReactions() : 0,
            'Tags' => fn (): int => $this->tags ? $this->db->execute(
                'UPDATE tags SET use_count = (SELECT COUNT(*) FROM thread_tags tt WHERE tt.tag_id = tags.id),
                 last_used_at = COALESCE((SELECT MAX(tt.created_at) FROM thread_tags tt WHERE tt.tag_id = tags.id), last_used_at)',
            ) : 0,
            'Forum counters' => fn (): int => $this->maintenance->rebuildForums(),
            'Member counters' => fn (): int => $this->maintenance->rebuildMembers(),
            'Signatures' => fn (): int => $this->maintenance->rerenderSignatures(),
            'Ignored forums' => $this->settleIgnoredForums(...),
            'Permissions' => function (): int {
                $this->permissions->rebuildAll();
                return 1;
            },
            'Search index' => fn (): int => $this->maintenance->rebuildSearch(),
            'Files of nothing imported' => $this->discardUnclaimed(...),
        ];
        foreach ($steps as $label => $step) {
            $started = hrtime(true);
            $count = $step();
            $output->line(sprintf('  %-30s %d (%.1f s)', $label, $count, (hrtime(true) - $started) / 1e9));
        }
        $this->cache->clear();
        $this->guestPages->invalidate();
    }
}
