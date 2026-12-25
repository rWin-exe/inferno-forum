<?php

declare(strict_types=1);

namespace Inferno\Permission;

enum Scope
{
    /** Applies board-wide. */
    case Global;
    /** Can differ per forum node, inheriting down the tree. */
    case Node;
}
