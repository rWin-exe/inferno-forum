<?php

declare(strict_types=1);

/*
 * Where the board keeps the files it is given: attachments and their
 * thumbnails, avatars, logos, the site icon and the board's stylesheets.
 * Override in config/local.php.
 *
 * "local" keeps them on this server: storage/attachments, public/data/avatars
 * and public/data/appearance. It needs nothing and suits a single server.
 *
 * "s3" keeps them in a bucket of S3-compatible object storage (AWS S3,
 * Cloudflare R2, Backblaze B2, Wasabi, DigitalOcean Spaces, Hetzner, MinIO,
 * Garage, Ceph, …), shared by every web server. The bucket stays private:
 * the board fetches files from it and sends them on. Move existing files
 * into the bucket with `bin/inferno storage:copy` before switching (see
 * docs/DEPLOYMENT.md, "Files in a bucket").
 */
return [
    'driver' => 'local',
    's3' => [
        // The service's address, for example https://s3.eu-central-1.amazonaws.com,
        // https://<account id>.r2.cloudflarestorage.com or http://10.0.0.7:9000.
        'endpoint' => '',
        // The region the bucket is in; services without regions accept us-east-1
        // (Cloudflare R2 expects "auto").
        'region' => 'us-east-1',
        'bucket' => '',
        // An access key that may read, write and delete objects in the bucket.
        'key' => '',
        'secret' => '',
        // Only for temporary credentials.
        'session_token' => '',
        // Objects are stored under this prefix ("forum/" or empty), so several
        // boards can share a bucket.
        'prefix' => '',
        // true: https://endpoint/bucket/key, which every service understands.
        // false: https://bucket.endpoint/key (AWS S3 prefers this).
        'path_style' => true,
        // Seconds an upload or download may take in all.
        'timeout' => 60,
        // A certificate authority for services with certificates of their own
        // (a path to a PEM file); certificates are always checked.
        'ca_file' => '',
    ],
];
