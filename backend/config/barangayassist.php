<?php

/*
 * BarangayAssist application settings. Values that the LGU may tune are read
 * from .env; everything here is safe to commit.
 */
return [

    'uploads' => [
        // Private disk that stores resident attachments (see "uploads" in filesystems.php).
        'disk' => env('UPLOAD_DISK', 'uploads'),
        'max_kb' => (int) env('UPLOAD_MAX_KB', 5120),
        'max_dimension' => (int) env('UPLOAD_MAX_DIMENSION', 6000),
        'image_mimes' => ['jpg', 'jpeg', 'png', 'webp'],
        'image_mimetypes' => ['image/jpeg', 'image/png', 'image/webp'],
    ],

    'rate_limits' => [
        // Public concern submissions per IP address.
        'concern_submit_max' => (int) env('CONCERN_SUBMIT_MAX', 5),
        'concern_submit_decay_minutes' => (int) env('CONCERN_SUBMIT_DECAY_MINUTES', 10),
        // Public tracking lookups per IP address per minute.
        'concern_track_per_minute' => (int) env('CONCERN_TRACK_PER_MINUTE', 10),
        // Failed lookups allowed for one reference number before it is temporarily blocked.
        'concern_track_failures' => (int) env('CONCERN_TRACK_FAILURES', 5),
        'concern_track_failure_decay_seconds' => (int) env('CONCERN_TRACK_FAILURE_DECAY_SECONDS', 900),
    ],

];
