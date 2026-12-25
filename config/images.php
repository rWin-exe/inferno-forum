<?php

declare(strict_types=1);

return [
    // Images that members embed from other sites are fetched and served by the
    // board (Admin → Settings → Posting & spam decides whether). Fetched images and
    // failures are kept here; boards on several servers may share the directory.
    // Relative to the installation directory.
    'proxy_path' => 'storage/image-proxy',
    // The most the image cache may take on disk, in megabytes. The images
    // fetched longest ago are removed first.
    'proxy_cache_mb' => 1024,
    // The proxy fetches only from addresses on the public internet. Boards that
    // embed images from their own network can allow private networks here
    // (10/8, 172.16/12, 192.168/16, 100.64/10, fc00::/7) and names such as
    // files.corp; loopback and link-local addresses stay refused.
    'allow_private_addresses' => false,
];
