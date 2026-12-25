<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Override;

/**
 * Makes a member a full administrator, from the server: for a board whose
 * administrators locked themselves out (the Admin control panel refuses the
 * changes that would do it, but a board may have been changed in the
 * database, or every administrator account lost).
 *
 * The member joins the Administrators group, and that group gets back the
 * rights to open the Admin control panel and manage groups if they were
 * taken away. What can still stand in the way is reported, not changed: a
 * "Never" set on another of the member's groups, or two-step verification
 * the board requires of staff.
 */
#[AsCommand(
    name: 'admin:grant',
    description: 'Make a member a full administrator (for a board whose administrators are locked out)',
    usage: 'admin:grant <username> [--yes]',
)]
final class AdminGrantCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly Connection $db,
        private readonly PermissionService $permissions,
        private readonly Settings $settings,
        private readonly Logger $logger,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $name = (string) $input->argument(0);
        if ($name === '') {
            $output->error('Usage: bin/inferno admin:grant <username>');
            return self::FAILURE;
        }
        $user = $this->users->findByUsername($name);
        if ($user === null) {
            $output->error("No member is called \"{$name}\".");
            return self::FAILURE;
        }
        if ($user->state !== UserState::Valid) {
            $output->error("{$user->username}'s account is not active ({$user->state->value}). Activate it first, or choose another member.");
            return self::FAILURE;
        }
        if (!$input->flag('yes') && $input->isInteractive()
            && !in_array(strtolower($input->ask("Make {$user->username} a full administrator? [y/N]", 'n')), ['y', 'yes'], true)) {
            $output->line('Nothing changed.');
            return self::SUCCESS;
        }

        $admins = SystemGroup::Administrator->value;
        $secondary = array_values(array_diff($user->groupIds, [$user->primaryGroupId]));
        if (!in_array($admins, $user->groupIds, true)) {
            $secondary[] = $admins;
        }
        $this->users->setGroups($user->id, $user->primaryGroupId, $secondary);

        // The Administrators group can always open the Admin control panel and manage groups.
        $entries = $this->permissions->entries($admins);
        if (($entries[Permission::AdminAccess->value] ?? null) !== PermissionValue::Allow || ($entries[Permission::AdminGroups->value] ?? null) !== PermissionValue::Allow) {
            $entries[Permission::AdminAccess->value] = PermissionValue::Allow;
            $entries[Permission::AdminGroups->value] = PermissionValue::Allow;
            $this->permissions->saveEntries($admins, 0, $entries);
            $output->line('The Administrators group had lost the right to open the Admin control panel or to manage groups; it has them again.');
        }
        $this->db->update('users', ['is_staff' => true], ['id' => $user->id]);
        $this->permissions->rebuildAll();
        $this->logger->warning("Member {$user->id} was made a full administrator from the command line.");

        $refreshed = $this->users->find($user->id) ?? $user;
        if (!$this->permissions->globalRightsOf($refreshed->groupIds)->has(Permission::AdminAccess)) {
            $blocking = $this->db->column(
                'SELECT g.title FROM permission_entries e JOIN user_groups g ON g.id = e.group_id
                 WHERE e.node_id = 0 AND e.permission = ? AND e.value = ? AND e.group_id IN (?) ORDER BY g.title',
                [Permission::AdminAccess->value, PermissionValue::Never->value, $refreshed->groupIds],
            );
            $output->error("{$user->username} is in the Administrators group, but \"Never\" for opening the Admin control panel on these groups still keeps them out: "
                . implode(', ', array_map(strval(...), $blocking)) . '. Remove the member from those groups, or change that permission.');
            return self::FAILURE;
        }
        $output->success("{$user->username} is a full administrator now.");
        if ($this->settings->bool(Setting::StaffTwoStep) && !$refreshed->hasTwoFactor) {
            $output->line('The board requires two-step verification for staff: the administrator rights wait until they set it up on their account\'s security page.');
        }
        return self::SUCCESS;
    }
}
