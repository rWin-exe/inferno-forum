<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\BoardStats;
use Inferno\Forum\ExpertService;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PostRepository;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\ThreadRepository;
use Inferno\Group\GroupDirectory;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Member\OnlineService;
use Inferno\Member\StaffDirectory;
use Inferno\Moderation\CaseFile;
use Inferno\Moderation\MemberNotes;
use Inferno\Permission\Permission;
use Inferno\Profile\FollowService;
use Inferno\Profile\ProfileFieldService;
use Inferno\Profile\ProfilePostService;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\Trophy\TrophyService;
use Inferno\User\GroupMention;
use Inferno\User\GroupMentions;
use Inferno\User\IgnoreService;
use Inferno\User\TitleLadder;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\User\UserSummary;
use Inferno\User\UsernameHistory;
use Inferno\User\UsernamePolicy;
use SortDirection;

final class MemberController extends Controller
{
    private const int PER_PAGE = 30;
    private const array SORTS = [
        'messages' => ['u.message_count', SortDirection::Descending],
        'reactions' => ['u.reaction_score', SortDirection::Descending],
        'joined' => ['u.created_at', SortDirection::Descending],
        'name' => ['u.username_key', SortDirection::Ascending],
    ];

    /** Pages that need no exact number of members. */
    private const int CACHED_TOTAL_PAGES = 5;

    public function __construct(
        private readonly UserRepository $users,
        private readonly UsernamePolicy $usernames,
        private readonly NodeRepository $nodes,
        private readonly ThreadRepository $threads,
        private readonly PostRepository $posts,
        private readonly ForumPolicy $policy,
        private readonly ReadTracker $reads,
        private readonly OnlineService $online,
        private readonly BoardStats $stats,
        private readonly Connection $db,
        private readonly IgnoreService $ignores,
        private readonly TrophyService $trophies,
        private readonly UsernameHistory $names,
        private readonly CaseFile $caseFile,
        private readonly MemberNotes $notes,
        private readonly FollowService $follows,
        private readonly ExpertService $experts,
        private readonly ProfilePostService $profilePosts,
        private readonly ProfileFieldService $fields,
        private readonly StaffDirectory $staff,
        private readonly GroupMentions $groupMentions,
        private readonly GroupDirectory $groups,
        private readonly ContentTranslations $translations,
    ) {
    }

    #[Get('/members', name: 'members')]
    #[CacheForGuests]
    public function index(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ViewMemberList);
        $sort = array_key_exists($request->string('sort'), self::SORTS) ? $request->string('sort') : 'messages';
        [$column, $direction] = self::SORTS[$sort];
        $page = $request->page();
        // Members of one group: of groups members see or can mention, and of the team, whose members are public anyway.
        $group = $request->string('group') !== '' ? $this->groups->find($request->int('group')) : null;
        if ($request->string('group') !== '' && ($group === null || !$this->groups->canListMembers($visitor, $group))) {
            $this->notFound();
        }
        $query = $this->db->table('users', 'u')
            ->select('u.id', 'u.username', 'u.avatar_version', 'u.custom_title', 'u.created_at', 'u.message_count', 'u.reaction_score', 'g.style', TitleLadder::SQL . ' AS user_title')
            ->leftJoin('user_groups g', 'g.id = u.primary_group_id')
            ->where('u.state', UserState::Valid->value);
        if ($group !== null) {
            $query->whereRaw(
                'u.primary_group_id = ? OR EXISTS (SELECT 1 FROM user_group_members m WHERE m.user_id = u.id AND m.group_id = ?)',
                [$group->id, $group->id],
            );
        }
        // Names that start with what was typed, compared the way usernames are kept unique.
        $search = mb_substr(trim($request->string('q')), 0, 50);
        $searchKey = $this->usernames->key($search);
        if ($searchKey !== '') {
            $query->whereRaw("u.username_key LIKE ? ESCAPE '!'", [self::likePrefix($searchKey)]);
        }
        // The cached board total (at most a few minutes old) is plenty for the first pages;
        // later ones may be counted from the end, which takes the exact number.
        $total = $group === null && $searchKey === '' && $page <= self::CACHED_TOTAL_PAGES ? $this->stats->get()['members'] : $query->count();
        $rows = $query
            ->orderBy($column, $direction)
            ->orderBy('u.id', $direction)
            ->page($page, self::PER_PAGE, $total, 'u.id');

        return $this->render('members/index', [
            'members' => $rows,
            'search' => $searchKey !== '' ? $search : '',
            'group' => $group,
            'groupsPage' => $this->groups->anyPublic(),
            'sort' => $sort,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'total' => $total,
        ]);
    }

    #[Get('/members/{id:int}[/{slug:slug}]', name: 'member')]
    #[CacheForGuests]
    public function show(Request $request, Visitor $visitor, int $id, ?string $slug = null): Response
    {
        $visitor->authorize(Permission::ViewProfiles);
        $member = $this->users->find($id);
        if ($member === null || ($member->state !== UserState::Valid && !$visitor->can(Permission::AdminMembers))) {
            $this->notFound();
        }
        $canonical = Str::slug($member->username);
        if ($slug !== $canonical && $canonical !== '') {
            return $this->redirect($this->url('member', ['id' => $member->id, 'slug' => $canonical], ['tab' => Value::nonEmptyString($request->query['tab'] ?? null), 'page' => Value::nonEmptyString($request->query['page'] ?? null)]), 301);
        }

        $readable = $this->readableNodes($visitor);
        $tab = in_array($request->string('tab'), ['profile-posts', 'threads', 'trophies', 'about'], true) ? $request->string('tab') : 'activity';
        $page = $tab === 'profile-posts' ? $request->page() : 1;
        $profilePostCount = $tab === 'profile-posts' ? $this->profilePosts->countForProfile($visitor, $member->id) : 0;

        return $this->render('members/profile', [
            'member' => $member,
            'tab' => $tab,
            'activity' => $tab === 'activity' ? $this->posts->latestInNodes($readable, 15, 0, $member->id) : [],
            'threads' => $tab === 'threads' ? $this->threads->byUser($member->id, $readable, 25, $visitor->id, $this->reads->cutoff($visitor->user)) : [],
            'trophies' => $tab === 'trophies' ? $this->trophies->forUser($member->id) : [],
            'isOnline' => $member->showOnline && $member->lastActivityAt >= $this->online->since(),
            'nodeTitles' => array_map(static fn (Node $n): string => $n->title, $this->nodes->tree()->all()),
            'groups' => $tab === 'about' ? $this->groups->onProfile($visitor, $member) : [],
            'formerNames' => UsernameHistory::visibleTo($visitor, $member->id) ? $this->names->forUser($member->id) : [],
            'canIgnore' => !$visitor->isGuest && $visitor->id !== $member->id && !$member->isStaff,
            'caseFileNotes' => $this->caseFile->canOpen($visitor, $member) ? $this->notes->count($member->id) : null,
            'isIgnoring' => $this->ignores->isIgnoring($visitor->id, $member->id),
            'canFollow' => !$visitor->isGuest && $visitor->id !== $member->id && $member->state === UserState::Valid,
            'canReport' => !$visitor->isGuest && $visitor->id !== $member->id && $member->state === UserState::Valid && $visitor->can(Permission::Report),
            'isFollowing' => $this->follows->isFollowing($visitor->id, $member->id),
            'followerCount' => $this->follows->followerCount($member->id),
            'expertForums' => $this->experts->forumsOf($visitor, $member->id),
            'profilePosts' => $tab === 'profile-posts' ? $this->profilePosts->forProfile($visitor, $member->id, $page) : [],
            'profilePostPage' => $page,
            'profilePostPages' => max(1, (int) ceil($profilePostCount / ProfilePostService::PER_PAGE)),
            'postingStatus' => $tab === 'profile-posts' ? $this->profilePosts->postingStatus($visitor, $member) : ProfilePostService::DENIED,
            'profilePostRules' => $this->profilePosts,
            'profilePostMax' => ProfilePostService::MAX_LENGTH,
            'showProfilePostIps' => $visitor->can(Permission::ModProfilePosts) && $visitor->canInAnyNode(Permission::ModViewIps),
            'fields' => $tab === 'about' ? $this->fields->visibleValues($visitor, $member->id) : [],
        ]);
    }

    /** The team: who runs and moderates the board, and how to reach them. */
    #[Get('/staff', name: 'staff')]
    #[CacheForGuests]
    public function staff(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ViewProfiles);
        return $this->render('members/staff', [
            'groups' => $this->staff->groups(),
            'canMessage' => $visitor->can(Permission::StartConversations),
        ]);
    }

    #[Get('/online', name: 'online')]
    public function online(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ViewOnline);
        $kind = match ($request->string('show')) {
            'members' => 'members',
            'guests' => 'guests',
            'robots' => 'robots',
            default => '',
        };
        $visitors = $this->online->visitors(200, $visitor->can(Permission::AdminMembers), $kind);

        // Resolve "viewing thread X" only for content this viewer may see.
        $threadIds = array_values(array_unique(array_filter(array_map(
            static fn (array $v): int => str_starts_with($v['route'], 'thread') ? (int) ($v['params']['id'] ?? 0) : 0,
            $visitors,
        ))));
        $threads = [];
        foreach ($threadIds === [] ? [] : $this->db->select('SELECT * FROM threads WHERE id IN (?)', [$threadIds]) as $row) {
            $thread = \Inferno\Forum\Thread::fromRow($row);
            if ($this->policy->canViewThread($visitor, $thread)) {
                $threads[$thread->id] = $thread;
            }
        }
        $nodes = $this->nodes->tree()->visibleTo($visitor->permissions);

        return $this->render('members/online', [
            'visitors' => $visitors,
            'kind' => $kind,
            'threads' => $threads,
            'nodes' => $nodes,
            'summary' => $this->online->summary(0),
            'showIps' => $visitor->can(Permission::AdminMembers),
        ]);
    }

    /** Mention autocomplete. */
    #[Get('/api/members/suggest', name: 'members.suggest')]
    public function suggest(Request $request, Visitor $visitor): Response
    {
        $query = $this->usernames->key(mb_substr($request->string('q'), 0, 50));
        if ($visitor->isGuest || $query === '' || !$visitor->can(Permission::ViewMemberList)) {
            return $this->json(['results' => []]);
        }
        // Groups first in the editor of forum posts, where they can be mentioned.
        $groups = $request->string('groups') === '1'
            ? array_map(fn (GroupMention $group): array => ['group' => true, 'id' => $group->id, 'username' => $group->name, 'title' => $this->translations->text(Translatable::Group, $group->id, 'title', $group->title)], $this->groupMentions->suggest($visitor->requireMember(), $query))
            : [];
        // The exact name first, then the most active members whose names start with it.
        $rows = $this->db->select(
            "SELECT u.id, u.username, u.avatar_version, g.style FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE u.username_key LIKE ? ESCAPE '!' AND u.state = 'valid'
             ORDER BY CASE WHEN u.username_key = ? THEN 0 ELSE 1 END, u.message_count DESC, u.id LIMIT 8",
            [self::likePrefix($query), $query],
        );
        return $this->json(['results' => [...$groups, ...array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'avatar' => \Inferno\View\avatar_url(UserSummary::fromRow($row)),
            'initial' => mb_strtoupper(mb_substr((string) $row['username'], 0, 1)),
            'hue' => crc32(mb_strtolower((string) $row['username'])) % 12,
        ], $rows)]]);
    }

    /** A LIKE pattern for names starting with $key; "!" escapes portably (a backslash is itself an escape in MySQL literals). */
    private static function likePrefix(string $key): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $key) . '%';
    }

    /**
     * @return list<int>
     */
    private function readableNodes(Visitor $visitor): array
    {
        return $this->nodes->tree()->readableForumIds($visitor->permissions);
    }
}
