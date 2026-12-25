<?php

declare(strict_types=1);

namespace Inferno\Media;

/** Why nothing came of asking another site, for pages that explain it in the reader's language. */
enum FetchFailure: string
{
    case NoCurl = 'no_curl';
    case Slow = 'slow';
    case Redirects = 'redirects';
    case Status = 'status';
    case Type = 'type';
    case Refused = 'refused';
    case Port = 'port';
    case UnknownName = 'name';
    case Unreachable = 'unreachable';
}
