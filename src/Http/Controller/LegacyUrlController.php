<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PostRepository;
use Inferno\Forum\TagService;
use Inferno\Forum\ThreadRepository;
use Inferno\Group\GroupDirectory;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Import\Invision\InvisionImporter;
use Inferno\Import\OldAddresses;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Support\Str;
use Inferno\User\UserRepository;
use Inferno\View\Runtime;

/**
 * The addresses of a forum that was imported (phpBB's viewtopic.php?t=…,
 * MyBB's showthread.php?tid=… and thread-12.html, SMF's index.php?topic=12.0
 * and index.php/topic,12.0.html, NodeBB's /topic/12/its-title, Flarum's
 * /d/12-its-title, Discourse's /t/its-title/12, Vanilla's
 * /discussion/12/its-title, XenForo's /threads/its-title.12/, Invision's
 * /topic/12-its-title/, vBulletin's showthread.php?t=12 and
 * /threads/12-its-title, WoltLab's /thread/12-its-title/ and
 * thread.php?threadid=12, and the like) lead to the same thread, post, forum,
 * member, group or attachment here, so links and search results keep
 * working; so do the addresses Discourse's permalinks kept from the forum
 * before it, and bbPress's, whose parts its administrators named
 * ("/forums/topic/its-title/"), and wpForo's ("/community/tents/its-title/").
 * The old board may have lived in a directory ("/forum/viewtopic.php"). Only
 * what the visitor may see is redirected to; anything else is not found, as
 * on the pages themselves, so old addresses never confirm what is hidden.
 */
final class LegacyUrlController extends Controller
{
    /** What makes an address SMF's: index.php with one of these. */
    private const array SMF_KEYS = ['topic' => true, 'board' => true, 'msg' => true, 'action' => true];
    /** And what makes it IP.Board's. */
    private const array IPBOARD_KEYS = ['showtopic' => true, 'showforum' => true, 'showuser' => true, 'app' => true];

    public function __construct(
        private readonly Connection $db,
        private readonly ThreadRepository $threads,
        private readonly PostRepository $posts,
        private readonly NodeRepository $nodes,
        private readonly UserRepository $users,
        private readonly AttachmentService $attachments,
        private readonly ForumPolicy $policy,
        private readonly OldAddresses $addresses,
        private readonly TagService $tags,
        private readonly GroupDirectory $groups,
    ) {
    }

    #[Get('/{script:any}.php', name: 'legacy.script')]
    public function script(Request $request, Visitor $visitor, string $script): Response
    {
        $query = self::parameters($request);
        $target = match (strtolower(basename($script))) {
            'index' => $this->index($visitor, $query),
            // phpBB says what a number is (p, t, f); FluxBB and PunBB call all of them id, but posts pid.
            'viewtopic' => match (true) {
                isset($query['pid']) => $this->post($visitor, $this->mapped('fluxbb', 'post', $query['pid'])),
                isset($query['id']) => $this->thread($visitor, $this->mapped('fluxbb', 'thread', $query['id'])),
                isset($query['p']) => $this->post($visitor, $this->mapped('phpbb', 'post', $query['p'])),
                default => $this->thread($visitor, $this->mapped('phpbb', 'thread', $query['t'] ?? '')),
            },
            'viewforum' => $this->forum($visitor, isset($query['id']) ? $this->mapped('fluxbb', 'forum', $query['id']) : $this->mapped('phpbb', 'forum', $query['f'] ?? '')),
            'profile' => isset($query['userid']) ? $this->woltlab($visitor, 'user', $query['userid']) : $this->member($this->mapped('fluxbb', 'user', $query['id'] ?? '')),
            // Those of Burning Board 2.
            'thread' => $this->woltlab($visitor, 'thread', $query['threadid'] ?? '', $query['postid'] ?? ''),
            'board' => $this->woltlab($visitor, 'board', $query['boardid'] ?? ''),
            'memberlist' => match ($query['mode'] ?? '') {
                'viewprofile' => $this->member($this->mapped('phpbb', 'user', $query['u'] ?? '')),
                'group' => $this->group($visitor, $this->mapped('phpbb', 'group', $query['g'] ?? '')),
                default => null,
            },
            // phpBB serves attachments from download/file.php?id=…
            'file' => $this->attachment($visitor, $this->mapped('phpbb', 'attachment', $query['id'] ?? '')),
            // MyBB says tid, pid, fid and uid; vBulletin t, p, f and u, or nothing.
            'showthread' => match (true) {
                isset($query['pid']) => $this->post($visitor, $this->mapped('mybb', 'post', $query['pid'])),
                isset($query['tid']) => $this->thread($visitor, $this->mapped('mybb', 'thread', $query['tid'])),
                default => $this->vbulletin($visitor, 'threads', $query),
            },
            'showpost', 'printthread' => $this->vbulletin($visitor, 'threads', $query),
            'announcement' => $this->thread($visitor, $this->mapped('vbulletin', 'announcement', $query['a'] ?? $query['announcementid'] ?? '')),
            'announcements' => $this->thread($visitor, $this->mapped('mybb', 'announcement', $query['aid'] ?? '')),
            'forumdisplay' => isset($query['fid']) ? $this->forum($visitor, $this->mapped('mybb', 'forum', $query['fid'])) : $this->vbulletin($visitor, 'forums', $query),
            'member' => ($query['action'] ?? '') === 'profile' ? $this->member($this->mapped('mybb', 'user', $query['uid'] ?? '')) : $this->vbulletin($visitor, 'members', $query),
            // MyBB's, vBulletin's, Burning Board's, and Invision's "applications/core/interface/file/attachment.php?id=12".
            'attachment' => $this->attachment($visitor, match (true) {
                isset($query['id']) => $this->mapped('invision', 'attachment', $query['id']),
                isset($query['attachmentid']) => $this->mapped('vbulletin', 'attachment', $query['attachmentid']) ?? $this->mapped('woltlab', 'attachment', $query['attachmentid']),
                default => $this->mapped('mybb', 'attachment', $query['aid'] ?? ''),
            }),
            default => null,
        };
        return $this->to($target ?? $this->permalink($visitor, $request));
    }

    /**
     * MyBB's addresses for search engines (thread-12.html, thread-12-post-40.html,
     * forum-3-page-2.html, user-5.html), also below its archive
     * (archive/index.php/thread-12.html), vBulletin's and Burning Board 2's
     * in their archives (archive/index.php/t-12.html, f-5.html;
     * archive/12/thread.html), and SMF's addresses without a query
     * (index.php/topic,12.0.html, index.php/action,profile/u,7.html).
     */
    #[Get('/{page:any}.html', name: 'legacy.page')]
    public function page(Request $request, Visitor $visitor, string $page): Response
    {
        $query = str_contains($page, ',') ? self::smfPath($page) : [];
        $target = match (true) {
            preg_match('~(?:^|/)archive/(\d{1,18})(?:/\d+)?/(thread|board)$~i', $page, $m) === 1 => $this->woltlab($visitor, $m[2], $m[1]),
            // Its pages were files to look at, in version 3.
            preg_match('~(?:^|/)board\d+-[^/]*/~i', $page) === 1 => $this->woltlabPath($visitor, $page, []),
            array_intersect_key($query, self::SMF_KEYS) !== [] => $this->smf($visitor, $query),
            default => $this->friendly($visitor, basename($page)),
        };
        return $this->to($target ?? $this->permalink($visitor, $request));
    }

    /**
     * vBulletin 4's addresses without a query: /threads/12-its-title (also
     * with a page, or ?p=34 for a post in it), /forums/5-its-name and
     * /members/7-jane, or their ends behind showthread.php and the like; and
     * version 5's /node/12, /member/7-jane and /filedata/fetch?id=9. Those
     * of its threads begin with their forum's, which the import wrote down.
     */
    #[Get('/threads/{id:int}-{title}[/{rest:any}]', name: 'legacy.vbulletin.thread')]
    #[Get('/{base:any}/threads/{id:int}-{title}[/{rest:any}]')]
    #[Get('/forums/{id:int}-{title}[/{rest:any}]', name: 'legacy.vbulletin.forum')]
    #[Get('/{base:any}/forums/{id:int}-{title}[/{rest:any}]')]
    #[Get('/members/{id:int}-{title}[/{rest:any}]', name: 'legacy.vbulletin.members')]
    #[Get('/{base:any}/members/{id:int}-{title}[/{rest:any}]')]
    #[Get('/{base:any}.php/{id:int}-{title}[/{rest:any}]', name: 'legacy.vbulletin.script')]
    #[Get('/member/{id:int}-{title}[/{rest:any}]', name: 'legacy.vbulletin.member')]
    #[Get('/{base:any}/member/{id:int}-{title}[/{rest:any}]')]
    #[Get('/node/{id:int}', name: 'legacy.vbulletin.node')]
    #[Get('/{base:any}/node/{id:int}')]
    #[Get('/filedata/fetch', name: 'legacy.vbulletin.file')]
    #[Get('/{base:any}/filedata/fetch')]
    public function vbulletinAddress(Request $request, Visitor $visitor): Response
    {
        [$path, $query] = [$request->path(), self::parameters($request)];
        if (str_ends_with($path, '/filedata/fetch')) {
            return $this->to($this->attachment($visitor, $this->mapped('vbulletin', 'attachment', $query['id'] ?? '')));
        }
        preg_match('~(threads|forums|members?|node|showthread\.php|forumdisplay\.php|member\.php)/(\d{1,18})(?:-[^/]*)?(?:/|$)~i', $path, $m);
        $kind = match (strtolower($m[1] ?? '')) {
            'threads', 'showthread.php' => 'threads',
            'forums', 'forumdisplay.php' => 'forums',
            'node' => 'node',
            default => 'members',
        };
        // A title in XenForo's addresses may begin with a number, too.
        return $this->to($this->vbulletin($visitor, $kind, [($m[2] ?? '') . '-' => '', ...$query]) ?? $this->xenforo($visitor, $path));
    }

    /**
     * What an address of vBulletin's names in its query: ?t=12, ?p=34, ?f=5
     * and ?u=7, in full in the oldest ("?threadid=12"), or since version 4
     * without a word before it ("?12-its-title/page2").
     *
     * @param 'threads'|'forums'|'members'|'node' $kind
     * @param array<array-key, string> $query
     */
    private function vbulletin(Visitor $visitor, string $kind, array $query): ?string
    {
        $bare = array_find(array_keys($query), static fn (int|string $key): bool => preg_match('/^\d{1,18}(?:-|$)/', (string) $key) === 1);
        $number = static fn (string ...$names): string => array_find(array_map(static fn (string $name): string => $query[$name] ?? '', $names), static fn (string $value): bool => $value !== '') ?? (string) $bare;
        return match ($kind) {
            'threads' => $this->post($visitor, $this->mapped('vbulletin', 'post', $query['p'] ?? $query['postid'] ?? ''))
                ?? $this->thread($visitor, $this->mapped('vbulletin', 'thread', $number('t', 'threadid'))),
            'forums' => $this->forum($visitor, $this->mapped('vbulletin', 'forum', $number('f', 'forumid'))),
            'members' => $this->member($this->mapped('vbulletin', 'user', $number('u', 'userid'))),
            // Since version 5 all of these have one count.
            'node' => $this->thread($visitor, $this->mapped('vbulletin', 'thread', (string) $bare))
                ?? $this->post($visitor, $this->mapped('vbulletin', 'post', (string) $bare))
                ?? $this->forum($visitor, $this->mapped('vbulletin', 'forum', (string) $bare)),
        };
    }

    /**
     * NodeBB's addresses: /topic/12/its-title (also with the number of a
     * post in it, which leads to the thread), /post/34, /category/5/its-name,
     * /user/jane-doe and /uid/7, also below the directory NodeBB lived in
     * ("/forum/topic/12"). PunBB's short addresses are the same for topics
     * and posts, and /forum/5/its-name and /user/7.
     */
    #[Get('/topic/{id:int}[/{rest:any}]', name: 'legacy.nodebb.topic')]
    #[Get('/{base:any}/topic/{id:int}[/{rest:any}]')]
    public function nodebbTopic(Visitor $visitor, int $id): Response
    {
        return $this->to($this->thread($visitor, $this->mapped('nodebb', 'thread', (string) $id) ?? $this->mapped('fluxbb', 'thread', (string) $id)));
    }

    #[Get('/post/{id:int}', name: 'legacy.nodebb.post')]
    #[Get('/{base:any}/post/{id:int}')]
    public function nodebbPost(Visitor $visitor, int $id): Response
    {
        return $this->to($this->post($visitor, $this->mapped('nodebb', 'post', (string) $id) ?? $this->mapped('fluxbb', 'post', (string) $id)));
    }

    #[Get('/forum/{id:int}[/{rest:any}]', name: 'legacy.punbb.forum')]
    #[Get('/{base:any}/forum/{id:int}[/{rest:any}]')]
    public function punbbForum(Visitor $visitor, int $id): Response
    {
        return $this->to($this->forum($visitor, $this->mapped('fluxbb', 'forum', (string) $id)));
    }

    #[Get('/category/{id:int}[/{rest:any}]', name: 'legacy.nodebb.category')]
    #[Get('/{base:any}/category/{id:int}[/{rest:any}]')]
    public function nodebbCategory(Visitor $visitor, int $id): Response
    {
        return $this->to($this->forum($visitor, $this->mapped('nodebb', 'forum', (string) $id)));
    }

    #[Get('/uid/{id:int}[/{rest:any}]', name: 'legacy.nodebb.uid')]
    #[Get('/{base:any}/uid/{id:int}[/{rest:any}]')]
    public function nodebbUid(int $id): Response
    {
        return $this->to($this->member($this->mapped('nodebb', 'user', (string) $id)));
    }

    /** NodeBB's members by their name, PunBB's by their number, and those of IP.Board 3 and WoltLab by both ("/user/9-ada/"). */
    #[Get('/user/{name}[/{rest:any}]', name: 'legacy.nodebb.user')]
    #[Get('/{base:any}/user/{name}[/{rest:any}]')]
    #[Get('/{base:any}/User/{name}[/{rest:any}]')]
    public function nodebbUser(string $name): Response
    {
        return $this->to($this->member(
            $this->named('nodebb', 'user', $name) ?? (ctype_digit($name) ? $this->mapped('fluxbb', 'user', $name) : null) ?? $this->mapped('invision', 'user', $name) ?? $this->mapped('woltlab', 'user', $name),
        ));
    }

    /**
     * WoltLab's addresses: /thread/12-its-title/ (with ?postID=34 for a post
     * in it), /board/5-its-name/, /user/7-jane/, /attachment/9-tent-jpg/ and
     * /tagged/3-a-tag/, also below the directory it lived in. Servers that
     * rewrote no addresses had them behind index.php?, and version 4 of
     * Burning Board behind index.php/, with a capital. Version 3 had the
     * thread below its forum: /board5-its-name/12-its-title/, or
     * /p34-its-title/ for a post.
     */
    #[Get('/thread[/{path:any}]', name: 'legacy.woltlab.thread')]
    #[Get('/{base:any}/thread[/{path:any}]')]
    #[Get('/{base:any}/Thread[/{path:any}]')]
    #[Get('/board/{path:any}', name: 'legacy.woltlab.board')]
    #[Get('/{base:any}/board/{path:any}')]
    #[Get('/{base:any}/Board/{path:any}')]
    #[Get('/attachment/{path:any}', name: 'legacy.woltlab.attachment')]
    #[Get('/{base:any}/attachment/{path:any}')]
    #[Get('/{base:any}/Attachment/{path:any}')]
    #[Get('/tagged/{path:any}', name: 'legacy.woltlab.tag')]
    #[Get('/{base:any}/tagged/{path:any}')]
    #[Get('/{base:any}/Tagged/{path:any}')]
    #[Get('/board{id:int}-{title}[/{rest:any}]', name: 'legacy.woltlab.first')]
    #[Get('/{base:any}/board{id:int}-{title}[/{rest:any}]')]
    public function woltlabAddress(Request $request, Visitor $visitor): Response
    {
        return $this->to($this->woltlabPath($visitor, $request->path(), self::parameters($request)));
    }

    /**
     * @param array<array-key, string> $query
     */
    private function woltlabPath(Visitor $visitor, string $path, array $query): ?string
    {
        return match (true) {
            preg_match('~(?:^|/)board(\d{1,18})-[^/]*(?:/(p?)(\d{1,18})-[^/]*)?(?:/|$)~i', $path, $m) === 1 => match (true) {
                !isset($m[3]) => $this->woltlab($visitor, 'board', $m[1]),
                $m[2] !== '' => $this->woltlab($visitor, 'thread', '', $m[3]),
                default => $this->woltlab($visitor, 'thread', $m[3]),
            },
            preg_match('~(?:^|/)(thread|board|user|attachment|tagged)(?:/(\d{1,18})(?:-[^/]*)?)?(?:/|$)~i', $path, $m) === 1 => $this->woltlab($visitor, strtolower($m[1]), $m[2] ?? '', $query['postid'] ?? ''),
            default => null,
        };
    }

    /**
     * What a number was of, by what WoltLab calls it.
     *
     * @param string $post the number of a post in a thread, which says more than that of the thread
     */
    private function woltlab(Visitor $visitor, string $kind, string $number, string $post = ''): ?string
    {
        return match ($kind) {
            'thread' => $this->post($visitor, $this->mapped('woltlab', 'post', $post)) ?? $this->thread($visitor, $this->mapped('woltlab', 'thread', $number)),
            'board' => $this->forum($visitor, $this->mapped('woltlab', 'forum', $number)),
            'user' => $this->member($this->mapped('woltlab', 'user', $number)),
            'attachment' => $this->attachment($visitor, $this->mapped('woltlab', 'attachment', $number)),
            'tagged', 'taggedobjects' => $this->tag($visitor, $this->mapped('woltlab', 'tag', $number)),
            default => null,
        };
    }

    /**
     * Invision's addresses: /topic/12-its-title/ (with ?do=findComment&comment=34
     * for a post in it), /forum/5-its-name/, /profile/9-ada/ and /clubs/3-its-name/,
     * also below the directory it lived in. Servers that rewrote no
     * addresses had them behind index.php?, and IP.Board 3 behind index.php/.
     */
    #[Get('/topic/{id:int}-{title}[/{rest:any}]', name: 'legacy.invision.topic')]
    #[Get('/{base:any}/topic/{id:int}-{title}[/{rest:any}]')]
    #[Get('/forum/{id:int}-{title}[/{rest:any}]', name: 'legacy.invision.forum')]
    #[Get('/{base:any}/forum/{id:int}-{title}[/{rest:any}]')]
    #[Get('/clubs/{id:int}-{title}[/{rest:any}]', name: 'legacy.invision.club')]
    #[Get('/{base:any}/clubs/{id:int}-{title}[/{rest:any}]')]
    public function invisionAddress(Request $request, Visitor $visitor): Response
    {
        return $this->to($this->invision($visitor, $request->path(), self::parameters($request)));
    }

    /**
     * @param array<string, string> $query
     */
    private function invision(Visitor $visitor, string $path, array $query): ?string
    {
        if (preg_match('~(?:^|/)(topic|forum|profile|user|clubs)/(\d{1,18})(?:-[^/]*)?(?:/|$)~i', $path, $m) !== 1) {
            return null;
        }
        // Before version 3.4 it was a part of the path: "/page__view__findpost__p__34".
        $post = $query['comment'] ?? $query['p'] ?? (preg_match('~__p__(\d{1,18})~', $path, $of) === 1 ? $of[1] : '');
        return match (strtolower($m[1])) {
            'topic' => $this->post($visitor, $this->mapped('invision', 'post', $post)) ?? $this->thread($visitor, $this->mapped('invision', 'thread', $m[2])),
            'forum' => $this->forum($visitor, $this->mapped('invision', 'forum', $m[2])),
            'clubs' => $this->group($visitor, $this->mapped('invision', 'group', (string) (InvisionImporter::CLUB + (int) $m[2]))),
            default => $this->member($this->mapped('invision', 'user', $m[2])),
        };
    }

    /** NodeBB's group address, which Discourse once had as well, and Discourse's own: /groups/<slug> and /g/<name>. */
    #[Get('/groups/{name}[/{rest:any}]', name: 'legacy.nodebb.group')]
    #[Get('/{base:any}/groups/{name}[/{rest:any}]')]
    #[Get('/g/{name}[/{rest:any}]', name: 'legacy.discourse.group')]
    #[Get('/{base:any}/g/{name}[/{rest:any}]')]
    public function namedGroup(Visitor $visitor, string $name): Response
    {
        return $this->to($this->group($visitor, $this->named('nodebb', 'group', $name) ?? $this->named('discourse', 'group', $name)));
    }

    /**
     * Flarum's addresses: /d/12-its-title (also with the number of a post in
     * it, /d/12-its-title/5), /u/jane-doe and /t/a-tag (a forum, or a tag
     * here), also below the directory Flarum lived in ("/forum/d/12").
     */
    #[Get('/d/{discussion}[/{near}]', name: 'legacy.flarum.discussion')]
    #[Get('/{base:any}/d/{discussion}[/{near}]')]
    public function flarumDiscussion(Visitor $visitor, string $discussion, ?string $near = null): Response
    {
        if (preg_match('/^(\d{1,18})(?:-|$)/', $discussion, $m) !== 1) {
            return $this->notFound();
        }
        $near ??= '';
        $post = ctype_digit($near) && (int) $near > 1 ? $this->named('flarum', 'post-number', $m[1] . '/' . (int) $near) : null;
        return $this->to($post !== null ? $this->post($visitor, $post) : $this->thread($visitor, $this->mapped('flarum', 'thread', $m[1])));
    }

    /** Flarum's and Discourse's profile address. */
    #[Get('/u/{name}[/{rest:any}]', name: 'legacy.flarum.user')]
    #[Get('/{base:any}/u/{name}[/{rest:any}]')]
    public function flarumUser(string $name): Response
    {
        return $this->to($this->member($this->named('flarum', 'user', $name) ?? $this->named('discourse', 'user', $name)));
    }

    /** Flarum's tags, and Discourse's topics by their number alone (/t/12). */
    #[Get('/t/{slug}', name: 'legacy.flarum.tag')]
    #[Get('/{base:any}/t/{slug}')]
    public function flarumTag(Visitor $visitor, string $slug): Response
    {
        $forum = $this->named('flarum', 'forum', $slug);
        if ($forum !== null) {
            return $this->to($this->forum($visitor, $forum));
        }
        $tag = $this->named('flarum', 'tag', $slug);
        if ($tag === null && ctype_digit($slug)) {
            return $this->to($this->thread($visitor, $this->mapped('discourse', 'thread', $slug)));
        }
        return $this->to($this->tag($visitor, $tag));
    }

    /**
     * Discourse's addresses: /t/its-title/12 (with the number of a post in it,
     * /t/its-title/12/5), /t/12/5, /p/34, /u/jane and /users/jane,
     * /c/its-name/5 (/c/parent/its-name/5, before Discourse 2.4
     * /c/parent/its-name), /tag/a-tag, also below the directory Discourse
     * lived in ("/forum/t/its-title/12").
     */
    #[Get('/t/{first}/{rest:any}', name: 'legacy.discourse.topic')]
    #[Get('/{base:any}/t/{first}/{rest:any}')]
    public function discourseTopic(Visitor $visitor, string $first, string $rest): Response
    {
        $segments = array_map(static fn (string $segment): string => preg_replace('/\.(?:rss|json)$/', '', $segment) ?? $segment, [$first, ...explode('/', $rest)]);
        [$topic, $number] = match (true) {
            ctype_digit($segments[0]) && (ctype_digit($segments[1]) || $segments[1] === 'last') => [$segments[0], $segments[1]],
            ctype_digit($segments[1]) => [$segments[1], $segments[2] ?? ''],
            ctype_digit($segments[0]) => [$segments[0], ''],
            default => ['', ''],
        };
        $post = ctype_digit($number) && (int) $number > 1 ? $this->named('discourse', 'post-number', $topic . '/' . (int) $number) : null;
        return $this->to($post !== null ? $this->post($visitor, $post) : $this->thread($visitor, $this->mapped('discourse', 'thread', $topic)));
    }

    #[Get('/p/{id:int}[/{user:int}]', name: 'legacy.discourse.post')]
    #[Get('/{base:any}/p/{id:int}[/{user:int}]')]
    public function discoursePost(Visitor $visitor, int $id): Response
    {
        return $this->to($this->post($visitor, $this->mapped('discourse', 'post', (string) $id)));
    }

    #[Get('/users/{name}[/{rest:any}]', name: 'legacy.discourse.user')]
    #[Get('/{base:any}/users/{name}[/{rest:any}]')]
    public function discourseUser(string $name): Response
    {
        return $this->to($this->member($this->named('discourse', 'user', $name)));
    }

    #[Get('/c/{path:any}', name: 'legacy.discourse.category')]
    #[Get('/{base:any}/c/{path:any}')]
    public function discourseCategory(Visitor $visitor, string $path): Response
    {
        $segments = [];
        foreach (explode('/', preg_replace('/\.rss$/', '', $path) ?? $path) as $segment) {
            // What follows the category: its lists (/l/latest), its subcategories' topics left out (/none).
            if (in_array($segment, ['l', 'none', 'all', 'find_by_slug', 'edit'], true)) {
                break;
            }
            if ($segment !== '') {
                $segments[] = $segment;
            }
        }
        $last = $segments[array_key_last($segments) ?? 0] ?? '';
        $forum = ctype_digit($last) ? $this->mapped('discourse', 'forum', $last) : $this->named('discourse', 'forum', implode('/', $segments));
        return $this->to($this->forum($visitor, $forum));
    }

    #[Get('/tag/{name}[/{rest:any}]', name: 'legacy.discourse.tag')]
    #[Get('/{base:any}/tag/{name}[/{rest:any}]')]
    public function discourseTag(Visitor $visitor, string $name, ?string $rest = null): Response
    {
        // Since 2025 a tag's address has its number too: /tag/its-name/5. Burning Board 3 had it first: /tag/5-its-name/.
        $number = explode('/', $rest ?? '')[0];
        return $this->to($this->tag($visitor, ctype_digit($number) ? $this->mapped('discourse', 'tag', $number) : $this->named('discourse', 'tag', $name) ?? $this->mapped('woltlab', 'tag', $name)));
    }

    /**
     * XenForo's addresses: /threads/its-title.12/ (also with a page, or
     * /threads/its-title.12/post-34 for a post in it), /forums/its-name.5/,
     * /categories/its-name.4/, /members/jane.7/, /attachments/tent-jpg.9/ and
     * /tags/a-tag/, also below the directory XenForo lived in. Servers that
     * rewrote no addresses had them behind index.php?.
     */
    #[Get('/threads/{title}.{id:int}[/{rest:any}]', name: 'legacy.xenforo.thread')]
    #[Get('/{base:any}/threads/{title}.{id:int}[/{rest:any}]')]
    #[Get('/forums/{title}.{id:int}[/{rest:any}]', name: 'legacy.xenforo.forum')]
    #[Get('/{base:any}/forums/{title}.{id:int}[/{rest:any}]')]
    #[Get('/link-forums/{title}.{id:int}[/{rest:any}]', name: 'legacy.xenforo.link')]
    #[Get('/{base:any}/link-forums/{title}.{id:int}[/{rest:any}]')]
    #[Get('/members/{title}.{id:int}[/{rest:any}]', name: 'legacy.xenforo.member')]
    #[Get('/{base:any}/members/{title}.{id:int}[/{rest:any}]')]
    #[Get('/attachments/{title}.{id:int}[/{rest:any}]', name: 'legacy.xenforo.attachment')]
    #[Get('/{base:any}/attachments/{title}.{id:int}[/{rest:any}]')]
    #[Get('/tags/{title:word}', name: 'legacy.xenforo.tag')]
    #[Get('/{base:any}/tags/{title}[/{rest:any}]')]
    public function xenforoAddress(Request $request, Visitor $visitor): Response
    {
        return $this->to($this->xenforo($visitor, $request->path()));
    }

    /**
     * XenForo's addresses without words: /posts/34/, and /threads/12/ for a
     * title without a letter. They are the board's own but for the slash at
     * their end, so that decides.
     */
    #[Get('/threads/{id:int}/{slash:end}', name: 'legacy.xenforo.number')]
    #[Get('/posts/{id:int}/{slash:end}')]
    #[Get('/members/{id:int}/{slash:end}')]
    #[Get('/forums/{id:int}/{slash:end}')]
    #[Get('/{base:any}/posts/{id:int}[/{slash:end}]')]
    public function xenforoNumber(Request $request, Visitor $visitor): Response
    {
        $address = rtrim($request->path(), '/');
        return $this->redirect($this->xenforo($visitor, $address) ?? $request->directory . $address, 301);
    }

    private function xenforo(Visitor $visitor, string $path): ?string
    {
        if (preg_match('~(?:^|/)(threads|posts|forums|categories|link-forums|members|attachments|tags)/([^/]+)(?:/(.*))?$~i', $path, $m) !== 1) {
            return null;
        }
        $id = preg_match('/(?:^|\.)(\d{1,18})$/', $m[2], $number) === 1 ? $number[1] : '';
        return match (strtolower($m[1])) {
            'threads' => (preg_match('/^post-(\d+)/', $m[3] ?? '', $post) === 1 ? $this->post($visitor, $this->mapped('xenforo', 'post', $post[1])) : null)
                ?? $this->thread($visitor, $this->mapped('xenforo', 'thread', $id)),
            'posts' => $this->post($visitor, $this->mapped('xenforo', 'post', $id)),
            'members' => $this->member($this->mapped('xenforo', 'user', $id)),
            'attachments' => $this->attachment($visitor, $this->mapped('xenforo', 'attachment', $id)),
            'tags' => $this->tag($visitor, $this->named('xenforo', 'tag', $m[2]) ?? $this->named('invision', 'tag', $m[2])),
            default => $this->forum($visitor, $this->mapped('xenforo', 'forum', $id)),
        };
    }

    /**
     * Vanilla's addresses: /discussion/12/its-title, /discussion/comment/34,
     * /categories/its-name, /profile/9/jane (also /profile/jane, and lists
     * such as /profile/comments/9/jane), /discussions and
     * /discussions/tagged/a-tag, also below the directory Vanilla lived in.
     * Servers that rewrote no addresses had them behind index.php?p=.
     */
    #[Get('/discussion/{path:any}', name: 'legacy.vanilla.discussion')]
    #[Get('/{base:any}/discussion/{path:any}')]
    public function vanillaDiscussion(Visitor $visitor, string $path): Response
    {
        return $this->to($this->vanilla($visitor, 'discussion/' . $path));
    }

    #[Get('/discussions[/{path:any}]', name: 'legacy.vanilla.discussions')]
    #[Get('/{base:any}/discussions[/{path:any}]')]
    public function vanillaDiscussions(Visitor $visitor, ?string $path = null): Response
    {
        return $this->to($this->vanilla($visitor, 'discussions/' . $path));
    }

    #[Get('/categories[/{path:any}]', name: 'legacy.vanilla.category')]
    #[Get('/{base:any}/categories[/{path:any}]')]
    public function vanillaCategory(Visitor $visitor, ?string $path = null): Response
    {
        // XenForo's have a number at the end (/categories/its-name.4/).
        return $this->to($this->xenforo($visitor, 'categories/' . $path) ?? $this->vanilla($visitor, 'categories/' . $path));
    }

    #[Get('/profile/{path:any}', name: 'legacy.vanilla.profile')]
    #[Get('/{base:any}/profile/{path:any}')]
    public function vanillaProfile(Visitor $visitor, string $path): Response
    {
        // Invision's has the number and the name in one: /profile/9-ada/.
        return $this->to($this->vanilla($visitor, 'profile/' . $path) ?? $this->invision($visitor, 'profile/' . $path, []));
    }

    private function vanilla(Visitor $visitor, string $path): ?string
    {
        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
        $about = strtolower(array_shift($segments) ?? '');
        $first = $segments[0] ?? '';
        $second = $segments[1] ?? '';
        switch ($about) {
            case 'discussion':
                return strtolower($first) === 'comment'
                    ? $this->post($visitor, $this->mapped('vanilla', 'post', $second))
                    : $this->thread($visitor, $this->mapped('vanilla', 'thread', $first));
            case 'categories':
                return $first !== '' ? $this->forum($visitor, $this->named('vanilla', 'forum', $first)) : $this->url('home');
            case 'discussions':
                // It may be the directory Vanilla lived in, too: /discussions/discussion/12.
                return match (strtolower($first)) {
                    'tagged' => $this->tag($visitor, $this->named('vanilla', 'tag', $second)),
                    'discussion', 'discussions', 'categories', 'profile' => $this->vanilla($visitor, implode('/', $segments)),
                    default => $this->url('whats-new'),
                };
            case 'profile':
                // A list of a member's (comments, discussions) names the list before the member.
                $member = $second !== '' && !ctype_digit($first) ? array_slice($segments, 1) : $segments;
                $name = $member[0] ?? '';
                return $this->member(ctype_digit($name) && isset($member[1]) ? $this->mapped('vanilla', 'user', $name) : $this->named('vanilla', 'user', $name))
                    ?? $this->member($this->mapped('vanilla', 'user', ctype_digit($name) ? $name : ''));
            default:
                return $this->url('home');
        }
    }

    /** A tag's page, unless it is only on threads the visitor may not read (as on the tag's page: then it does not exist for them). */
    private function tag(Visitor $visitor, ?int $id): ?string
    {
        $tag = $id !== null ? $this->tags->find($id) : null;
        $readable = $tag !== null && $this->tags->threads($tag, $this->nodes->tree()->readableForumIds($visitor->permissions), 1, 1)['total'] > 0;
        return $readable ? $this->url('tag', ['id' => $tag->id, 'slug' => $tag->slug()]) : null;
    }

    /** Where one of Discourse's permalinks (an address of the forum before it) led. */
    private function permalink(Visitor $visitor, Request $request): ?string
    {
        $query = (string) $request->uri->getRawQuery();
        $address = mb_substr(mb_strtolower(rawurldecode(ltrim($request->path(), '/')) . ($query !== '' ? '?' . rawurldecode($query) : '')), 0, 150);
        $row = $this->db->first(
            "SELECT content_type, new_id FROM import_names WHERE source = 'discourse' AND content_type IN (?) AND old_name = ?",
            [['permalink-post', 'permalink-thread', 'permalink-forum', 'permalink-user', 'permalink-tag'], $address],
        );
        $id = $row !== null ? (int) $row['new_id'] : null;
        return match ($row['content_type'] ?? null) {
            'permalink-post' => $this->post($visitor, $id),
            'permalink-thread' => $this->thread($visitor, $id),
            'permalink-forum' => $this->forum($visitor, $id),
            'permalink-user' => $this->member($id),
            'permalink-tag' => $this->tag($visitor, $id),
            default => null,
        };
    }

    /**
     * Addresses no route describes, where the import wrote them down
     * (bbPress, BuddyPress, wpForo and vBulletin 5). The router asks for them here when it knows
     * none; those that look like another forum's come from to(). The path is
     * only there for the route to have one, and is none an old forum had.
     */
    #[Get('/legacy-address/{address:any}', name: 'legacy.address')]
    public function address(Visitor $visitor, string $address): Response
    {
        return $this->to($this->writtenDown($visitor, $address));
    }

    private function writtenDown(Visitor $visitor, string $address): ?string
    {
        ['type' => $type, 'id' => $id, 'source' => $source] = $this->addresses->find($address) ?? ['type' => '', 'id' => 0, 'source' => ''];
        return match ($type) {
            OldAddresses::THREAD => $this->thread($visitor, $id),
            OldAddresses::FORUM => $this->forum($visitor, $id),
            OldAddresses::MEMBER => $this->member($id),
            OldAddresses::GROUP => $this->group($visitor, $id),
            OldAddresses::TAG => $this->tag($visitor, $id),
            OldAddresses::POSTS => $this->post($visitor, $this->mapped($source, 'post', (string) $id)),
            // vBulletin's says in its query if it is of a post in the thread ("?p=34").
            OldAddresses::THREADS => ($source === 'vbulletin' ? $this->post($visitor, $this->mapped($source, 'post', self::parameters(Runtime::container()->get(Request::class))['p'] ?? '')) : null)
                ?? $this->thread($visitor, $this->mapped($source, 'thread', (string) $id)),
            default => null,
        };
    }

    private function to(?string $target): Response
    {
        $target ??= $this->writtenDown($this->visitor(), Runtime::container()->get(Request::class)->path());
        return $target !== null ? $this->redirect($target, 301) : $this->notFound();
    }

    /**
     * The start page, or what an index.php address names in its query:
     * MyBB's archive writes "archive/index.php?thread-12.html", Vanilla
     * "index.php?p=/discussion/12/its-title", XenForo
     * "index.php?threads/its-title.12/", WoltLab
     * "index.php?thread/12-its-title/&postID=34", and version 3 of Burning
     * Board "index.php?page=Thread&threadID=12".
     *
     * @param array<string, string> $query
     */
    private function index(Visitor $visitor, array $query): ?string
    {
        foreach (array_keys($query) as $key) {
            if (preg_match('/^(?:thread|forum|user|post)-\d+/', $key) === 1) {
                return $this->friendly($visitor, preg_replace('/\.html$/', '', $key) ?? $key);
            }
            if (preg_match('~^(?:threads|posts|forums|categories|link-forums|members|attachments|tags)/.~', $key) === 1) {
                return $this->xenforo($visitor, rtrim($key, '/'));
            }
            if (preg_match('~^(?:thread|board|user|attachment|tagged)/~', $key) === 1) {
                return $this->woltlabPath($visitor, $key, $query);
            }
            if (preg_match('~^/(?:topic|forum|profile|user|clubs)/\d~', $key) === 1) {
                return $this->invision($visitor, $key, $query);
            }
        }
        $page = strtolower($query['page'] ?? '');
        if (in_array($page, ['thread', 'board', 'user', 'attachment', 'taggedobjects'], true)) {
            return $this->woltlab($visitor, $page, $query["{$page}id"] ?? $query['tagid'] ?? '', $query['postid'] ?? '');
        }
        if (array_intersect_key($query, self::IPBOARD_KEYS) !== []) {
            return $this->ipBoard($visitor, $query);
        }
        if (array_intersect_key($query, self::SMF_KEYS) !== []) {
            return $this->smf($visitor, $query);
        }
        return isset($query['p']) ? $this->vanilla($visitor, $query['p']) : $this->url('home');
    }

    /**
     * IP.Board's addresses without words: ?showtopic=12 (&view=findpost&p=34
     * for a post in it), ?showforum=5, ?showuser=9,
     * ?app=forums&module=forums&section=findpost&pid=34 and
     * ?app=core&module=attach&section=attach&attach_id=12.
     *
     * @param array<string, string> $query
     */
    private function ipBoard(Visitor $visitor, array $query): ?string
    {
        return match (true) {
            isset($query['showtopic']) => $this->post($visitor, $this->mapped('invision', 'post', $query['p'] ?? $query['pid'] ?? '')) ?? $this->thread($visitor, $this->mapped('invision', 'thread', $query['showtopic'])),
            isset($query['showforum']) => $this->forum($visitor, $this->mapped('invision', 'forum', $query['showforum'])),
            isset($query['showuser']) => $this->member($this->mapped('invision', 'user', $query['showuser'])),
            isset($query['attach_id']) => $this->attachment($visitor, $this->mapped('invision', 'attachment', $query['attach_id'])),
            isset($query['pid']) => $this->post($visitor, $this->mapped('invision', 'post', $query['pid'])),
            default => $this->url('home'),
        };
    }

    /**
     * SMF's addresses: ?topic=12.0 (?topic=12.msg34 for a post in it), ?msg=34,
     * ?board=5.0, ?action=profile;u=7, ?action=groups;sa=members;group=9 and
     * ?action=dlattach;attach=9. Other actions (search, the calendar, …) lead
     * to the start page.
     *
     * @param array<string, string> $query
     */
    private function smf(Visitor $visitor, array $query): ?string
    {
        $action = strtolower($query['action'] ?? '');
        return match (true) {
            $action === 'dlattach' => $this->attachment($visitor, $this->mapped('smf', 'attachment', $query['attach'] ?? ($query['id'] ?? ''))),
            $action === 'profile' => $this->member($this->mapped('smf', 'user', $query['u'] ?? '')),
            $action === 'groups' && isset($query['group']) => $this->group($visitor, $this->mapped('smf', 'group', $query['group'])),
            isset($query['msg']) => $this->post($visitor, $this->mapped('smf', 'post', $query['msg'])),
            isset($query['topic']) => (preg_match('/\.msg(\d+)/', $query['topic'], $m) === 1 ? $this->post($visitor, $this->mapped('smf', 'post', $m[1])) : null)
                ?? $this->thread($visitor, $this->mapped('smf', 'thread', $query['topic'])),
            isset($query['board']) => $this->forum($visitor, $this->mapped('smf', 'forum', $query['board'])),
            default => $this->url('home'),
        };
    }

    /**
     * What an SMF address without a query stands for: "index.php/topic,12.0"
     * is ?topic=12.0, "index.php/action,profile/u,7" is ?action=profile;u=7.
     *
     * @return array<string, string>
     */
    private static function smfPath(string $page): array
    {
        $position = strripos($page, 'index.php/');
        $query = [];
        foreach (explode('/', $position !== false ? substr($page, $position + 10) : basename($page)) as $segment) {
            [$key, $value] = array_pad(explode(',', $segment, 2), 2, '');
            $key = strtolower(rawurldecode($key));
            if ($key !== '' && !isset($query[$key])) {
                $query[$key] = rawurldecode($value);
            }
        }
        return $query;
    }

    private function friendly(Visitor $visitor, string $name): ?string
    {
        if (preg_match('/^thread-\d+-post-(\d+)$/', $name, $m) === 1 || preg_match('/^post-(\d+)$/', $name, $m) === 1) {
            return $this->post($visitor, $this->mapped('mybb', 'post', $m[1]));
        }
        if (preg_match('/^thread-(\d+)(?:-page-\d+|-lastpost|-newpost|-nextnewest|-nextoldest)?$/', $name, $m) === 1) {
            return $this->thread($visitor, $this->mapped('mybb', 'thread', $m[1]));
        }
        if (preg_match('/^announcement-(\d+)$/', $name, $m) === 1) {
            return $this->thread($visitor, $this->mapped('mybb', 'announcement', $m[1]));
        }
        if (preg_match('/^forum-(\d+)(?:-page-\d+)?$/', $name, $m) === 1) {
            return $this->forum($visitor, $this->mapped('mybb', 'forum', $m[1]));
        }
        if (preg_match('/^user-(\d+)$/', $name, $m) === 1) {
            return $this->member($this->mapped('mybb', 'user', $m[1]));
        }
        if (preg_match('/^([tf])-(\d+)(?:-p-\d+)?$/', $name, $m) === 1) {
            return $this->vbulletin($visitor, $m[1] === 't' ? 'threads' : 'forums', [$m[1] => $m[2]]);
        }
        return null;
    }

    /** The board's id of something the import brought over, by its id in the old forum ("12", or "12.0"). */
    private function mapped(string $source, string $type, string $oldId): ?int
    {
        if (preg_match('/^\d{1,18}/', $oldId, $m) !== 1 || (int) $m[0] === 0) {
            return null;
        }
        $id = $this->db->scalar('SELECT new_id FROM import_map WHERE source = ? AND content_type = ? AND old_id = ?', [$source, $type, (int) $m[0]]);
        return $id !== null ? (int) $id : null;
    }

    /** What a name in the old forum's addresses became here ("jane-doe" in NodeBB's /user/jane-doe). */
    private function named(string $source, string $type, string $name): ?int
    {
        $id = $this->db->scalar(
            'SELECT new_id FROM import_names WHERE source = ? AND content_type = ? AND old_name = ?',
            [$source, $type, mb_substr(mb_strtolower(rawurldecode($name)), 0, 150)],
        );
        return $id !== null ? (int) $id : null;
    }

    private function thread(Visitor $visitor, ?int $id): ?string
    {
        $thread = $id !== null ? $this->threads->find($id) : null;
        return $thread !== null && $this->policy->canViewThread($visitor, $thread)
            ? $this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()])
            : null;
    }

    private function post(Visitor $visitor, ?int $id): ?string
    {
        $post = $id !== null ? $this->posts->find($id) : null;
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        return $post !== null && $thread !== null && $this->policy->canViewPost($visitor, $post, $thread)
            ? $this->url('post', ['id' => $post->id])
            : null;
    }

    private function forum(Visitor $visitor, ?int $id): ?string
    {
        $node = $id !== null ? $this->nodes->find($id) : null;
        return $node !== null && $this->policy->canViewNode($visitor, $node)
            ? $this->url('forum', ['id' => $node->id, 'slug' => $node->slug])
            : null;
    }

    /** The member's profile, which decides itself who may see it. */
    private function member(?int $id): ?string
    {
        $user = $id !== null ? $this->users->find($id) : null;
        return $user !== null ? $this->url('member', ['id' => $user->id, 'slug' => Str::slug($user->username)]) : null;
    }

    private function group(Visitor $visitor, ?int $id): ?string
    {
        $group = $id !== null ? $this->groups->find($id) : null;
        return $group !== null && $this->groups->canView($visitor, $group) ? $this->url('group', ['id' => $group->id, 'slug' => $group->slug()]) : null;
    }

    private function attachment(Visitor $visitor, ?int $id): ?string
    {
        $attachment = $id !== null ? $this->attachments->find($id) : null;
        if ($attachment === null || $attachment->contentType !== 'post') {
            return null;
        }
        $post = $this->posts->find($attachment->contentId);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        return $post !== null && $thread !== null && $this->policy->canViewPost($visitor, $post, $thread) && $visitor->can(Permission::ViewAttachments, $thread->nodeId)
            ? $this->url('attachment', ['id' => $attachment->id])
            : null;
    }

    /**
     * The query string as old forums wrote it: parameters separated by "&"
     * or, in SMF, by ";" ("?topic=12.0;all").
     *
     * @return array<string, string>
     */
    private static function parameters(Request $request): array
    {
        $parameters = [];
        foreach (preg_split('/[&;]/', (string) $request->uri->getRawQuery()) ?: [] as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = strtolower(rawurldecode(str_replace('+', ' ', $key)));
            if ($key !== '' && !isset($parameters[$key])) {
                $parameters[$key] = rawurldecode(str_replace('+', ' ', $value));
            }
        }
        return $parameters;
    }
}
