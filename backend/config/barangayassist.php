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

    /*
     * AI-assisted concern classification (Phase 6). The AI only suggests a
     * category; the destination comes from the configured routing rules, and
     * authorized personnel confirm both.
     *
     * No external provider is connected yet: the provider choice and external
     * processing await LGU/DPO approval. "fake" exists only for automated tests
     * (APP_ENV=testing); any other value means "not configured".
     */
    'ai' => [
        'provider' => env('AI_PROVIDER') ?: null,
        'api_key' => env('AI_API_KEY') ?: null,
        'model' => env('AI_MODEL') ?: null,
        'base_url' => env('AI_BASE_URL') ?: null,
        'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 20),
        'connect_timeout_seconds' => 5,
        // Total attempts per analysis, including the first. Only service errors are retried.
        'max_attempts' => (int) env('AI_MAX_ATTEMPTS', 2),
        // Matches the 5,000-character limit on resident descriptions.
        'max_input_chars' => (int) env('AI_MAX_INPUT_CHARS', 5000),
        // Suggestions below this self-reported confidence are shown with an uncertainty warning.
        'low_certainty_threshold' => (float) env('AI_LOW_CERTAINTY_THRESHOLD', 0.6),
        // Stored analyses per concern, including re-analysis requests.
        'max_analyses_per_concern' => 3,
    ],

];
