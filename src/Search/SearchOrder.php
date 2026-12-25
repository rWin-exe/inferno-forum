<?php

declare(strict_types=1);

namespace Inferno\Search;

enum SearchOrder: string
{
    case Relevance = 'relevance';
    case Newest = 'date';
}
