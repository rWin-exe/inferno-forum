<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionSet;
use Inferno\Session\Session;
use Inferno\Support\Value;
use Inferno\User\SystemGroup;
use Inferno\User\User;

/**
 * The current visitor: an optional member, the permissions in effect for
 * this request, and the session.
 */
final class Visitor
{
    public function __construct(
        public readonly ?User $user,
        public readonly PermissionSet $permissions,
        public readonly Session $session,
        public readonly string $ip = '',
        /** A staff member without two-step verification on a board that requires it: their staff rights wait. */
        public readonly bool $staffRightsWaiting = false,
        /** An administrator looking at the board as this group sees it (read-only); null otherwise. */
        public readonly ?string $viewingAs = null,
    ) {
    }

    public bool $isGuest {
        get => $this->user === null;
    }

    public int $id {
        get => $this->user->id ?? 0;
    }

    public string $username {
        get => $this->user->username ?? '';
    }

    public function can(Permission $permission, ?int $nodeId = null): bool
    {
        return $this->permissions->has($permission, $nodeId);
    }

    public function canInAnyNode(Permission $permission): bool
    {
        return $this->permissions->hasInAnyNode($permission);
    }

    /**
     * @throws LoginRequiredException|ForbiddenException
     */
    public function authorize(Permission $permission, ?int $nodeId = null): void
    {
        if (!$this->can($permission, $nodeId)) {
            throw $this->isGuest ? new LoginRequiredException() : new ForbiddenException();
        }
    }

    /** @throws LoginRequiredException */
    public function requireMember(): User
    {
        return $this->user ?? throw new LoginRequiredException();
    }

    /**
     * The colour scheme to show: "auto" (the system's), "light" or "dark".
     * Whoever has not chosen gets the board's default ($default). Every
     * account starts with "auto", so a choice of the system's scheme is
     * stored as "system".
     */
    public function theme(string $default = 'auto'): string
    {
        return match ($choice = $this->themeChoice()) {
            'board' => in_array($default, ['auto', 'light', 'dark'], true) ? $default : 'auto',
            default => $choice,
        };
    }

    /** The visitor's own choice: "board" (none yet), "auto", "light" or "dark". */
    public function themeChoice(): string
    {
        $stored = $this->user->theme ?? Value::string($this->session->get('theme'));
        return match ($stored) {
            'light', 'dark' => $stored,
            'system' => 'auto',
            default => 'board',
        };
    }

    /** How a choice of themeChoice() is stored. */
    public static function storedTheme(string $choice): string
    {
        return match ($choice) {
            'light', 'dark' => $choice,
            'auto' => 'system',
            default => 'auto',
        };
    }

    /** A member of the Administrators group, who may use every part of the Admin control panel. */
    public function isFullAdministrator(): bool
    {
        return $this->user !== null && in_array(SystemGroup::Administrator->value, $this->user->groupIds, true);
    }

    public function isModerator(): bool
    {
        return $this->can(Permission::ModHandleReports) || $this->can(Permission::ModApproveRegistrations) || $this->can(Permission::ModHandleContact)
            || $this->canInAnyNode(Permission::ModApprove);
    }
}
