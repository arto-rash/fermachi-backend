<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Upload disk
    |--------------------------------------------------------------------------
    |
    | Filesystem disk used for user-uploaded images (listing photos, etc.).
    |
    | - "public" (default): stores on the server's local disk under
    |   storage/app/public and serves it via the public/storage symlink.
    |   Requires `php artisan storage:link` once (add it to your deploy script).
    |   No cloud account needed.
    |
    | - "s3": stores on Amazon S3 or any S3-compatible service (DigitalOcean
    |   Spaces, Cloudflare R2, MinIO). Set UPLOAD_DISK=s3 and the AWS_* env vars,
    |   and run `composer require league/flysystem-aws-s3-v3`.
    |
    */
    'disk' => env('UPLOAD_DISK', 'public'),

    // Max image upload size in kilobytes.
    'max_kb' => (int) env('UPLOAD_MAX_KB', 5120),

    // Max VIDEO upload size in kilobytes (one short product clip per listing).
    // Videos are far bigger than photos, so the web-server body limit
    // (nginx client_max_body_size + public/.user.ini) must allow at least this.
    'video_max_kb' => (int) env('UPLOAD_VIDEO_MAX_KB', 51200),
];
