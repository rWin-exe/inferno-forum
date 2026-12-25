<?php

declare(strict_types=1);

namespace Inferno\Forum;

enum NodeType: string
{
    /** Groups forums on the index; holds no threads itself. */
    case Category = 'category';
    case Forum = 'forum';
    /** Points to an external or internal URL. */
    case Link = 'link';
}
