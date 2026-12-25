<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\Visitor;
use Inferno\Extension\ExtensionException;
use Inferno\Extension\ExtensionManager;
use Inferno\Extension\ExtensionProblem;
use Inferno\Extension\ExtensionRegistry;
use Inferno\Extension\Manifest;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Kernel\Paths;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * Extensions run code on the server, so like webhooks and API keys they are
 * managed by full administrators only. Their files are put on the server by
 * whoever runs it; nothing here uploads code.
 */
#[RouteGroup(prefix: '/admin/extensions', name: 'admin.extensions', middleware: [RequireAdmin::class])]
final class ExtensionAdminController extends Controller
{
    private const array ACTIONS = ['install', 'update', 'enable', 'disable', 'uninstall'];

    public function __construct(
        private readonly ExtensionManager $manager,
        private readonly ExtensionRegistry $registry,
        private readonly PrivilegeGuard $privileges,
        private readonly AdminLog $log,
        private readonly Translator $translator,
        private readonly Paths $paths,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $this->authorize($visitor);
        $root = $this->registry->root();
        $base = rtrim($this->paths->base(), '/') . '/';
        return $this->render('admin/extensions', [
            'section' => 'extensions',
            'extensions' => $this->manager->list(),
            'safeMode' => $this->registry->isSafeMode(),
            'settingsFile' => $this->paths->relative($this->paths->localConfig),
            // Shown relative to the installation directory where it is inside it.
            'directory' => str_starts_with($root, $base) ? substr($root, strlen($base)) : $root,
            'problem' => fn (?ExtensionProblem $p): string => $p?->message($this->translator) ?? '',
        ]);
    }

    #[Post('/{vendor}/{name}/{action:alpha}', name: '.action')]
    public function act(Visitor $visitor, string $vendor, string $name, string $action): Response
    {
        $this->authorize($visitor);
        $id = $vendor . '/' . $name;
        if (!Manifest::isValidId($id) || !in_array($action, self::ACTIONS, true)) {
            $this->notFound();
        }
        $label = $this->manager->status($id)->name();
        $version = null;
        try {
            if ($action === 'install') {
                $version = $this->manager->install($id)->version;
            } elseif ($action === 'update') {
                $version = $this->manager->update($id)->version;
            } elseif ($action === 'enable') {
                $this->manager->enable($id);
            } elseif ($action === 'disable') {
                $this->manager->disable($id);
            } else {
                $this->manager->uninstall($id);
            }
        } catch (ExtensionException $e) {
            $this->flash($e->problem->message($this->translator), 'error');
            return $this->redirectTo('admin.extensions');
        }
        $this->log->record($visitor, 'extension_' . $action, 'extension', 0, array_filter(['id' => $id, 'version' => $version]), label: $label);
        $this->flash($this->t('extensions.done.' . $action, ['name' => $label, 'version' => (string) $version]));
        return $this->redirectTo('admin.extensions');
    }

    private function authorize(Visitor $visitor): void
    {
        $visitor->authorize(Permission::AdminSettings);
        if (!$this->privileges->isFullAdministrator($visitor)) {
            throw new ForbiddenException($this->t('extensions.full_admins'));
        }
    }
}
