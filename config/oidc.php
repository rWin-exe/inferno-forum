<?php

declare(strict_types=1);

return [
    // Sign-in providers (Admin → Sign-in providers) are reached at addresses on the
    // public internet only, over HTTPS. Boards whose provider runs on their own
    // network (an intranet Keycloak, say) can allow private networks here
    // (10/8, 172.16/12, 192.168/16, 100.64/10, fc00::/7); plain HTTP is then
    // accepted for those addresses too. Loopback and link-local addresses stay refused.
    'allow_private_addresses' => false,
];
