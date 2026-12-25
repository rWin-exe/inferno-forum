<?php

declare(strict_types=1);

namespace Inferno\Permission;

/**
 * Value of one permission for one group (globally or on a node).
 *
 * Absence of an entry means "inherit" (from the parent node, or from the
 * global value at the root). Resolution across a member's groups:
 * any Never wins; otherwise any Allow grants; otherwise denied.
 */
enum PermissionValue: int
{
    case Allow = 1;
    /** Removes an inherited Allow for this group only; other groups may still grant. */
    case Deny = 2;
    /** Absolute: no group and no child node can grant it back. */
    case Never = 3;
}
