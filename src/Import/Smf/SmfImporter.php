<?php

declare(strict_types=1);

namespace Inferno\Import\Smf;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Inferno\Formatter\Formatter;
use Inferno\Group\GroupAccess;
use Inferno\Import\ForumAccess;
use Inferno\Import\ForumRight;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Import\Timezones;
use Inferno\Poll\PollResults;
use Inferno\Support\TimeZones as Zones;
use Inferno\Support\Value;
use Inferno\User\GroupStyle;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports an SMF 2.0 or 2.1 board: membergroups, members (with their
 * passwords, signatures, avatars and locations), categories and boards and
 * who may see them, topics, posts with attachments, polls, personal
 * messages, bans, notifications and likes.
 *
 * SMF keeps what members typed HTML-escaped, with line breaks as <br>, and
 * knows each member by two names: the one they sign in with and the one
 * everyone sees. Here they are known by the name everyone saw and sign in
 * with it or their e-mail address. What SMF's recycle bin holds goes back
 * where it came from, deleted: whole topics to their board, posts recycled
 * on their own to their topic, so moderators can restore them here. The
 * notice SMF 2.1 leaves where a topic was moved from leads to the topic.
 */
final class SmfImporter extends Importer
{
    private const int GUESTS = -1;
    private const int MEMBERS = 0;
    private const int ADMINISTRATORS = 1;
    private const int GLOBAL_MODERATORS = 2;
    private const int BOARD_MODERATORS = 3;
    /** How members get into a group (membergroups.group_type); 1 is for administrators alone to fill. */
    private const int ASSIGNED = 0;
    private const int REQUESTABLE = 2;
    private const int FREE = 3;
    /** A group nobody but its members learns of (membergroups.hidden). */
    private const int INVISIBLE = 2;

    /** SMF's own tags beyond those the forums share. */
    private const array TAGS = ['member', 'anchor', 'bdo', 'float', 'black', 'blue', 'green', 'red', 'white', 'cowsay', 'kissy', 'chrissy'];

    /** The smileys SMF comes with, for boards that use no smileys of their own. */
    private const array SMILEYS = [':)', ';)', ':D', ';D', '>:(', ':(', ':o', '8)', '???', '::)', ':P', ':-[', ':-X', ':-\\', ':-*', ":'(", '>:D', '^-^', 'O0', ':))', 'C:-)', 'O:-)'];

    /** @var array<string, string> */
    private array $settings = [];
    /** @var array<int, array<string, scalar|null>> SMF's membergroups by id */
    private array $groups = [];
    private bool $v20 = false;
    /** @var list<string> the codes SMF showed as smileys */
    private array $smileys = [];
    /** Where SMF was installed, as it recorded it ("/var/www/forum"): its folders are found below --path from there. */
    private string $root = '';
    /** @var array<int, string> attachment folders by SMF's number for them, relative to --path */
    private array $folders = [];

    #[Override]
    public static function key(): string
    {
        return 'smf';
    }

    #[Override]
    public static function title(): string
    {
        return 'SMF 2.0 and 2.1';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return 'smf_';
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingTables(['settings', 'members', 'membergroups', 'categories', 'boards', 'topics', 'messages']);
        if ($missing !== []) {
            return $missing;
        }
        foreach ($this->source->select("SELECT variable, value FROM {$this->table('settings')}") as $row) {
            $this->settings[(string) $row['variable']] = (string) $row['value'];
        }
        $version = trim($this->settings['smfVersion'] ?? '');
        if (preg_match('/^2\.[01](?:$|[.\s])/', $version) !== 1) {
            return ["This is SMF \"{$version}\"; the importer reads SMF 2.0 and 2.1."];
        }
        $this->v20 = str_starts_with($version, '2.0');
        // SMF 2.1 is always UTF-8; 2.0 only once converted (or on PostgreSQL).
        if ($this->v20 && strtoupper($this->settings['global_character_set'] ?? '') !== 'UTF-8' && $this->source->driver() !== 'pgsql') {
            return ['This SMF board does not keep its text in UTF-8. Convert it in SMF first (Admin, Forum Maintenance, Routine: "Convert the database to UTF-8"), then import it.'];
        }

        $this->smileys = ($this->settings['smiley_enable'] ?? '0') === '1' && $this->hasTable('smileys')
            ? array_map(static fn (mixed $code): string => self::text((string) $code), $this->source->column("SELECT code FROM {$this->table('smileys')}"))
            : self::SMILEYS;
        $themeDirectory = $this->hasTable('themes')
            ? (string) ($this->source->scalar("SELECT value FROM {$this->table('themes')} WHERE id_member = 0 AND id_theme = 1 AND variable = 'theme_dir'") ?? '')
            : '';
        $this->root = preg_match('~^(.+)/Themes/[^/]+/?$~', str_replace('\\', '/', trim($themeDirectory)), $m) === 1 ? $m[1] : '';
        $this->folders = $this->attachmentFolders();
        return [];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->importGroups(...),
            'Smileys' => $this->ownSmileys(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Ignored members' => $this->ignored(...),
            'Group moderators and requests' => $this->leaders(...),
            'Categories and boards' => $this->boards(...),
            'Topics' => $this->topics(...),
            'Attachments' => $this->attachments(...),
            'Posts' => $this->posts(...),
            'Polls' => $this->polls(...),
            'Personal messages' => $this->conversations(...),
            'Bans' => $this->bans(...),
            'Members held back' => $this->held(...),
            'Warnings' => $this->warned(...),
            'Open reports' => $this->reported(...),
            'Post-count groups' => $this->titles(...),
            'Reserved names and domains' => $this->refused(...),
            'Notifications' => $this->watches(...),
            'Ignored boards' => $this->ignoredBoards(...),
            'Likes' => $this->likes(...),
        ];
    }

    /** Smileys of the forum's own (with "customized smileys" on); those SMF comes with are emoji here. */
    private function ownSmileys(): int
    {
        if (($this->settings['smiley_enable'] ?? '0') !== '1' || !$this->hasTable('smileys')) {
            return 0;
        }
        $folder = $this->folder($this->settings['smileys_dir'] ?? '') ?? 'Smileys';
        $set = self::relative($this->settings['smiley_sets_default'] ?? '') ?? 'default';
        // SMF 2.1 names a file per set of smileys, 2.0 the same one for all.
        $files = $this->hasTable('smiley_files')
            ? array_column($this->source->select("SELECT id_smiley, filename FROM {$this->table('smiley_files')} WHERE smiley_set = ?", [$set]), 'filename', 'id_smiley')
            : [];
        $smileys = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('smileys')} ORDER BY hidden, smiley_row, smiley_order, id_smiley") as $order => $row) {
            $id = (int) $row['id_smiley'];
            $file = (string) ($files[$id] ?? $row['filename'] ?? '');
            $smileys[] = [
                'id' => $id,
                'codes' => [self::text((string) $row['code'])],
                'picture' => $file !== '' ? $file : "#{$id}",
                'path' => $this->from->file($folder . '/' . $set . '/' . (self::relative($file) ?? '')),
                'name' => self::text((string) $row['description']),
                'order' => $order,
            ];
        }
        return $this->importSmilies($smileys);
    }

    private function importGroups(): int
    {
        $this->writer->systemGroup(self::GUESTS, SystemGroup::Guest);
        $this->writer->systemGroup(self::MEMBERS, SystemGroup::Registered);
        $powers = [];
        $query = "SELECT id_group, permission FROM {$this->table('permissions')} WHERE add_deny = 1 AND permission IN ('admin_forum', 'moderate_forum')";
        foreach ($this->hasTable('permissions') ? $this->source->select($query) : [] as $row) {
            $powers[(int) $row['id_group']][(string) $row['permission']] = true;
        }
        $moderated = $this->hasTable('group_moderators') ? array_flip(array_map(intval(...), $this->source->column("SELECT DISTINCT id_group FROM {$this->table('group_moderators')}"))) : [];
        $created = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('membergroups')} ORDER BY id_group") as $row) {
            $id = (int) $row['id_group'];
            $this->groups[$id] = $row;
            if ($id === self::ADMINISTRATORS || $id === self::GLOBAL_MODERATORS) {
                $this->writer->systemGroup($id, $id === self::ADMINISTRATORS ? SystemGroup::Administrator : SystemGroup::Moderator);
                continue;
            }
            // SMF counts the moderators of a board into this group while they are on it; post-count groups become titles.
            if ($id === self::BOARD_MODERATORS || (int) $row['min_posts'] >= 0) {
                continue;
            }
            $title = self::text((string) $row['group_name']);
            $existed = $this->map->get('group', $id) !== null;
            $type = (int) ($row['group_type'] ?? 0);
            $this->writer->group($id, $title, GroupStyle::fromColor((string) ($row['online_color'] ?? '')), match (true) {
                isset($powers[$id]) => GroupAccess::Internal,
                (int) ($row['hidden'] ?? 0) === self::INVISIBLE => GroupAccess::Private,
                $type === self::FREE => GroupAccess::Open,
                $type === self::REQUESTABLE => GroupAccess::Request,
                // Members of a private group are chosen: by its moderators, where it has some.
                $type === self::ASSIGNED && isset($moderated[$id]) => GroupAccess::Invite,
                default => GroupAccess::Internal,
            }, Formatter::escapeText(self::text((string) ($row['description'] ?? ''))));
            if ($existed) {
                continue;
            }
            $created++;
            if (isset($powers[$id]['admin_forum'])) {
                $this->report->note("Members of \"{$title}\" could administer SMF; make them administrators here if they still should be.");
            } elseif (isset($powers[$id]['moderate_forum'])) {
                $this->report->note("Members of \"{$title}\" could moderate members in SMF; give the group moderation permissions here if they still should.");
            }
        }
        $this->map->preload('group');
        return $created;
    }

    private function leaders(): int
    {
        $moderators = $this->hasTable('group_moderators') ? $this->source->select("SELECT id_group, id_member FROM {$this->table('group_moderators')} ORDER BY id_group, id_member") : [];
        $requests = [];
        if ($this->hasTable('log_group_requests')) {
            // SMF 2.1 keeps the requests it has an answer to.
            $open = $this->hasColumn('log_group_requests', 'status') ? 'status = 0' : '1 = 1';
            $requests = $this->source->select("SELECT * FROM {$this->table('log_group_requests')} WHERE {$open} ORDER BY id_request");
        }
        return $this->groupRoles(
            array_map(static fn (array $row): array => [(int) $row['id_group'], (int) $row['id_member']], $moderators),
            array_map(static fn (array $row): array => [
                'group' => (int) $row['id_group'], 'user' => (int) $row['id_member'], 'note' => self::text((string) $row['reason']), 'at' => (int) $row['time_applied'],
            ], $requests),
        );
    }

    /**
     * The forum's own profile fields, whose answers SMF keeps as options of
     * the default theme. Of those SMF 2.1 comes with, the location is part
     * of every profile here, and ICQ and Skype are gone.
     */
    private function ownFields(): int
    {
        if ($this->missingTables(['custom_fields', 'themes']) !== []) {
            return 0;
        }
        [$yes, $no] = $this->writer->yesAndNo();
        $fields = [];
        $read = [];
        $hidden = [];
        $order = $this->hasColumn('custom_fields', 'field_order') ? 'field_order, id_field' : 'id_field';
        foreach ($this->source->select("SELECT * FROM {$this->table('custom_fields')} WHERE active = 1 ORDER BY {$order}") as $row) {
            $column = (string) $row['col_name'];
            if (in_array($column, ['cust_loca', 'cust_icq', 'cust_skype'], true)) {
                continue;
            }
            $title = self::fieldText((string) $row['field_name']);
            if ((int) $row['private'] === 3) {
                $hidden[] = $title;
                continue;
            }
            $type = (string) $row['field_type'];
            $choices = $type === 'select' || $type === 'radio' ? array_map(self::fieldText(...), explode(',', (string) $row['field_options'])) : [];
            $fields[] = new ImportedField(
                oldId: (int) $row['id_field'],
                title: $title,
                type: match (true) {
                    $type === 'textarea' => 'textarea',
                    $type === 'check', $choices !== [] => 'choice',
                    default => 'text',
                },
                description: self::fieldText((string) $row['field_desc']),
                choices: $type === 'check' ? [$yes, $no] : $choices,
                maxLength: $type === 'text' || $type === 'textarea' ? (int) $row['field_length'] : 0,
                // 2 at registration asks for an answer; 2 in "private" shows it to the member and administrators.
                isRequired: (int) $row['show_reg'] === 2,
                audience: (int) $row['private'] === 2 ? 'staff' : 'everyone',
                showInPosts: (int) $row['show_display'] === 1,
                onlyIfUsed: $column === 'cust_gender',
            );
            $read[$column] = [(int) $row['id_field'], match (true) {
                $type === 'check' => static fn (string $stored): string => $stored === '1' ? $yes : '',
                (int) $row['bbc'] === 1 => $this->plain(...),
                default => self::fieldText(...),
            }];
        }
        if ($hidden !== []) {
            $this->report->note('Profile fields that only administrators saw in SMF were left out, since members see everything in their own profile here: ' . implode(', ', $hidden) . '.');
        }
        return $this->profileFields($fields, (function () use ($read): iterable {
            foreach ($this->batches('members', 'id_member', 0) as $members) {
                $answers = [];
                $query = "SELECT id_member, variable, value FROM {$this->table('themes')} WHERE id_theme = 1 AND id_member IN (?) AND variable IN (?)";
                $ids = array_map(static fn (array $row): int => (int) $row['id_member'], $members);
                foreach ($read === [] ? [] : $this->source->select($query, [$ids, array_keys($read)]) as $row) {
                    [$field, $value] = $read[(string) $row['variable']];
                    $answers[] = ['member' => (int) $row['id_member'], 'field' => $field, 'value' => $value((string) $row['value'])];
                }
                yield $answers;
            }
        })());
    }

    /** A field's name, option or answer; SMF 2.1 names those it comes with by a phrase. */
    private static function fieldText(string $stored): string
    {
        return self::text(strtr($stored, ['{gender}' => 'Gender', '{gender_desc}' => '', '{gender_0}' => 'None', '{gender_1}' => 'Male', '{gender_2}' => 'Female']));
    }

    /** The members on a member's ignore list ("5,9"); buddies stay behind, since following somebody here brings alerts. */
    private function ignored(): int
    {
        return $this->ignoredMembers((function (): iterable {
            foreach ($this->batches('members', 'id_member', 0, "pm_ignore_list <> ''") as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    foreach (self::ids((string) $row['pm_ignore_list']) as $ignored) {
                        $batch[] = ['member' => (int) $row['id_member'], 'ignored' => $ignored, 'at' => 0];
                    }
                }
                yield $batch;
            }
        })());
    }

    /**
     * What a member's groups are here, those by the number of posts aside.
     *
     * @param array<string, scalar|null> $row
     * @return list<int>
     */
    private function groupsOf(array $row): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (int $group): ?int => $this->map->get('group', $group),
            [(int) $row['id_group'], ...self::ids((string) $row['additional_groups'])],
        ))));
    }

    private function members(): int
    {
        $count = 0;
        $hasThemes = $this->hasTable('themes');
        $hasAttachments = $this->hasTable('attachments');
        $avatarFolder = $this->folder($this->settings['custom_avatar_dir'] ?? '');
        $galleryFolder = $this->folder($this->settings['avatar_directory'] ?? '');
        foreach ($this->batches('members', 'id_member', $this->map->last('user'), '1 = 1', [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id_member'], $rows);
            // SMF 2.1 keeps the location as a profile field, with the default theme.
            $locations = [];
            $query = "SELECT id_member, value FROM {$this->table('themes')} WHERE id_member IN (?) AND id_theme = 1 AND variable = 'cust_loca'";
            foreach (!$this->v20 && $hasThemes ? $this->source->select($query, [$ids]) : [] as $row) {
                $locations[(int) $row['id_member']] = self::text((string) $row['value']);
            }
            // Uploaded avatars are attachments of no message; the newest is the one shown.
            $uploads = [];
            $query = "SELECT id_attach, id_member, id_folder, attachment_type, filename, file_hash FROM {$this->table('attachments')} WHERE id_member IN (?) AND id_msg = 0 ORDER BY id_attach";
            foreach ($hasAttachments ? $this->source->select($query, [$ids]) : [] as $row) {
                $uploads[(int) $row['id_member']] = $row;
            }

            $count += $this->atomically(function () use ($rows, $locations, $uploads, $avatarFolder, $galleryFolder): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['id_member'];
                    $mapped = $this->groupsOf($row);
                    $login = self::text((string) $row['member_name']);
                    $name = self::text((string) $row['real_name']);
                    if ($name === '') {
                        $name = $login;
                    } elseif (mb_strtolower($name) !== mb_strtolower($login)) {
                        $this->report->count('members who now sign in with the name others saw or their e-mail address');
                    }
                    // SMF salts the hash with the sign-in name as it stores it.
                    $password = self::password((string) $row['member_name'], (string) $row['passwd']);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $this->writer->user(
                        oldId: $oldId,
                        username: $name,
                        email: self::text((string) $row['email_address']),
                        passwordHash: $password,
                        primaryGroupId: match (true) {
                            in_array(SystemGroup::Administrator->value, $mapped, true) => SystemGroup::Administrator->value,
                            in_array(SystemGroup::Moderator->value, $mapped, true) => SystemGroup::Moderator->value,
                            default => SystemGroup::Registered->value,
                        },
                        groupIds: array_values(array_diff($mapped, [SystemGroup::Guest->value])),
                        createdAt: (int) $row['date_registered'],
                        lastActivityAt: (int) $row['last_login'],
                        state: self::state((int) $row['is_activated']),
                        signature: $this->markdown((string) $row['signature']),
                        website: self::text((string) $row['website_url']),
                        location: $this->v20 ? self::text((string) ($row['location'] ?? '')) : ($locations[$oldId] ?? ''),
                        timezone: $this->timezone($row),
                        locale: $this->writer->locale(self::language((string) $row['lngfile'] !== '' ? (string) $row['lngfile'] : ($this->settings['language'] ?? ''))),
                        showOnline: (int) $row['show_online'] === 1,
                        // 0 anyone, 1 anyone not ignored; 2 only buddies and 3 only staff, which the board does not have.
                        allowConversations: (int) ($row['pm_receive_from'] ?? 1) <= 1,
                        customTitle: self::text((string) $row['usertitle']),
                        avatarPath: $this->avatar((string) $row['avatar'], $uploads[$oldId] ?? null, $avatarFolder, $galleryFolder),
                    );
                }
                return count($rows);
            });
        }
        $this->map->preload('user');
        return $count;
    }

    /** A password hash the board can check, or "" when the member must choose a new one. */
    private static function password(string $memberName, string $hash): string
    {
        // SMF 2.1 hashes with bcrypt; SMF 2.0 with sha1 (and 2.1 until the member signs in again).
        return preg_match('/^\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}$/', $hash) === 1 || preg_match('/^[a-f0-9]{40}$/i', $hash) === 1
            ? LegacyPasswords::smf($memberName, $hash)
            : '';
    }

    /** SMF's activation status; 10 more means banned as well, which the bans carry over. */
    private static function state(int $activated): string
    {
        return match ($activated % 10) {
            1 => 'valid',
            // Not activated yet, or not since changing the e-mail address.
            0, 2 => 'email_pending',
            // Asked for the account to be deleted, which an administrator had yet to approve.
            4 => 'disabled',
            // Awaiting approval, or a parent's consent.
            default => 'moderated',
        };
    }

    /**
     * A member's time zone: their own (SMF 2.1) or the board's, moved by the
     * hours SMF added on top (the only setting SMF 2.0 had for members).
     *
     * @param array<string, scalar|null> $row
     */
    private function timezone(array $row): string
    {
        $zone = Zones::known(trim((string) ($row['timezone'] ?? ''))) ?? Zones::known(trim($this->settings['default_timezone'] ?? ''));
        $extra = (float) ($row['time_offset'] ?? 0) + (float) ($this->settings['time_offset'] ?? 0);
        if (abs($extra) < 0.01) {
            return $zone ?? '';
        }
        $hours = new DateTimeZone($zone ?? 'UTC')->getOffset(new DateTimeImmutable('now', new DateTimeZone('UTC'))) / 3600 + $extra;
        return Timezones::fromOffset((string) $hours);
    }

    /** SMF's language ("german_informal", "english-utf8") as a code the board knows. */
    private static function language(string $file): string
    {
        $name = strtolower(preg_replace('/-utf8$/i', '', trim($file)) ?? '');
        return match (true) {
            str_starts_with($name, 'german') => 'de',
            str_starts_with($name, 'english') => 'en',
            default => $name,
        };
    }

    /**
     * An avatar SMF kept as a file: uploaded (in its avatar folder, or, in
     * SMF 2.0, among the attachments) or chosen from its gallery.
     *
     * @param array<string, scalar|null>|null $upload
     */
    private function avatar(string $avatar, ?array $upload, ?string $avatarFolder, ?string $galleryFolder): ?string
    {
        if ($upload !== null) {
            $relative = (int) $upload['attachment_type'] === 1
                ? ($avatarFolder !== null ? self::relative($avatarFolder . '/' . (string) $upload['filename']) : null)
                : $this->attachmentFile($upload);
            return $relative !== null ? $this->from->file($relative) : null;
        }
        $avatar = self::text($avatar);
        // Images elsewhere (http://…, gravatar://…) are not files of the old board.
        if ($avatar === '' || $galleryFolder === null || preg_match('~^[a-z][a-z0-9+.-]*:~i', $avatar) === 1) {
            return null;
        }
        $relative = self::relative($galleryFolder . '/' . $avatar);
        return $relative !== null ? $this->from->file($relative) : null;
    }

    private function boards(): int
    {
        $this->writer->removeDefaultForums();
        $categories = $this->source->select("SELECT * FROM {$this->table('categories')} ORDER BY cat_order, id_cat");
        // Parents before their children; SMF numbers the order of all boards together.
        $boards = $this->source->select("SELECT * FROM {$this->table('boards')} ORDER BY child_level, board_order, id_board");
        $access = $this->boardAccess($boards);
        $created = 0;
        $this->atomically(function () use ($categories, $boards, $access, &$created): void {
            foreach ($categories as $row) {
                if ($this->map->get('category', (int) $row['id_cat']) !== null) {
                    continue;
                }
                $this->writer->node(
                    oldId: (int) $row['id_cat'],
                    type: 'category',
                    title: $this->words((string) $row['name']),
                    parentId: 0,
                    displayOrder: (int) $row['cat_order'],
                    description: $this->words((string) ($row['description'] ?? '')),
                    mapAs: 'category',
                );
                $created++;
            }
            foreach ($boards as $row) {
                $oldId = (int) $row['id_board'];
                if ($this->map->get('forum', $oldId) !== null) {
                    continue;
                }
                $redirect = self::text((string) ($row['redirect'] ?? ''));
                $id = $this->writer->node(
                    oldId: $oldId,
                    type: $redirect !== '' ? 'link' : 'forum',
                    title: $this->words((string) $row['name']),
                    parentId: (int) $row['id_parent'] > 0
                        ? ($this->map->get('forum', (int) $row['id_parent']) ?? 0)
                        : ($this->map->get('category', (int) $row['id_cat']) ?? 0),
                    displayOrder: (int) $row['board_order'],
                    description: $this->words((string) $row['description']),
                    linkUrl: $redirect,
                    // SMF writes down where posts do not count.
                    countMessages: (int) ($row['count_posts'] ?? 0) === 0,
                );
                $this->writer->nodeAccess($id, $access[$oldId] ?? []);
                $created++;
            }
        });
        $this->map->preload('forum');
        $recycle = $this->recycleBoard();
        if ($recycle > 0 && $this->map->get('forum', $recycle) !== null) {
            $this->report->note("SMF's recycle bin is a forum here; what it held from boards and topics that still exist is back there, deleted, so moderators can restore it.");
        }
        $moderators = ($this->hasTable('moderators') ? (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('moderators')}") : 0)
            + ($this->hasTable('moderator_groups') ? (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('moderator_groups')}") : 0);
        if ($moderators > 0) {
            $this->report->note("SMF's board moderators were not carried over: give them, or a group of theirs, moderation permissions in those forums.");
        }
        return $created;
    }

    /**
     * Who may see each board: the groups SMF lists for it, except those it
     * keeps out (SMF 2.1, when denying is turned on), which SMF keeps out
     * whatever else their members may. Here a group of SMF's own making is
     * kept out the same way; guests, registered members and moderators are
     * groups everyone of their kind is in, so they only stop granting it.
     * Administrators see every board, as in SMF. Who may write there says
     * the board's permission profile.
     *
     * @param list<array<string, scalar|null>> $boards
     * @return array<int, array<int, ForumAccess>> board => board group => what it may
     */
    private function boardAccess(array $boards): array
    {
        $denying = ($this->settings['deny_boards_access'] ?? '0') === '1';
        $mapped = [];
        foreach (array_unique([self::GUESTS, self::MEMBERS, ...array_keys($this->groups)]) as $gid) {
            $boardGroup = $this->map->get('group', $gid);
            if ($boardGroup !== null && $boardGroup !== SystemGroup::Administrator->value) {
                $mapped[$gid] = $boardGroup;
            } elseif ($boardGroup === null && (int) ($this->groups[$gid]['min_posts'] ?? -1) >= 0) {
                // No group here, but its members had rights by it.
                $mapped[$gid] = -$gid;
            }
        }
        $refusing = ($this->settings['permission_enable_deny'] ?? '0') === '1';
        $shared = [SystemGroup::Guest->value, SystemGroup::Registered->value, SystemGroup::Moderator->value];
        $profiles = $this->writingByProfile();
        $ownOnly = [];
        $access = [];
        $places = [];
        $lost = [];
        $keptOut = [];
        $notKeptOut = [];
        foreach ($boards as $board) {
            $id = (int) $board['id_board'];
            $allowed = self::ids((string) $board['member_groups']);
            $denied = $denying ? self::ids((string) ($board['deny_member_groups'] ?? '')) : [];
            $name = $this->words((string) $board['name']);
            $places[$id] = ['name' => $name, 'parent' => (int) $board['id_parent'], 'threads' => trim((string) ($board['redirect'] ?? '')) === ''];
            foreach ($mapped as $gid => $boardGroup) {
                $isDenied = in_array($gid, $denied, true);
                $may = in_array($gid, $allowed, true) && !$isDenied;
                $never = $isDenied && !in_array($boardGroup, $shared, true);
                $writes = $profiles === null ? null : $profiles[(int) ($board['id_profile'] ?? 1)][$gid] ?? [];
                $does = static fn (string ...$permissions): ?bool => $writes === null ? null : array_any($permissions, static fn (string $permission): bool => $writes[$permission] ?? false);
                // What SMF denies one group, no other one of a member's gives back.
                $refuses = static fn (string ...$permissions): bool => $refusing && !in_array($boardGroup, $shared, true) && $does(...$permissions) === false && ($writes[$permissions[0]] ?? null) === false;
                // Several of SMF's groups can be one of the board's: any may.
                $access[$id][$boardGroup] = new ForumAccess(
                    view: $may,
                    read: $may,
                    start: $does('post_new', 'post_unapproved_topics'),
                    reply: $does('post_reply_any', 'post_unapproved_replies_any'),
                    threadsHeld: $does('post_new') === false,
                    repliesHeld: $does('post_reply_any') === false,
                    never: [
                        ...($never ? [ForumRight::View] : []),
                        ...($refuses('post_new', 'post_unapproved_topics') ? [ForumRight::Start] : []),
                        ...($refuses('post_reply_any', 'post_unapproved_replies_any') ? [ForumRight::Reply] : []),
                    ],
                )->with($access[$id][$boardGroup] ?? null);
                if ($boardGroup < 0) {
                    continue;
                }
                if ($may && $gid !== self::GUESTS && $does('post_reply_own', 'post_unapproved_replies_own') === true && $does('post_reply_any', 'post_unapproved_replies_any') === false) {
                    $ownOnly[$name][] = $gid === self::MEMBERS ? 'regular members' : self::text((string) ($this->groups[$gid]['group_name'] ?? ''));
                }
                if ($isDenied) {
                    $group = $gid === self::GUESTS ? 'guests' : ($gid === self::MEMBERS ? 'regular members' : self::text((string) ($this->groups[$gid]['group_name'] ?? '')));
                    if ($never) {
                        $keptOut[$name][] = $group;
                    } else {
                        $notKeptOut[$name][] = $group;
                    }
                }
            }
            if (array_filter($allowed, fn (int $gid): bool => ($mapped[$gid] ?? -1) < 0 && $gid !== self::ADMINISTRATORS && isset($this->groups[$gid])) !== []) {
                $lost[] = $name;
            }
        }
        if ($ownOnly !== []) {
            $this->report->note('In these boards members could reply to their own topics only, which the board does not know; they cannot reply there until you allow it: ' . self::forumGroups($ownOnly) . '.');
        }
        if ($lost !== []) {
            $this->report->note('Post-count groups or the moderators of a board could see these boards in SMF, which they cannot here until you allow it: ' . implode(', ', $lost) . '.');
        }
        if ($keptOut !== []) {
            $this->report->note('SMF kept groups out of these boards, and so does the board, whatever else their members may (administrators in them too): ' . self::forumGroups($keptOut) . '.');
        }
        if ($notKeptOut !== []) {
            $this->report->note('SMF kept groups out of these boards; here their members still see them where another of their groups may, so check who can: ' . self::forumGroups($notKeptOut) . '.');
        }
        return $this->noMoreThanBefore(
            $access,
            $places,
            array_map(
                fn (array $row): array => [[...$this->groupsOf($row), -(int) $row['id_post_group']], (int) $row['members']],
                $this->source->select("SELECT id_group, additional_groups, id_post_group, COUNT(*) AS members FROM {$this->table('members')} GROUP BY id_group, additional_groups, id_post_group"),
            ),
        );
    }

    /**
     * Who may start topics and reply, by permission profile (each board has
     * one) and group: granted, and not denied to the group. Posts that need
     * approval have permissions of their own, which count while SMF's
     * moderation of posts is on.
     *
     * @return ?array<int, array<int, array<string, bool>>> profile => group => permission => true; null when SMF's table is missing
     */
    private function writingByProfile(): ?array
    {
        if (!$this->hasTable('board_permissions')) {
            return null;
        }
        $wanted = ['post_new', 'post_reply_any', 'post_reply_own'];
        if (($this->settings['postmod_active'] ?? '0') === '1') {
            array_push($wanted, 'post_unapproved_topics', 'post_unapproved_replies_any', 'post_unapproved_replies_own');
        }
        $profiles = [];
        // Denials last, so that they win.
        foreach ($this->source->select("SELECT id_group, id_profile, permission, add_deny FROM {$this->table('board_permissions')} WHERE permission IN (?) ORDER BY add_deny DESC", [$wanted]) as $row) {
            $profiles[(int) $row['id_profile']][(int) $row['id_group']][(string) $row['permission']] = (int) $row['add_deny'] === 1;
        }
        return $profiles;
    }

    /** The board SMF moves what is deleted into, or 0. */
    private function recycleBoard(): int
    {
        return ($this->settings['recycle_enable'] ?? '0') === '1' ? max(0, (int) ($this->settings['recycle_board'] ?? 0)) : 0;
    }

    private function topics(): int
    {
        $recycle = $this->recycleBoard();
        $count = 0;
        foreach ($this->batches('topics', 'id_topic', $this->map->last('thread'), '1 = 1', [], 500) as $rows) {
            $messageIds = [];
            foreach ($rows as $row) {
                array_push($messageIds, (int) $row['id_first_msg'], (int) $row['id_last_msg']);
            }
            $messages = [];
            $query = "SELECT id_msg, subject, poster_time, poster_name FROM {$this->table('messages')} WHERE id_msg IN (?)";
            foreach ($this->source->select($query, [array_values(array_unique($messageIds))]) as $message) {
                $messages[(int) $message['id_msg']] = $message;
            }
            $count += $this->atomically(function () use ($rows, $messages, $recycle): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['id_topic'];
                    if ((int) ($row['id_redirect_topic'] ?? 0) > 0) {
                        continue;
                    }
                    $board = (int) $row['id_board'];
                    $deleted = false;
                    if ($recycle > 0 && $board === $recycle) {
                        $from = (int) $row['id_previous_board'];
                        $original = (int) $row['id_previous_topic'];
                        if ($from > 0 && $from !== $recycle && $this->map->get('forum', $from) !== null) {
                            [$board, $deleted] = [$from, true];
                        } elseif ($original > 0 && ($thread = $this->map->get('thread', $original)) !== null) {
                            // Posts recycled one by one: they go back to their thread (deleted, see posts()).
                            $this->map->set('thread', $oldId, $thread);
                            continue;
                        }
                    }
                    $node = $this->map->get('forum', $board);
                    $first = $messages[(int) $row['id_first_msg']] ?? null;
                    if ($node === null || $first === null) {
                        continue;
                    }
                    $user = $this->user((int) $row['id_member_started']);
                    $id = $this->writer->thread(
                        oldId: $oldId,
                        nodeId: $node,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : (self::text((string) $first['poster_name']) ?: 'Guest'),
                        title: self::text((string) $first['subject']),
                        createdAt: (int) $first['poster_time'],
                        viewCount: (int) $row['num_views'],
                        sticky: (int) $row['is_sticky'] > 0,
                        locked: (int) $row['locked'] > 0,
                        state: $deleted ? 'deleted' : ((int) $row['approved'] === 1 ? 'visible' : 'moderated'),
                    );
                    if ($deleted) {
                        // SMF does not record when; it was after the last post.
                        $this->writer->deletion('thread', $id, 0, (int) ($messages[(int) $row['id_last_msg']]['poster_time'] ?? $first['poster_time']));
                    }
                    $done++;
                }
                return $done;
            });
        }
        // The notice SMF 2.1 leaves where a topic was moved from leads to the topic.
        foreach ($this->notices() as $notice => $target) {
            $thread = $this->map->get('thread', $target);
            if ($thread !== null && $this->map->get('thread', $notice) === null) {
                $this->map->set('thread', $notice, $thread);
            }
        }
        return $count;
    }

    /**
     * The notices SMF 2.1 leaves where a topic was moved from.
     *
     * @return array<int, int> notice => the topic it leads to
     */
    private function notices(): array
    {
        if ($this->v20) {
            return [];
        }
        $notices = [];
        foreach ($this->source->select("SELECT id_topic, id_redirect_topic FROM {$this->table('topics')} WHERE id_redirect_topic > 0") as $row) {
            $notices[(int) $row['id_topic']] = (int) $row['id_redirect_topic'];
        }
        return $notices;
    }

    /**
     * Topics of the recycle bin that hold posts SMF recycled one by one.
     *
     * @return array<int, int> topic => the topic the posts came from
     */
    private function recycledTopics(): array
    {
        $recycle = $this->recycleBoard();
        if ($recycle === 0) {
            return [];
        }
        $topics = [];
        $query = "SELECT id_topic, id_previous_topic FROM {$this->table('topics')} WHERE id_board = ? AND id_previous_topic > 0";
        foreach ($this->source->select($query, [$recycle]) as $row) {
            $topics[(int) $row['id_topic']] = (int) $row['id_previous_topic'];
        }
        return $topics;
    }

    private function attachments(): int
    {
        $files = "id_msg > 0 AND attachment_type = 0";
        if (!$this->hasTable('attachments') || (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('attachments')} WHERE {$files}") === 0) {
            return 0;
        }
        if ($this->from->path === '') {
            $this->report->warn("Attachments were not imported: give the old board's directory (--path) to bring them over.");
            return 0;
        }
        $waiting = (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('attachments')} WHERE {$files} AND approved = 0");
        if ($waiting > 0) {
            $this->report->warn("{$waiting} attachments were waiting for approval in SMF and were left out.");
        }
        $count = 0;
        foreach ($this->batches('attachments', 'id_attach', $this->map->last('attachment'), "{$files} AND approved = 1", [], 100) as $rows) {
            $posts = [];
            $query = "SELECT id_msg, id_member, poster_time FROM {$this->table('messages')} WHERE id_msg IN (?)";
            foreach ($this->source->select($query, [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['id_msg'], $rows)))]) as $post) {
                $posts[(int) $post['id_msg']] = $post;
            }
            foreach ($rows as $row) {
                $post = $posts[(int) $row['id_msg']] ?? null;
                $relative = $this->attachmentFile($row);
                if ($post === null || $relative === null) {
                    $this->report->count('attachment files missing');
                    continue;
                }
                $id = $this->writer->attachment(
                    oldId: (int) $row['id_attach'],
                    path: (string) $this->from->file($relative),
                    filename: self::text((string) $row['filename']),
                    userId: $this->user((int) $post['id_member']),
                    key: 'import:smf:' . (int) $row['id_msg'],
                    createdAt: (int) $post['poster_time'],
                    downloads: (int) $row['downloads'],
                );
                $count += $id !== null ? 1 : 0;
            }
        }
        return $count;
    }

    /**
     * Where an attachment's file is, relative to --path: named by its id and
     * hash ("12_3fa….dat" since SMF 2.1, without ".dat" before), or, for
     * files from before SMF 2.0, by its cleaned-up name.
     *
     * @param array<string, scalar|null> $row
     */
    private function attachmentFile(array $row): ?string
    {
        $folder = $this->folders[(int) $row['id_folder']] ?? ($this->folders === [] ? null : $this->folders[min(array_keys($this->folders))]);
        if ($folder === null) {
            return null;
        }
        $id = (int) $row['id_attach'];
        $hash = preg_replace('/[^a-f0-9]/i', '', (string) $row['file_hash']) ?? '';
        if ($hash !== '') {
            $names = ["{$id}_{$hash}.dat", "{$id}_{$hash}"];
        } else {
            $clean = preg_replace(['/\s/', '/[^\w_.\-]/'], ['_', ''], (string) $row['filename']) ?? '';
            $names = [$id . '_' . strtr($clean, '.', '_') . md5($clean), preg_replace('~\.[.]+~', '.', $clean) ?? $clean];
        }
        foreach ($names as $name) {
            $relative = self::relative($folder . '/' . $name);
            if ($relative !== null && is_file((string) $this->from->file($relative))) {
                return $relative;
            }
        }
        return self::relative($folder . '/' . $names[0]);
    }

    /**
     * SMF's attachment folders: one path, or (when there are several) a list
     * by number, as JSON (2.1) or serialized (2.0).
     *
     * @return array<int, string> relative to --path
     */
    private function attachmentFolders(): array
    {
        $value = trim($this->settings['attachmentUploadDir'] ?? '');
        $paths = [];
        $decoded = $value !== '' ? json_decode($value, true) : null;
        if (is_array($decoded)) {
            foreach ($decoded as $number => $path) {
                if (is_string($path)) {
                    $paths[(int) $number] = $path;
                }
            }
        } elseif (str_starts_with($value, 'a:')) {
            // Read without unserialize(), as it is data of the old board.
            preg_match_all('/i:(\d+);s:\d+:"([^"]*)";/', $value, $m, PREG_SET_ORDER);
            foreach ($m as [, $number, $path]) {
                $paths[(int) $number] = $path;
            }
        } elseif ($value !== '') {
            $paths[1] = $value;
        }
        $folders = [];
        foreach ($paths as $number => $path) {
            $folder = $this->folder($path);
            if ($folder !== null) {
                $folders[$number] = $folder;
            }
        }
        return $folders;
    }

    /**
     * A folder SMF names by its full path on the old server, below --path:
     * at the same place under the SMF directory, or one of its name.
     */
    private function folder(string $path): ?string
    {
        $path = rtrim(str_replace('\\', '/', trim($path)), '/');
        if ($path === '') {
            return null;
        }
        if ($this->root !== '' && str_starts_with($path, $this->root . '/')) {
            return self::relative(substr($path, strlen($this->root) + 1));
        }
        return self::relative(basename($path));
    }

    private function posts(): int
    {
        $count = 0;
        $hasAttachments = $this->hasTable('attachments');
        $recycled = $this->recycledTopics();
        // A moved topic's notice leads to the topic, but its message ("This topic has been moved…") is not one of its posts.
        $notices = $this->notices();
        $attachment = function (array $attributes, string $text): ?int {
            $id = $attributes['id'] ?? ($attributes['default'] ?? '');
            return ctype_digit($id) ? $this->map->get('attachment', (int) $id) : null;
        };
        foreach ($this->batches('messages', 'id_msg', $this->map->last('post'), '1 = 1', [], 250) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id_msg'], $rows);
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['id_topic'], $rows));
            $query = "SELECT DISTINCT id_msg FROM {$this->table('attachments')} WHERE attachment_type = 0 AND approved = 1 AND id_msg IN (?)";
            $withFiles = $hasAttachments ? array_flip(array_map(intval(...), $this->source->column($query, [$ids]))) : [];
            $count += $this->atomically(function () use ($rows, $threads, $withFiles, $recycled, $notices, $attachment): int {
                $done = 0;
                foreach ($rows as $row) {
                    $topic = (int) $row['id_topic'];
                    $thread = $threads[$topic] ?? null;
                    if ($thread === null || isset($notices[$topic])) {
                        continue;
                    }
                    $oldId = (int) $row['id_msg'];
                    $user = $this->user((int) $row['id_member']);
                    $poster = self::text((string) $row['poster_name']);
                    $name = $user > 0 ? $this->writer->usernameOf($user) : ($poster !== '' ? $poster : 'Guest');
                    // A post recycled on its own is in its old thread again, deleted.
                    $deleted = isset($recycled[$topic]) && $this->map->get('thread', $recycled[$topic]) === $thread;
                    $editor = self::text((string) $row['modified_name']);
                    $id = $this->writer->post(
                        oldId: $oldId,
                        threadId: $thread,
                        userId: $user,
                        username: $name,
                        createdAt: (int) $row['poster_time'],
                        message: $this->markdown((string) $row['body'], (int) $row['smileys_enabled'] === 1, $attachment),
                        attachments: isset($withFiles[$oldId]) ? $this->writer->pendingAttachments('import:smf:' . $oldId) : [],
                        state: $deleted ? 'deleted' : ((int) $row['approved'] === 1 ? 'visible' : 'moderated'),
                        editCount: (int) $row['modified_time'] > 0 ? 1 : 0,
                        lastEditAt: (int) $row['modified_time'],
                        // SMF keeps only the editor's name: the author's, or someone the board cannot tell.
                        lastEditUserId: $user > 0 && $editor !== '' && in_array($editor, [$name, $poster], true) ? $user : 0,
                        ip: self::ip($row['poster_ip']),
                    );
                    if ($deleted) {
                        // SMF does not record when.
                        $this->writer->deletion('post', $id, 0, (int) $row['poster_time']);
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    private function polls(): int
    {
        if (!$this->hasTable('polls') || !$this->hasTable('poll_choices')) {
            return 0;
        }
        $count = 0;
        $guests = 0;
        foreach ($this->batches('polls', 'id_poll', 0, '1 = 1', [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id_poll'], $rows);
            $topics = [];
            $query = "SELECT t.id_poll, t.id_topic, f.poster_time AS started, l.poster_time AS ended FROM {$this->table('topics')} t
                INNER JOIN {$this->table('messages')} f ON f.id_msg = t.id_first_msg
                INNER JOIN {$this->table('messages')} l ON l.id_msg = t.id_last_msg
                WHERE t.id_poll IN (?)";
            foreach ($this->source->select($query, [$ids]) as $row) {
                $topics[(int) $row['id_poll']] = $row;
            }
            $choices = [];
            foreach ($this->source->select("SELECT id_poll, id_choice, label FROM {$this->table('poll_choices')} WHERE id_poll IN (?) ORDER BY id_poll, id_choice", [$ids]) as $row) {
                $choices[(int) $row['id_poll']][(int) $row['id_choice']] = $this->plain((string) $row['label']);
            }
            $votes = [];
            foreach ($this->hasTable('log_polls') ? $this->source->select("SELECT id_poll, id_member, id_choice FROM {$this->table('log_polls')} WHERE id_poll IN (?) AND id_member > 0", [$ids]) : [] as $row) {
                $votes[(int) $row['id_poll']][] = $row;
            }
            $count += $this->atomically(function () use ($rows, $topics, $choices, $votes, &$guests): int {
                $done = 0;
                foreach ($rows as $row) {
                    $poll = (int) $row['id_poll'];
                    $topic = $topics[$poll] ?? null;
                    $thread = $topic !== null ? $this->map->get('thread', (int) $topic['id_topic']) : null;
                    if ($topic === null || $thread === null || !isset($choices[$poll])) {
                        continue;
                    }
                    // SMF records no time for votes; the poll began with its topic.
                    $position = array_flip(array_keys($choices[$poll]));
                    $list = [];
                    foreach ($votes[$poll] ?? [] as $vote) {
                        $user = $this->user((int) $vote['id_member']);
                        if ($user > 0 && isset($position[(int) $vote['id_choice']])) {
                            $list[] = ['user' => $user, 'option' => $position[(int) $vote['id_choice']], 'at' => (int) $topic['started']];
                        }
                    }
                    $guests += (int) ($row['num_guest_voters'] ?? 0);
                    // A poll locked by hand ended, as far as anyone can tell, with its topic's last post.
                    $closeAt = (int) $row['expire_time'];
                    if ((int) $row['voting_locked'] > 0) {
                        $closeAt = $closeAt > 0 ? min($closeAt, (int) $topic['ended']) : (int) $topic['ended'];
                    }
                    $this->writer->poll(
                        threadId: $thread,
                        question: $this->plain((string) $row['question']),
                        options: array_values($choices[$poll]),
                        votes: $list,
                        maxChoices: max(1, (int) $row['max_votes']),
                        changeVote: (int) $row['change_vote'] === 1,
                        closeAt: $closeAt,
                        createdAt: (int) $topic['started'],
                        results: match ((int) $row['hide_results']) {
                            1 => PollResults::AfterVote,
                            2 => PollResults::AfterClose,
                            default => PollResults::Always,
                        },
                    );
                    $done++;
                }
                return $done;
            });
        }
        if ($guests > 0) {
            $this->report->note("{$guests} votes of guests were not carried over: polls here count the votes of members.");
        }
        return $count;
    }

    /**
     * SMF keeps each personal message once, with a row for each member it
     * went to, and links each reply to the first message of its exchange
     * (id_pm_head): each exchange becomes a conversation among the members
     * who wrote in it and those it went to. A member who had a blind copy
     * gets a conversation of their own with the sender, so no one learns of
     * them. Members who deleted every message they had of an exchange have
     * left its conversation.
     */
    private function conversations(): int
    {
        if (!$this->hasTable('personal_messages') || !$this->hasTable('pm_recipients')) {
            return 0;
        }
        // Which messages belong together: only ids are kept, so large boards fit in memory.
        $groups = [];
        $last = 0;
        $query = "SELECT id_pm, id_pm_head FROM {$this->table('personal_messages')} WHERE id_pm > ? ORDER BY id_pm LIMIT 5000";
        while (($rows = $this->source->select($query, [$last])) !== []) {
            foreach ($rows as $row) {
                $last = (int) $row['id_pm'];
                $head = (int) $row['id_pm_head'] > 0 ? (int) $row['id_pm_head'] : $last;
                $groups[$head] = ($groups[$head] ?? '') . pack('N', $last);
            }
        }
        ksort($groups);
        $done = $this->map->many('conversation', array_keys($groups));
        $count = 0;
        foreach (array_chunk(array_keys(array_diff_key($groups, $done)), 50) as $heads) {
            $ids = [];
            foreach ($heads as $head) {
                array_push($ids, ...Value::ints(unpack('N*', $groups[$head])));
            }
            $messages = [];
            $recipients = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $query = "SELECT id_pm, id_member_from, deleted_by_sender, from_name, msgtime, subject, body FROM {$this->table('personal_messages')} WHERE id_pm IN (?)";
                foreach ($this->source->select($query, [$chunk]) as $row) {
                    $messages[(int) $row['id_pm']] = $row;
                }
                foreach ($this->source->select("SELECT id_pm, id_member, bcc, is_read, deleted FROM {$this->table('pm_recipients')} WHERE id_pm IN (?)", [$chunk]) as $row) {
                    $recipients[(int) $row['id_pm']][] = $row;
                }
            }
            $labels = $this->pmLabels($ids);
            foreach ($heads as $head) {
                $exchange = array_values(array_filter(array_map(
                    static fn (int $id): ?array => $messages[$id] ?? null,
                    Value::ints(unpack('N*', $groups[$head])),
                )));
                $count += $this->atomically(fn (): int => $this->conversation($head, $exchange, $recipients, $labels));
            }
        }
        return $count;
    }

    /**
     * The label each recipient gave these messages, which becomes a folder; of
     * several, the first. SMF 2.0 numbers a member's labels as they stand in
     * one column of theirs; 2.1 has tables for them.
     *
     * @param list<int> $messageIds
     * @return array<int, array<int, string>> by message and member of the old board
     */
    private function pmLabels(array $messageIds): array
    {
        $labels = [];
        foreach (array_chunk($messageIds, 500) as $chunk) {
            if ($this->v20) {
                $rows = $this->source->select(
                    "SELECT r.id_pm, r.id_member, r.labels, m.message_labels FROM {$this->table('pm_recipients')} r INNER JOIN {$this->table('members')} m ON m.id_member = r.id_member
                     WHERE r.id_pm IN (?) AND r.labels <> '' AND r.labels <> '-1' AND m.message_labels <> ''",
                    [$chunk],
                );
                foreach ($rows as $row) {
                    $names = explode(',', (string) $row['message_labels']);
                    $numbers = array_filter(explode(',', (string) $row['labels']), static fn (string $number): bool => ctype_digit($number) && isset($names[(int) $number]));
                    if ($numbers !== []) {
                        $labels[(int) $row['id_pm']][(int) $row['id_member']] = self::text($names[(int) reset($numbers)]);
                    }
                }
            } elseif ($this->hasTable('pm_labeled_messages') && $this->hasTable('pm_labels')) {
                $rows = $this->source->select(
                    "SELECT x.id_pm, l.id_member, l.name FROM {$this->table('pm_labeled_messages')} x INNER JOIN {$this->table('pm_labels')} l ON l.id_label = x.id_label
                     WHERE x.id_pm IN (?) ORDER BY l.id_label",
                    [$chunk],
                );
                foreach ($rows as $row) {
                    $labels[(int) $row['id_pm']][(int) $row['id_member']] ??= self::text((string) $row['name']);
                }
            }
        }
        return $labels;
    }

    /**
     * @param list<array<string, scalar|null>> $messages the messages of one exchange
     * @param array<int, list<array<string, scalar|null>>> $recipients by message
     * @param array<int, array<int, string>> $labels by message and member of the old board (see pmLabels())
     * @return int how many conversations it became
     */
    private function conversation(int $head, array $messages, array $recipients, array $labels): int
    {
        if ($messages === []) {
            return 0;
        }
        usort($messages, static fn (array $x, array $y): int => [(int) $x['msgtime'], (int) $x['id_pm']] <=> [(int) $y['msgtime'], (int) $y['id_pm']]);
        $participants = [];
        $kept = [];
        $blind = [];
        $folders = [];
        foreach ($messages as $message) {
            $from = $this->user((int) $message['id_member_from']);
            if ($from > 0) {
                $participants[$from] ??= true;
                $kept[$from] = ($kept[$from] ?? false) || (int) $message['deleted_by_sender'] === 0;
            }
            foreach ($recipients[(int) $message['id_pm']] ?? [] as $recipient) {
                $user = $this->user((int) $recipient['id_member']);
                if ($user === 0 || $user === $from) {
                    continue;
                }
                if ((int) $recipient['bcc'] === 1) {
                    $blind[] = [$message, $from, $user, $recipient];
                    continue;
                }
                $participants[$user] = ($participants[$user] ?? true) && (int) $recipient['is_read'] > 0;
                $kept[$user] = ($kept[$user] ?? false) || (int) $recipient['deleted'] === 0;
                $folders[$user] = $labels[(int) $message['id_pm']][(int) $recipient['id_member']] ?? $folders[$user] ?? '';
            }
        }
        $written = [];
        foreach ($blind as [$message, $from, $user, $recipient]) {
            $left = array_keys(array_filter([$from => (int) $message['deleted_by_sender'] === 1, $user => (int) $recipient['deleted'] === 1]));
            if ($from === 0 || count($left) === 2) {
                continue;
            }
            $id = $this->writer->conversation(null, self::text((string) $message['subject']), [$from => true, $user => (int) $recipient['is_read'] > 0], [$this->message($message)], $left);
            if ($id !== null) {
                $this->writer->fileConversation($id, $user, $labels[(int) $message['id_pm']][(int) $recipient['id_member']] ?? '');
                $written[] = $id;
            }
        }
        // An exchange everyone deleted is gone in SMF too.
        if (count($participants) >= 2 && in_array(true, $kept, true)) {
            $id = $this->writer->conversation(
                $head,
                self::text((string) $messages[0]['subject']),
                $participants,
                array_map($this->message(...), $messages),
                array_keys(array_filter($kept, static fn (bool $still): bool => !$still)),
            );
            if ($id !== null) {
                foreach ($folders as $user => $folder) {
                    $this->writer->fileConversation($id, $user, $folder);
                }
                $written[] = $id;
            }
        } elseif ($written !== []) {
            // Its blind copies alone: remembered, so an import that continues does not write them again.
            $this->map->set('conversation', $head, $written[0]);
        }
        return count($written);
    }

    /**
     * @param array<string, scalar|null> $row
     * @return array{user: int, username: string, at: int, message: string, ip: string}
     */
    private function message(array $row): array
    {
        $user = $this->user((int) $row['id_member_from']);
        $name = self::text((string) $row['from_name']);
        return [
            'user' => $user,
            'username' => $user > 0 ? $this->writer->usernameOf($user) : ($name !== '' ? $name : 'Guest'),
            'at' => (int) $row['msgtime'],
            'message' => $this->markdown((string) $row['body']),
            'ip' => '',
        ];
    }

    /**
     * Bans of members that keep them out (from the whole board, or from
     * signing in). Bans that only stopped posting, and bans of addresses,
     * e-mail addresses and host names, are left to the administrator.
     */
    private function bans(): int
    {
        if (!$this->hasTable('ban_groups') || !$this->hasTable('ban_items')) {
            return 0;
        }
        $rows = $this->source->select(
            "SELECT g.ban_time, g.expire_time, g.cannot_access, g.cannot_login, g.cannot_post, g.reason, i.id_member
            FROM {$this->table('ban_items')} i INNER JOIN {$this->table('ban_groups')} g ON g.id_ban_group = i.id_ban_group
            WHERE i.id_member > 0 ORDER BY i.id_ban",
        );
        $count = $this->atomically(function () use ($rows): int {
            $done = 0;
            foreach ($rows as $row) {
                $user = $this->user((int) $row['id_member']);
                $expires = (int) ($row['expire_time'] ?? 0);
                if ($user === 0 || ($expires > 0 && $expires <= time())) {
                    continue;
                }
                if ((int) $row['cannot_access'] === 1 || (int) $row['cannot_login'] === 1) {
                    $this->writer->ban($user, self::text((string) $row['reason']), (int) $row['ban_time'], $expires);
                    $done++;
                }
            }
            return $done;
        });
        $others = (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('ban_items')} WHERE id_member = 0 AND email_address = ''");
        if ($others > 0) {
            $this->report->note("{$others} of SMF's bans were of IP addresses or host names and were not carried over.");
        }
        return $count;
    }

    /** What moderators had changed about members' warning levels, with the notice they had sent. */
    private function warned(): int
    {
        if (!$this->hasTable('log_comments')) {
            return 0;
        }
        $warnings = function (): iterable {
            foreach ($this->batches('log_comments', 'id_comment', 0, "comment_type = 'warning' AND counter >= 0") as $rows) {
                $notices = $this->hasTable('log_member_notices') ? array_column($this->source->select(
                    "SELECT id_notice, subject, body FROM {$this->table('log_member_notices')} WHERE id_notice IN (?)",
                    [array_map(static fn (array $row): int => (int) $row['id_notice'], $rows)],
                ), null, 'id_notice') : [];
                yield array_map(function (array $row) use ($notices): array {
                    $notice = $notices[(int) $row['id_notice']] ?? null;
                    return [
                        'member' => (int) $row['id_recipient'], 'by' => (int) $row['id_member'], 'name' => self::text((string) $row['member_name']),
                        'reason' => $this->lines((string) $row['body']), 'at' => (int) $row['log_time'],
                        'message' => $notice === null ? '' : trim(self::text((string) $notice['subject']) . "\n\n" . $this->lines((string) $notice['body'])),
                        'note' => (int) $row['counter'] === 0 ? '' : $this->moderation->phrase('warnings.import_raised', ['software' => 'SMF', 'percent' => (int) $row['counter']]),
                    ];
                }, $rows);
            }
        };
        $notes = function (): iterable {
            foreach ($this->batches('log_comments', 'id_comment', 0, "comment_type = 'warning' AND counter < 0") as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) $row['id_recipient'], 'by' => (int) $row['id_member'], 'name' => self::text((string) $row['member_name']), 'at' => (int) $row['log_time'],
                    'body' => $this->moderation->phrase('warnings.import_lowered', ['software' => 'SMF', 'percent' => -(int) $row['counter'], 'reason' => $this->lines((string) $row['body'])]),
                ], $rows);
            }
        };
        $count = $this->warnings($warnings()) + $this->memberNotes($notes());
        return $count;
    }

    /**
     * Members a ban or their warning level kept from posting, or let post
     * only with approval. A level that sinks day by day ends that at some
     * time; one that does not, when a moderator says so.
     */
    private function held(): int
    {
        return $this->heldMembers((function (): iterable {
            foreach ($this->hasTable('ban_groups') && $this->hasTable('ban_items') ? $this->source->select(
                "SELECT i.id_member, g.expire_time, g.reason FROM {$this->table('ban_items')} i INNER JOIN {$this->table('ban_groups')} g ON g.id_ban_group = i.id_ban_group
                WHERE i.id_member > 0 AND g.cannot_post = 1 AND g.cannot_access = 0 AND g.cannot_login = 0 ORDER BY i.id_ban",
            ) : [] as $row) {
                yield ['member' => (int) $row['id_member'], 'ends' => (int) ($row['expire_time'] ?? 0), 'reason' => self::text((string) $row['reason'])];
            }
            // "1,20,1": in use, the most a moderator may add in a day, how much every level sinks in one.
            [$enabled, , $daily] = [...array_map(intval(...), explode(',', $this->settings['warning_settings'] ?? '')), 0, 0, 0];
            $from = min(array_filter([(int) ($this->settings['warning_moderate'] ?? 0), (int) ($this->settings['warning_mute'] ?? 0)]) ?: [101]);
            foreach ($enabled === 1 && $this->hasColumn('members', 'warning') ? $this->batches('members', 'id_member', 0, "warning >= {$from}") : [] as $rows) {
                foreach ($rows as $row) {
                    $days = $daily > 0 ? intdiv((int) $row['warning'] - $from, $daily) + 1 : 0;
                    yield [
                        'member' => (int) $row['id_member'], 'ends' => $days > 0 ? $this->writer->now() + $days * 86_400 : 0,
                        'reason' => $this->moderation->phrase('warnings.import_level', ['software' => 'SMF', 'percent' => (int) $row['warning']]),
                    ];
                }
            }
        })());
    }

    /** Reports no moderator had closed. */
    private function reported(): int
    {
        if (!$this->hasTable('log_reported') || !$this->hasTable('log_reported_comments')) {
            return 0;
        }
        $cases = function (): iterable {
            foreach ($this->batches('log_reported', 'id_report', 0, 'closed = 0 AND ignore_all = 0') as $rows) {
                $said = [];
                foreach ($this->source->select("SELECT * FROM {$this->table('log_reported_comments')} WHERE id_report IN (?) ORDER BY id_comment", [array_map(static fn (array $row): int => (int) $row['id_report'], $rows)]) as $row) {
                    $said[(int) $row['id_report']][] = [
                        'by' => (int) $row['id_member'], 'name' => self::text((string) $row['membername']), 'reason' => $this->lines((string) $row['comment']), 'at' => (int) $row['time_sent'],
                    ];
                }
                foreach ($rows as $row) {
                    $reports = $said[(int) $row['id_report']] ?? [['by' => 0, 'reason' => '', 'at' => (int) $row['time_started']]];
                    yield (int) $row['id_msg'] > 0
                        ? ['post' => (int) $row['id_msg'], 'was' => $this->markdown((string) $row['body']), 'reports' => $reports]
                        : ['member' => (int) $row['id_member'], 'reports' => $reports];
                }
            }
        };
        return $this->openReports($cases());
    }

    /** The groups members got into by their posts, whose names showed next to their posts. */
    private function titles(): int
    {
        $titles = [];
        foreach ($this->groups as $group) {
            if ((int) $group['min_posts'] >= 0) {
                $titles[(int) $group['min_posts']] = self::text((string) $group['group_name']);
            }
        }
        return $this->atomically(fn (): int => $this->moderation->titles($titles));
    }

    /** Names and mail addresses nobody could register with. */
    private function refused(): int
    {
        $addresses = $this->hasTable('ban_groups') && $this->hasTable('ban_items') ? $this->source->column(
            "SELECT i.email_address FROM {$this->table('ban_items')} i INNER JOIN {$this->table('ban_groups')} g ON g.id_ban_group = i.id_ban_group
            WHERE i.email_address <> '' AND (g.cannot_access = 1 OR g.cannot_register = 1) AND (g.expire_time IS NULL OR g.expire_time = 0 OR g.expire_time > ?) ORDER BY i.id_ban",
            [$this->writer->now()],
        ) : [];
        return $this->registrationRules(
            array_values(array_filter(array_map(self::text(...), explode("\n", $this->settings['reserveNames'] ?? '')), static fn (string $name): bool => $name !== '')),
            // SMF keeps "*" as the database's own wildcard.
            array_map(static fn (int|float|string|bool|null $address): string => str_replace('%', '*', self::text((string) $address)), $addresses),
        );
    }

    /** Text without its BBCode, in its lines. */
    private function lines(string $stored): string
    {
        return trim((string) preg_replace('/[ \t]*\n[ \t]*/', "\n", $this->tree($stored)->text()));
    }

    private function watches(): int
    {
        if (!$this->hasTable('log_notify')) {
            return 0;
        }
        $defaults = $this->alertPreferences([0])[0] ?? [];
        $count = 0;
        foreach ([['topic', 'id_topic', 'id_topic > 0'], ['board', 'id_board', 'id_topic = 0 AND id_board > 0']] as [$kind, $column, $condition]) {
            foreach ($this->pairs('log_notify', 'id_member', $column, "id_member, {$column}", 1000, $condition) as $rows) {
                $preferences = $this->alertPreferences(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['id_member'], $rows))));
                $count += $this->atomically(function () use ($rows, $kind, $column, $preferences, $defaults): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $member = (int) $row['id_member'];
                        $user = $this->user($member);
                        $target = $this->map->get($kind === 'topic' ? 'thread' : 'forum', (int) $row[$column]);
                        if ($user === 0 || $target === null) {
                            continue;
                        }
                        $email = $this->emails(($preferences[$member] ?? []) + $defaults, $kind, (int) $row[$column]);
                        if ($kind === 'topic') {
                            $this->writer->watchThread($user, $target, $email);
                        } else {
                            $this->writer->watchNode($user, $target, $email);
                        }
                        $done++;
                    }
                    return $done;
                });
            }
        }
        return $count;
    }

    /**
     * SMF 2.1's notification settings of some members (0 holds the board's defaults).
     *
     * @param list<int> $members
     * @return array<int, array<string, int>>
     */
    private function alertPreferences(array $members): array
    {
        if ($this->v20 || !$this->hasTable('user_alerts_prefs')) {
            return [];
        }
        $preferences = [];
        foreach ($this->source->select("SELECT id_member, alert_pref, alert_value FROM {$this->table('user_alerts_prefs')} WHERE id_member IN (?)", [$members]) as $row) {
            $preferences[(int) $row['id_member']][(string) $row['alert_pref']] = (int) $row['alert_value'];
        }
        return $preferences;
    }

    /**
     * Whether SMF e-mailed the member about what they watch: SMF 2.0 always
     * did; 2.1 when the setting for this topic or board, else for all of them,
     * includes e-mail (2), unless the member wanted no notifications at all.
     *
     * @param array<string, int> $preferences the member's, over the board's defaults
     */
    private function emails(array $preferences, string $kind, int $id): bool
    {
        if ($this->v20) {
            return true;
        }
        $setting = !empty($preferences["{$kind}_notify_{$id}"]) ? $preferences["{$kind}_notify_{$id}"] : ($preferences["{$kind}_notify"] ?? 0);
        return ($setting & 2) === 2 && ($preferences['msg_notify_pref'] ?? 1) > 0;
    }

    /** Likes of posts (SMF 2.1). */
    /** Boards members chose not to see in their lists of posts, where the forum let them. */
    private function ignoredBoards(): int
    {
        if (($this->settings['allow_ignore_boards'] ?? '') !== '1' || !$this->hasColumn('members', 'ignore_boards')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('members', 'id_member', 0, "ignore_boards <> ''") as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['id_member']);
                    foreach ($user > 0 ? self::ids((string) $row['ignore_boards']) : [] as $board) {
                        $node = $this->map->get('forum', $board);
                        if ($node !== null) {
                            $this->writer->ignoreNode($user, $node);
                            $done++;
                        }
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function likes(): int
    {
        $like = $this->hasTable('user_likes') ? $this->writer->likeReaction() : null;
        if ($like === null) {
            return 0;
        }
        $count = 0;
        foreach ($this->pairs('user_likes', 'content_id', 'id_member', 'content_id, id_member, like_time', 500, "content_type = 'msg'") as $rows) {
            $posts = $this->map->many('post', array_map(static fn (array $row): int => (int) $row['content_id'], $rows));
            $count += $this->atomically(function () use ($rows, $posts, $like): int {
                $done = 0;
                foreach ($rows as $row) {
                    $post = $posts[(int) $row['content_id']] ?? null;
                    $user = $this->user((int) $row['id_member']);
                    if ($post !== null && $user > 0 && $this->writer->reaction($post, $user, $like, (int) $row['like_time'])) {
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** The board's id of an SMF member, or 0 for guests and members not imported. */
    private function user(int $oldId): int
    {
        return $oldId > 0 ? ($this->map->get('user', $oldId) ?? 0) : 0;
    }

    /**
     * SMF's stored BBCode as the board's Markdown: quotes linked to the posts
     * they quote, [member] as a mention, attachments placed in the text as
     * the board's.
     *
     * @param (Closure(array<string, string>, string): ?int)|null $attachment
     */
    private function markdown(string $stored, bool $smileys = true, ?Closure $attachment = null): string
    {
        if (trim($stored) === '') {
            return '';
        }
        return new MarkdownWriter(
            fn (int $post): ?int => $this->map->get('post', $post),
            $attachment,
            $smileys ? $this->smileys : [],
            function (string $member, string $name): ?string {
                $user = ctype_digit($member) ? $this->user((int) $member) : 0;
                return $user > 0 ? $this->writer->usernameOf($user) : null;
            },
            $this->smilies,
        )->write($this->tree($stored));
    }

    /** The words of stored BBCode without any formatting (poll questions and choices). */
    private function plain(string $stored): string
    {
        return trim(preg_replace('/\s+/u', ' ', $this->tree($stored)->text()) ?? '');
    }

    private function tree(string $stored): MarkupNode
    {
        // SMF keeps runs of spaces as "&nbsp; ": spaces to the reader.
        return new BbCodeParser(self::TAGS)->parse(BbCodeParser::fromStoredHtml(str_replace('&nbsp;', ' ', $stored)));
    }

    /** The names of categories and boards and what describes them, where SMF allows HTML and BBCode: the words. */
    private function words(string $stored): string
    {
        $text = strip_tags(preg_replace('~<br\s*/?>~i', ' ', $stored) ?? $stored);
        return trim(preg_replace('/\s+/u', ' ', new BbCodeParser(self::TAGS)->parse(self::decode($text))->text()) ?? '');
    }

    /** A name or other short text SMF keeps HTML-escaped. */
    private static function text(string $stored): string
    {
        return trim(self::decode($stored));
    }

    /**
     * Group numbers as SMF lists them ("-1,0,4").
     *
     * @return list<int>
     */
    private static function ids(string $list): array
    {
        return array_values(array_map(intval(...), array_filter(array_map(trim(...), explode(',', $list)), static fn (string $id): bool => preg_match('/^-?\d{1,9}$/', $id) === 1)));
    }
}
