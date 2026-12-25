<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminSearch;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;

/** The search box of the Admin control panel, and its results. */
final class AdminSearchController extends Controller
{
    public function __construct(private readonly AdminSearch $search)
    {
    }

    #[Get('/admin/search', name: 'admin.search', middleware: [RequireAdmin::class])]
    public function search(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminAccess);
        $query = trim($request->string('q'));
        $results = $this->search->search($visitor, $query);
        // Exactly one place found: go there.
        $all = array_merge(...array_values($results));
        if (count($all) === 1 && $request->string('go') === '1') {
            return $this->redirect($all[0]['url']);
        }
        return $this->render('admin/search', [
            'section' => 'search',
            'query' => $query,
            'results' => $results,
        ]);
    }
}
