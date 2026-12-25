<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\ActingMember;
use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Support\Str;
use Inferno\User\UserRepository;
use Inferno\Website\PageAddress;
use Inferno\Website\PageDiscussions;
use Inferno\Website\PageReader;
use Inferno\Website\Website;
use Inferno\Website\WebsiteException;
use Inferno\Website\WebsitePages;
use Inferno\Website\WebsiteProblem;
use Inferno\Website\Websites;

/**
 * Websites that show comments from this board. They may put board pages in
 * a frame and have threads started in a member's name, so like webhooks they
 * are for full administrators only.
 */
#[RouteGroup(prefix: '/admin/websites', name: 'admin.websites', middleware: [RequireAdmin::class])]
final class WebsiteController extends Controller
{
    private const int TITLE_LENGTH = 100;
    private const int MOST_ADDRESSES = 20;
    /** The forum and the member are logged by name. */
    private const array LOGGED = ['title', 'origins', 'starts_early', 'is_active'];

    public function __construct(
        private readonly Websites $websites,
        private readonly WebsitePages $pages,
        private readonly PageReader $reader,
        private readonly PageDiscussions $discussions,
        private readonly NodeRepository $nodes,
        private readonly UserRepository $users,
        private readonly ActingMember $members,
        private readonly ForumPolicy $policy,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $this->authorize($visitor);
        return $this->render('admin/websites/index', [
            'section' => 'websites',
            'websites' => $this->websites->all(),
            'forums' => $this->nodes->tree(),
            'counts' => $this->pages->counts(),
            'problems' => array_map($this->explain(...), $this->websites->problems()),
        ]);
    }

    #[Get('/new', name: '.new')]
    public function new(Visitor $visitor): Response
    {
        $this->authorize($visitor);
        return $this->render('admin/websites/new', ['section' => 'websites', 'forums' => $this->nodes->tree()->flatten(), 'member' => $visitor->user->username ?? '']);
    }

    #[Post('/new', name: '.create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $this->authorize($visitor);
        $values = $this->input($request, null);
        $id = $this->websites->create($values);
        $this->log->record($visitor, 'website_create', 'website', $id, details: ['origins' => implode(', ', $values['origins'])], label: $values['title']);
        $this->flash($this->t('websites.created'));
        return $this->redirectTo('admin.websites.edit', ['id' => $id]);
    }

    #[Get('/{id:int}', name: '.edit')]
    public function edit(Request $request, Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $site = $this->websites->find($id) ?? $this->notFound();
        $problem = $this->websites->problems()[$site->id] ?? null;
        return $this->render('admin/websites/edit', [
            'section' => 'websites',
            'site' => $site,
            'forums' => $this->nodes->tree()->flatten(),
            'member' => $this->users->find($site->userId)->username ?? '',
            'problem' => $problem,
            'explained' => $problem !== null ? $this->explain($problem) : null,
            'pages' => $this->pages->latest($site->id, 20),
            'checked' => $this->session()->flashed('website_check'),
        ]);
    }

    #[Post('/{id:int}', name: '.update')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $site = $this->websites->find($id) ?? $this->notFound();
        $values = $this->input($request, $site);
        $before = $this->log->snapshot('websites', $site->id);
        $this->websites->update($site->id, $values);
        $changes = Changes::between($before, $this->log->snapshot('websites', $site->id), self::LOGGED);
        if ($values['node_id'] !== $site->nodeId) {
            $tree = $this->nodes->tree();
            $changes[] = Changes::one('forum', $tree->get($site->nodeId)?->title, $tree->get($values['node_id'])?->title);
        }
        if ($values['user_id'] !== $site->userId) {
            $changes[] = Changes::one('member', $this->users->find($site->userId)?->username, $this->users->find($values['user_id'])?->username);
        }
        if ($changes !== []) {
            $this->log->record($visitor, 'website_update', 'website', $site->id, changes: $changes, label: $values['title']);
        }
        $this->flash($this->t('websites.updated'));
        return $this->redirectTo('admin.websites.edit', ['id' => $site->id]);
    }

    /** Looks at a page as before starting its thread, and says what would happen. */
    #[Post('/{id:int}/check', name: '.check')]
    public function check(Request $request, Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $site = $this->websites->find($id) ?? $this->notFound();
        $entered = trim($request->string('page'));
        $address = PageAddress::of($entered);
        if ($address === null || !$site->covers($address)) {
            throw new ValidationException(['page' => $this->t('websites.check_elsewhere')], ['page' => $entered]);
        }
        $thread = $this->discussions->find($address);
        if ($thread !== null) {
            $this->flash($this->t('websites.check_has_thread', ['title' => $thread->title]));
        } else {
            try {
                $this->flash($this->t('websites.check_ok', ['title' => $this->reader->read($site, $address)->title]));
            } catch (WebsiteException $e) {
                throw new ValidationException(['page' => $this->explain($e->problem)], ['page' => $entered]);
            }
        }
        $this->session()->flash('website_check', $address);
        return $this->redirectTo('admin.websites.edit', ['id' => $site->id], fragment: 'check');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $site = $this->websites->find($id) ?? $this->notFound();
        $this->websites->delete($site->id);
        $this->log->record($visitor, 'website_delete', 'website', $site->id, label: $site->title);
        $this->flash($this->t('websites.deleted', ['website' => $site->title]));
        return $this->redirectTo('admin.websites');
    }

    /** @return array{title: string, origins: list<string>, node_id: int, user_id: int, starts_early: bool, is_active: bool} */
    private function input(Request $request, ?Website $site): array
    {
        $title = Str::clean($request->string('title'));
        $member = Str::clean($request->string('member'));
        $nodeId = $request->int('node_id');
        $values = ['starts_early' => $request->bool('starts_early'), 'is_active' => $request->bool('is_active')];

        $errors = [];
        if ($title === '' || Str::length($title) > self::TITLE_LENGTH) {
            $errors['title'] = $this->t('websites.title_invalid', ['max' => self::TITLE_LENGTH]);
        }
        [$origins, $problem] = $this->origins($request->string('origins'), $site);
        if ($problem !== null) {
            $errors['origins'] = $problem;
        }
        $node = $this->nodes->tree()->get($nodeId);
        if ($node === null || $node->type !== NodeType::Forum) {
            $errors['node_id'] = $this->t('websites.forum_invalid');
        }
        $user = $member !== '' ? $this->users->findByUsername($member) : null;
        $author = $user !== null ? $this->members->visitor($user->id) : null;
        if ($user === null) {
            $errors['member'] = $this->t('websites.member_unknown');
        } elseif ($author === null) {
            $errors['member'] = $this->t('websites.problem_no_account');
        } elseif ($node !== null && !isset($errors['node_id']) && !$this->policy->canPostThread($author, $node)) {
            $errors['member'] = $this->t('websites.problem_not_allowed', ['member' => $user->username, 'forum' => $node->title]);
        }
        if ($errors !== [] || $user === null) {
            throw new ValidationException($errors, [...$values, 'title' => $title, 'origins' => $request->string('origins'), 'node_id' => $nodeId, 'member' => $member]);
        }
        return ['title' => $title, 'origins' => $origins, 'node_id' => $nodeId, 'user_id' => $user->id, ...$values];
    }

    /** @return array{list<string>, string|null} the addresses, and what is wrong with them */
    private function origins(string $entered, ?Website $site): array
    {
        $origins = [];
        foreach (preg_split('/[\s,]+/', trim($entered), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $origin = PageAddress::origin(str_contains($line, '://') ? $line : 'https://' . $line);
            if ($origin === null) {
                return [[], $this->t('websites.origin_invalid', ['address' => Str::limit($line, 100, '…')])];
            }
            $other = array_find($this->websites->all(), static fn (Website $w): bool => $w->id !== $site?->id && in_array($origin, $w->origins, true));
            if ($other !== null) {
                return [[], $this->t('websites.origin_taken', ['address' => $origin, 'website' => $other->title])];
            }
            $origins[] = $origin;
        }
        $origins = array_values(array_unique($origins));
        return match (true) {
            $origins === [] => [[], $this->t('websites.origins_required')],
            count($origins) > self::MOST_ADDRESSES => [[], $this->t('websites.origins_too_many', ['max' => self::MOST_ADDRESSES])],
            default => [$origins, null],
        };
    }

    private function explain(WebsiteProblem $problem): string
    {
        $details = $problem->details;
        if (($details['why'] ?? '') !== '') {
            $details['reason'] = $this->t('websites.why_' . $details['why'], ['status' => $details['status'] ?? '']);
        }
        return $this->t('websites.problem_' . $problem->kind, $details);
    }

    private function authorize(Visitor $visitor): void
    {
        $visitor->authorize(Permission::AdminSettings);
        if (!$visitor->isFullAdministrator()) {
            throw new ForbiddenException($this->t('websites.full_admins'));
        }
    }
}
