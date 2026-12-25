<?php

declare(strict_types=1);

namespace Inferno\Routing\Attribute;

use Attribute;

/**
 * Marks a page that guests may be served from the page cache: one that
 * shows every guest the same, apart from the form token and the script
 * nonce, which are put in afresh for each request (see GuestPageCache).
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class CacheForGuests
{
}
