<?php

return [
    // Domains are managed in the app (admins add and verify them); the APP_URL host is the default one.
    // PRIMARY_DOMAIN / SECONDARY_DOMAIN of earlier deployments are read once, by the domains migration, which turns them into domains.
    'legacy_domains' => ['primary' => env('PRIMARY_DOMAIN'), 'secondary' => env('SECONDARY_DOMAIN')],
    'image_scheme' => env('IMAGE_SCHEME', 'https'),

    'registration_enabled' => (bool) env('REGISTRATION_ENABLED', false),

    // Optional cap on a single upload, in KB, below what PHP allows (see UploadStorage::maxFileBytes); empty means PHP's limit.
    // The web server's body size limit (nginx client_max_body_size) must be at least post_max_size.
    'upload_max_file_kb' => env('UPLOAD_MAX_FILE_KB') ? (int) env('UPLOAD_MAX_FILE_KB') : null,
    'upload_quota_bytes' => (int) env('UPLOAD_QUOTA_BYTES', 524288000),
    // ffmpeg takes the thumbnail of uploaded videos; without it videos simply have no thumbnail
    'ffmpeg_binary' => env('FFMPEG_BINARY', 'ffmpeg'),

    // Consecutive failed hourly probes (domains:reverify) before a custom domain is flagged misconfigured
    'domain_failure_threshold' => 3,

    // Seconds a check of a domain waits for another check of the same domain to finish (each swaps the domain's token)
    'domain_check_wait' => 15,

    'languages' => ['en' => 'English', 'hu' => 'Magyar'],
    'default_share_lang' => 'en',
];
