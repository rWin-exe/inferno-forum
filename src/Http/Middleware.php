<?php

declare(strict_types=1);

namespace Inferno\Http;

interface Middleware
{
    public function process(Request $request, Handler $next): Response;
}
