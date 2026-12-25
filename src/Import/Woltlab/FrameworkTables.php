<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

use Closure;
use Generator;
use Override;

/**
 * Members, groups and settings since version 3 of Burning Board, which
 * stands on the WoltLab Community Framework: WoltLab Suite Core today.
 */
abstract class FrameworkTables extends WoltlabTables
{
    /** What moderators do in all forums; whoever may do only some of it is none here. */
    protected const array MODERATES = ['canEditPost', 'canDeletePost', 'canDeleteThread', 'canCloseThread', 'canPinThread', 'canMoveThread', 'canEnablePost', 'canEnableThread', 'canReadDeletedPost', 'canReadDeletedThread'];

    /** @var array<string, string>|null */
    private ?array $settings = null;
    /** @var array<string, int>|null what members say of themselves and choose, by name */
    private ?array $options = null;
    /** @var array<int, WoltlabGroup>|null */
    private ?array $groups = null;
    /** @var array<int, array<string, string>> group => option => value */
    private array $given = [];
    /** @var array<int, string>|null language => its code */
    private ?array $languages = null;

    /** The tables with groups, and with who is in them. */
    abstract protected function groupTable(): string;
    abstract protected function membershipTable(): string;

    /** The option that lets a group see profiles. */
    abstract protected function profileOption(): string;

    /**
     * @param array<string, scalar|null> $row of a member
     */
    abstract protected function password(array $row): string;

    /**
     * Where the avatars of some members may lie.
     *
     * @param list<array<string, scalar|null>> $rows of the members
     * @return array<int, list<string>>
     */
    abstract protected function pictures(array $rows): array;

    /**
     * @param array<string, scalar|null> $row of a member
     */
    abstract protected function signature(array $row): WoltlabText;

    /**
     * Who may do what with a member: see their profile, write on it, see them online, write to them.
     *
     * @param Closure(string): ?string $chose what they had chosen, by the name of the option; null for one there is not
     * @return array{int, int, bool, bool} see WoltlabMember
     */
    abstract protected function privacy(Closure $chose): array;

    /** @return 'everyone'|'members'|'staff' who sees what members enter */
    abstract protected function audience(int $visible): string;

    protected function setting(string $name): string
    {
        $this->settings ??= self::byName($this->core->select("SELECT optionName, optionValue FROM {$this->core->name('option')}"), 'optionName', 'optionValue');
        return $this->settings[$name] ?? '';
    }

    /** The version of one of the packages the forum is made of; '' when it is not installed. */
    protected function version(string $package): string
    {
        return $this->core->has('package') ? (string) $this->core->scalar("SELECT packageVersion FROM {$this->core->name('package')} WHERE package = ? ORDER BY packageID", [$package]) : '';
    }

    /**
     * Names the forum keeps as phrases ("wbb.board.board12"), in its own language, or in another where it has none.
     *
     * @param list<int|float|string|bool|null> $names
     * @return array<string, string> by those of $names that are one
     */
    protected function phrases(array $names): array
    {
        $names = array_values(array_unique(array_filter(array_map(strval(...), $names), static fn (string $name): bool => preg_match('/^(?:wcf|wbb)(?:\.[\w-]+)+$/', $name) === 1)));
        $texts = [];
        foreach (array_chunk($this->core->has('language_item') ? $names : [], 500) as $some) {
            foreach ($this->core->select(
                "SELECT i.* FROM {$this->core->name('language_item')} i INNER JOIN {$this->core->name('language')} l ON l.languageID = i.languageID WHERE i.languageItem IN (?) ORDER BY l.isDefault, i.languageID DESC",
                [$some],
            ) as $row) {
                // As the administrators had changed it, if they had.
                $text = trim((int) ($row['languageUseCustomValue'] ?? 0) === 1 ? (string) $row['languageCustomItemValue'] : (string) $row['languageItemValue']);
                $texts[(string) $row['languageItem']] = $text !== '' ? $text : $texts[(string) $row['languageItem']] ?? '';
            }
        }
        return array_filter($texts, static fn (string $text): bool => $text !== '');
    }

    #[Override]
    public function groups(): array
    {
        if ($this->groups !== null) {
            return $this->groups;
        }
        $rows = $this->core->select("SELECT * FROM {$this->core->name($this->groupTable())} ORDER BY groupID");
        $names = [
            ...array_map(static fn (WoltlabRight $right): string => $right->option(), WoltlabRight::cases()),
            ...array_map(static fn (string $right): string => "mod.board.{$right}", self::MODERATES),
            'mod.board.isSuperMod', 'admin.general.canUseAcp', 'admin.user.accessibleGroups', $this->profileOption(),
        ];
        foreach ($this->core->select(
            "SELECT v.groupID, o.optionName, v.optionValue FROM {$this->core->name("{$this->groupTable()}_option_value")} v INNER JOIN {$this->core->name("{$this->groupTable()}_option")} o ON o.optionID = v.optionID WHERE o.optionName IN (?)",
            [$names],
        ) as $row) {
            $this->given[(int) $row['groupID']][(string) $row['optionName']] = (string) $row['optionValue'];
        }
        $phrases = $this->phrases([...array_column($rows, 'groupName'), ...array_column($rows, 'groupDescription')]);
        $all = array_map(static fn (array $row): int => (int) $row['groupID'], array_filter($rows, static fn (array $row): bool => (int) $row['groupType'] !== WoltlabGroup::OWNERS));
        $groups = [];
        foreach ($rows as $row) {
            $id = (int) $row['groupID'];
            // Whoever is in one for everybody is no part of the team by that.
            $isTeams = !in_array((int) $row['groupType'], [WoltlabGroup::EVERYBODY, WoltlabGroup::GUESTS, WoltlabGroup::REGISTERED], true);
            $has = fn (string $option): bool => $isTeams && ($this->given[$id][$option] ?? '') === '1';
            $moderates = array_map(static fn (string $right): bool => $has("mod.board.{$right}"), self::MODERATES);
            // Whoever may put themselves, or anybody, into every group there is may do everything; so WoltLab sees it, too.
            $reaches = array_diff($all, array_map(intval(...), explode(',', $this->given[$id]['admin.user.accessibleGroups'] ?? ''))) === [];
            $rights = [];
            foreach (WoltlabRight::cases() as $right) {
                if (isset($this->given[$id][$right->option()])) {
                    $rights[$right->value] = (int) $this->given[$id][$right->option()];
                }
            }
            $title = (string) $row['groupName'];
            $about = (string) ($row['groupDescription'] ?? '');
            $groups[$id] = new WoltlabGroup(
                id: $id,
                kind: (int) $row['groupType'],
                title: self::line($phrases[$title] ?? $title),
                description: isset($phrases[$about]) || preg_match('/^wcf\.[\w.]+$/', $about) !== 1 ? $phrases[$about] ?? $about : '',
                color: (string) ($row['userOnlineMarking'] ?? ''),
                rights: $rights,
                administrates: (int) $row['groupType'] === WoltlabGroup::OWNERS || ($reaches && $has('admin.general.canUseAcp')),
                moderates: $has('mod.board.isSuperMod') || !in_array(false, $moderates, true),
                hasPowers: ($has('admin.general.canUseAcp') && !$reaches) || (in_array(true, $moderates, true) && in_array(false, $moderates, true) && !$has('mod.board.isSuperMod')),
            );
        }
        return $this->groups = $groups;
    }

    #[Override]
    public function profilesAreSeen(): array
    {
        $groups = $this->groups();
        $option = $this->profileOption();
        $isKnown = array_any($this->given, static fn (array $options): bool => isset($options[$option]));
        $sees = function (int $kind) use ($groups, $option, $isKnown): bool {
            $values = array_map(fn (WoltlabGroup $group): string => $this->given[$group->id][$option] ?? '0', array_filter($groups, static fn (WoltlabGroup $group): bool => in_array($group->kind, [WoltlabGroup::EVERYBODY, $kind], true)));
            return !$isKnown || (in_array('1', $values, true) && !in_array('-1', $values, true));
        };
        return [$sees(WoltlabGroup::GUESTS), $sees(WoltlabGroup::REGISTERED)];
    }

    #[Override]
    public function codes(): array
    {
        return $this->core->has('bbcode') && $this->core->hasColumn('bbcode', 'bbcodeTag') ? array_map(static fn (array $row): string => strtolower((string) $row['bbcodeTag']), $this->core->select("SELECT bbcodeTag FROM {$this->core->name('bbcode')}")) : [];
    }

    #[Override]
    public function smilies(): array
    {
        $rows = $this->core->has('smiley') ? $this->core->select("SELECT * FROM {$this->core->name('smiley')} ORDER BY showOrder, smileyID") : [];
        $phrases = $this->phrases(array_column($rows, 'smileyTitle'));
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['smileyID'],
            'codes' => self::filled([(string) $row['smileyCode'], ...self::lines($row['aliases'] ?? '')]),
            'picture' => (string) $row['smileyPath'],
            'name' => self::line($phrases[(string) $row['smileyTitle']] ?? $row['smileyTitle']),
        ], $rows);
    }

    /**
     * What members say of themselves and choose has a column each, named by the option's number.
     *
     * @return array<string, int>
     */
    private function options(): array
    {
        return $this->options ??= array_map(intval(...), self::byName($this->core->select("SELECT optionName, optionID FROM {$this->core->name('user_option')} ORDER BY optionID"), 'optionName', 'optionID'));
    }

    protected function language(int $id): string
    {
        $this->languages ??= self::byNumber($this->core->select("SELECT languageID, languageCode FROM {$this->core->name('language')} ORDER BY isDefault"), 'languageID', 'languageCode');
        // Whoever never chose has the forum's own, which is the last.
        return $this->languages[$id] ?? (string) end($this->languages);
    }

    #[Override]
    public function members(int $after): Generator
    {
        $options = $this->options();
        // One the administrators had switched off showed nothing.
        $isOn = array_fill_keys(array_map(static fn (WoltlabField $field): string => $field->name, $this->fields()), true);
        $shown = (int) $this->setting('profile_show_old_username') * 86400;
        foreach ($this->core->batches('user', 'userID', $after, "username <> ''", [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['userID'], $rows);
            $said = array_column($this->core->select("SELECT * FROM {$this->core->name('user_option_value')} WHERE userID IN (?)", [$ids]), null, 'userID');
            $groups = array_fill_keys($ids, []);
            foreach ($this->core->select("SELECT userID, groupID FROM {$this->core->name($this->membershipTable())} WHERE userID IN (?) ORDER BY groupID", [$ids]) as $row) {
                $groups[(int) $row['userID']][] = (int) $row['groupID'];
            }
            $pictures = $this->pictures(array_values(array_filter($rows, fn (array $row): bool => !$this->isTaken($row, 'disableAvatar'))));
            yield array_map(function (array $row) use ($options, $isOn, $shown, $said, $groups, $pictures): WoltlabMember {
                $id = (int) $row['userID'];
                $chose = static function (string $name) use ($options, $said, $id): ?string {
                    $value = isset($options[$name]) ? $said[$id]["userOption{$options[$name]}"] ?? null : null;
                    return $value === null ? null : trim((string) $value);
                };
                $says = static fn (string $name): string => isset($isOn[$name]) ? (string) $chose($name) : '';
                [$showsProfile, $takesComments, $showsOnline, $takesMessages] = $this->privacy($chose);
                $changed = (int) ($row['lastUsernameChange'] ?? 0);
                $former = trim((string) ($row['oldUsername'] ?? ''));
                return new WoltlabMember(
                    id: $id,
                    name: (string) $row['username'],
                    email: (string) $row['email'],
                    password: $this->password($row),
                    groups: $groups[$id],
                    registeredAt: (int) $row['registrationDate'],
                    lastSeenAt: (int) $row['lastActivityTime'],
                    state: $this->activation($row),
                    language: $this->language((int) $row['languageID']),
                    title: self::line($row['userTitle']),
                    pictures: $pictures[$id] ?? [],
                    signature: $this->isTaken($row, 'disableSignature') ? null : $this->signature($row),
                    about: $this->guessed($says('aboutMe')),
                    location: self::line($says('location')),
                    website: $says('homepage'),
                    timezone: (string) $chose('timezone'),
                    birthday: self::birthday($says('birthday'), $chose('birthdayShowYear') !== '0'),
                    // The forum showed it for some time only.
                    formerName: $former !== '' && $changed > 0 && $changed + $shown > $this->now ? [$former, $changed] : null,
                    showsProfile: $showsProfile,
                    takesComments: $takesComments,
                    showsOnline: $showsOnline,
                    takesMessages: $takesMessages,
                );
            }, $rows);
        }
    }

    /**
     * Whether the team had taken something from a member, as it still would be.
     *
     * @param array<string, scalar|null> $row
     */
    private function isTaken(array $row, string $what): bool
    {
        $ends = (int) ($row["{$what}Expires"] ?? 0);
        return (int) ($row[$what] ?? 0) === 1 && ($ends === 0 || $ends > $this->now);
    }

    /**
     * @param array<string, scalar|null> $row
     * @return 'valid'|'email_pending'|'moderated'
     */
    private function activation(array $row): string
    {
        if ((int) $row['activationCode'] === 0) {
            return 'valid';
        }
        // Since version 5.3 the address has a code of its own; before, a setting said whether members did it themselves (1) or administrators (2).
        $isUnconfirmed = array_key_exists('emailConfirmed', $row) ? $row['emailConfirmed'] !== null : ((int) $this->setting('register_activation_method') & 1) === 1;
        return $isUnconfirmed ? 'email_pending' : 'moderated';
    }

    /**
     * "1990-07-14"
     *
     * @return array{int, int, int}|null
     */
    protected static function birthday(string $date, bool $showsYear): ?array
    {
        return preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $date, $m) === 1 && (int) $m[2] > 0 && (int) $m[3] > 0 ? [(int) $m[3], (int) $m[2], $showsYear ? (int) $m[1] : 0] : null;
    }

    #[Override]
    public function memberships(): Generator
    {
        [$member, $groups] = [0, []];
        foreach ($this->core->pairs($this->membershipTable(), 'userID', 'groupID', 'userID, groupID', 5000) as $rows) {
            foreach ($rows as $row) {
                if ((int) $row['userID'] !== $member) {
                    if ($groups !== []) {
                        yield [$member, $groups];
                    }
                    [$member, $groups] = [(int) $row['userID'], []];
                }
                $groups[] = (int) $row['groupID'];
            }
        }
        if ($groups !== []) {
            yield [$member, $groups];
        }
    }

    #[Override]
    public function fields(): array
    {
        $rows = array_values(array_filter(
            $this->core->select("SELECT * FROM {$this->core->name('user_option')} WHERE categoryName IN (SELECT categoryName FROM {$this->core->name('user_option_category')} WHERE parentCategoryName = 'profile') ORDER BY categoryName, showOrder, optionID"),
            static fn (array $row): bool => (int) ($row['isDisabled'] ?? $row['disabled'] ?? 0) === 0,
        ));
        $choices = [];
        foreach ($rows as $row) {
            foreach (self::lines($row['selectOptions']) as $line) {
                [$key, $text] = [...explode(':', $line, 2), $line];
                $choices[(int) $row['optionID']][trim($key)] = trim($text);
            }
        }
        $names = array_map(static fn (array $row): string => "wcf.user.option.{$row['optionName']}", $rows);
        $phrases = $this->phrases([...$names, ...array_map(static fn (string $name): string => "{$name}.description", $names), ...array_merge(...array_map(array_values(...), array_values($choices)))]);
        return array_map(fn (array $row, string $name): WoltlabField => new WoltlabField(
            id: (int) $row['optionID'],
            name: preg_match('/^option\d+$/', (string) $row['optionName']) === 1 ? '' : (string) $row['optionName'],
            title: self::line($phrases[$name] ?? ucfirst((string) $row['optionName'])),
            description: self::line($phrases["{$name}.description"] ?? ''),
            type: (string) $row['optionType'],
            choices: array_map(static fn (string $text): string => self::line($phrases[$text] ?? $text), $choices[(int) $row['optionID']] ?? []),
            audience: $this->audience((int) $row['visible']),
            isRequired: (int) $row['required'] === 1,
            address: (string) ($row['labeledUrl'] ?? ''),
        ), $rows, $names);
    }

    #[Override]
    public function answers(array $fields): Generator
    {
        $columns = implode(', ', array_map(static fn (int $field): string => "userOption{$field}", $fields));
        foreach ($fields === [] ? [] : $this->core->batches('user_option_value', 'userID', 0, columns: "userID, {$columns}") as $rows) {
            $batch = [];
            foreach ($rows as $row) {
                foreach ($fields as $field) {
                    $value = trim((string) $row["userOption{$field}"]);
                    if ($value !== '') {
                        $batch[] = ['member' => (int) $row['userID'], 'field' => $field, 'value' => $value];
                    }
                }
            }
            yield $batch;
        }
    }

    #[Override]
    public function notes(): iterable
    {
        $option = $this->options()['adminComment'] ?? null;
        foreach ($option === null ? [] : $this->answers([$option]) as $batch) {
            yield array_map(static fn (array $answer): array => ['member' => $answer['member'], 'text' => $answer['value']], $batch);
        }
    }

    /**
     * What some members had chosen of a kind, but for those who left it as it is.
     *
     * @param list<int> $members
     * @return array<int, int>
     */
    protected function chosen(string $option, array $members): array
    {
        $number = $this->options()[$option] ?? null;
        return $number === null || $members === [] ? [] : array_filter(array_map(intval(...), self::byNumber($this->core->select("SELECT userID, userOption{$number} AS chosen FROM {$this->core->name('user_option_value')} WHERE userID IN (?)", [$members]), 'userID', 'chosen')));
    }

    #[Override]
    public function bans(): Generator
    {
        foreach ($this->core->batches('user', 'userID', 0, 'banned = 1') as $rows) {
            // It says until when, but not since when.
            yield array_map(static fn (array $row): array => ['member' => (int) $row['userID'], 'reason' => self::line($row['banReason']), 'at' => (int) $row['lastActivityTime'] ?: (int) $row['registrationDate'], 'ends' => (int) ($row['banExpires'] ?? 0)], $rows);
        }
    }

    #[Override]
    public function refused(): array
    {
        return [self::lines($this->setting('register_forbidden_usernames')), self::lines($this->setting('register_forbidden_emails'))];
    }

    /**
     * @param array<string, scalar|null> $row of a thread or post
     * @return 'visible'|'moderated'|'deleted'
     */
    protected static function state(array $row): string
    {
        return (int) $row['isDeleted'] === 1 ? 'deleted' : ((int) $row['isDisabled'] === 1 ? 'moderated' : 'visible');
    }

    #[Override]
    public function redirects(): Generator
    {
        foreach ($this->forum->batches('thread', 'threadID', 0, 'movedThreadID > 0', columns: 'threadID, movedThreadID') as $rows) {
            foreach ($rows as $row) {
                yield [(int) $row['threadID'], (int) $row['movedThreadID']];
            }
        }
    }

    #[Override]
    public function done(): string
    {
        $phrases = $this->phrases(['wbb.board.filterByStatus.done', 'wbb.thread.done']);
        return self::line($phrases['wbb.board.filterByStatus.done'] ?? $phrases['wbb.thread.done'] ?? '');
    }

    #[Override]
    public function doneIn(): array
    {
        // Since version 3.1.
        return $this->forum->hasColumn('thread', 'isDone') ? $this->forum->ints("SELECT DISTINCT boardID FROM {$this->forum->name('thread')} WHERE isDone = 1 ORDER BY boardID") : [];
    }

    /**
     * Tags of threads.
     *
     * @param string $which tells them from those of other things
     * @return Generator<int, list<array{thread: int, tag: int, user: int, at: int}>>
     */
    protected function tagsIn(string $which): Generator
    {
        foreach ($this->core->pairs('tag_to_object', 'objectID', 'tagID', 'objectID, tagID', condition: $which) as $rows) {
            $threads = array_column($this->forum->select("SELECT threadID, userID, time FROM {$this->forum->name('thread')} WHERE threadID IN (?)", [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['objectID'], $rows)))]), null, 'threadID');
            yield array_map(static fn (array $row): array => [
                'thread' => (int) $row['objectID'], 'tag' => (int) $row['tagID'],
                'user' => (int) ($threads[(int) $row['objectID']]['userID'] ?? 0), 'at' => (int) ($threads[(int) $row['objectID']]['time'] ?? 0),
            ], $rows);
        }
    }

    #[Override]
    public function tagNames(): array
    {
        return $this->core->has('tag') && $this->core->has('tag_to_object') ? self::byNumber($this->core->select("SELECT tagID, name FROM {$this->core->name('tag')}"), 'tagID', 'name') : [];
    }

    /**
     * What some threads are called.
     *
     * @param list<array<string, scalar|null>> $rows of posts in them
     * @return array<int, string>
     */
    protected function topics(array $rows): array
    {
        return self::byNumber($this->forum->select("SELECT threadID, topic FROM {$this->forum->name('thread')} WHERE threadID IN (?)", [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['threadID'], $rows)))]), 'threadID', 'topic');
    }

    /**
     * Polls in posts.
     *
     * @param bool $first those in the first post of a thread, or all others
     * @param string $which tells them from polls elsewhere
     * @param array{string, string, string} $names what the version calls the number of the post, that of an answer, and its text
     * @param Closure(array<string, scalar|null>, int, array<int, string>, list<array{int, int}>): WoltlabPoll $made of a poll's row, its thread, answers and votes
     * @return Generator<int, list<WoltlabPoll>>
     */
    protected function pollsIn(bool $first, string $which, array $names, Closure $made): Generator
    {
        [$post, $number, $text] = $names;
        foreach ($this->core->has('poll') ? $this->core->batches('poll', 'pollID', 0, $which, size: 200) : [] as $rows) {
            $threads = self::byNumber($this->forum->select("SELECT postID, threadID FROM {$this->forum->name('post')} WHERE postID IN (?)", [array_map(static fn (array $row): int => (int) $row[$post], $rows)]), 'postID', 'threadID');
            $begins = $threads === [] ? [] : self::byNumber($this->forum->select("SELECT threadID, MIN(postID) AS firstPost FROM {$this->forum->name('post')} WHERE threadID IN (?) GROUP BY threadID", [array_values(array_unique(array_map(intval(...), $threads)))]), 'firstPost', 'threadID');
            $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($threads[(int) $row[$post]]) && isset($begins[(int) $row[$post]]) === $first));
            $ids = array_map(static fn (array $row): int => (int) $row['pollID'], $rows) ?: [0];
            [$options, $votes] = [[], []];
            foreach ($this->core->select("SELECT pollID, {$number} AS number, {$text} AS answer FROM {$this->core->name('poll_option')} WHERE pollID IN (?) ORDER BY showOrder, {$number}", [$ids]) as $row) {
                $options[(int) $row['pollID']][(int) $row['number']] = (string) $row['answer'];
            }
            // Before version 4 guests could vote, too.
            foreach ($this->core->select("SELECT pollID, {$number} AS number, userID FROM {$this->core->name('poll_option_vote')} WHERE pollID IN (?) AND userID > 0 ORDER BY {$number}, userID", [$ids]) as $row) {
                $votes[(int) $row['pollID']][] = [(int) $row['userID'], (int) $row['number']];
            }
            yield array_map(static fn (array $row): WoltlabPoll => $made($row, (int) $threads[(int) $row[$post]], $options[(int) $row['pollID']] ?? [], $votes[(int) $row['pollID']] ?? []), $rows);
        }
    }
}
