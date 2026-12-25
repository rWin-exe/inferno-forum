<?php

declare(strict_types=1);

namespace Inferno\Search;

/** Which texts a search looks at. */
enum SearchScope: string
{
    /** Every post, and the titles. */
    case Posts = 'posts';
    /** The first posts of threads, and their titles. */
    case Threads = 'threads';
    case Titles = 'titles';
}
