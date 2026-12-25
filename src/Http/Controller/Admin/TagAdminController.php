<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Forum\TagService;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * Tags: correcting, merging and removing them, by administrators who may
 * manage forums.
 */
#[RouteGroup(prefix: '/admin/tags', name: 'admin.tags', middleware: [RequireAdmin::class])]
final class TagAdminController extends Controller
{
    private const int PER_PAGE = 50;

    public function __construct(
        private readonly TagService $tags,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $search = mb_substr($request->string('q'), 0, TagService::MAX_LENGTH);
        $page = $request->page();
        $result = $this->tags->adminList($search, $page, self::PER_PAGE);
        return $this->render('admin/tags', [
            'section' => 'tags',
            'search' => $search,
            'rows' => $result['rows'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
        ]);
    }

    #[Post('/{id:int}/rename', name: '.rename')]
    public function rename(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $tag = $this->tags->find($id) ?? $this->notFound();
        $result = $this->tags->rename($tag, $request->string('name'));
        $merged = $result->id !== $tag->id;
        $this->log->record($visitor, $merged ? 'tag_merge' : 'tag_rename', 'tag', $result->id, changes: [Changes::one('name', $tag->name, $result->name)], label: $result->name);
        $this->flash($this->t($merged ? 'admin.tag_merged' : 'admin.tag_renamed', ['tag' => $result->name]));
        return $this->safeRedirect($request->string('return'), $this->url('admin.tags'));
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $tag = $this->tags->find($id) ?? $this->notFound();
        $this->tags->delete($tag);
        $this->log->record($visitor, 'tag_delete', 'tag', $tag->id, label: $tag->name);
        $this->flash($this->t('admin.tag_deleted'));
        return $this->safeRedirect($request->string('return'), $this->url('admin.tags'));
    }
}
