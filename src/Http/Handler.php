<?php

declare(strict_types=1);

namespace Inferno\Http;

interface Handler
{
    public function handle(Request $request): Response;
}
