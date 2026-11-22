<?php

/*
 * BarangayAssist application settings. Values that the LGU may tune are read
 * from .env; everything here is safe to commit.
 */
return [

    /*
     * The built React application (deploy/sync-frontend.sh copies frontend/dist into
     * backend/public). App\Http\Controllers\SpaController serves this file for
     * browser routes; without it, "/" shows the Laravel welcome page.
     */
    'spa' => [
        'index' => public_path('index.html'),
    ],

    /*
     * Security headers (App\Http\Middleware\SecurityHeaders). HSTS tells browsers to
     * use HTTPS only for max-age seconds: enable it only after HTTPS works on the
     * final domain. It is sent only on HTTPS responses.
     */
    'security' => [
        'hsts' => filter_var(env('SECURITY_HSTS', false), FILTER_VALIDATE_BOOL),
        'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
    ],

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
        // Public event requests (Phase 7), per IP address unless noted.
        'event_submit_max' => (int) env('EVENT_SUBMIT_MAX', 5),
        'event_submit_decay_minutes' => (int) env('EVENT_SUBMIT_DECAY_MINUTES', 10),
        'event_track_per_minute' => (int) env('EVENT_TRACK_PER_MINUTE', 10),
        // Failed tracking or update attempts allowed for one reference number before it is temporarily blocked.
        'event_track_failures' => (int) env('EVENT_TRACK_FAILURES', 5),
        'event_track_failure_decay_seconds' => (int) env('EVENT_TRACK_FAILURE_DECAY_SECONDS', 900),
        'event_resubmit_max' => (int) env('EVENT_RESUBMIT_MAX', 5),
        'event_resubmit_decay_minutes' => (int) env('EVENT_RESUBMIT_DECAY_MINUTES', 10),
    ],

    /*
     * Barangay event and activity requests (Phase 7). The event types, the
     * date limits, and the attendee limit are INTERIM values pending LGU
     * confirmation (approved decisions E3 and E5); they are not official LGU
     * policy. Requests are evaluated by authorized personnel only: approval is
     * never automatic.
     */
    'event_requests' => [
        'types' => [
            'Community assembly or meeting',
            'Sports or recreational activity',
            'Cultural, religious, or festival activity',
            'Clean-up or environmental activity',
            'Health, education, or outreach activity',
            'Fundraising or livelihood activity',
            'Other',
        ],
        'other_type' => 'Other',
        'min_lead_days' => (int) env('EVENT_MIN_LEAD_DAYS', 3),
        'max_advance_days' => (int) env('EVENT_MAX_ADVANCE_DAYS', 365),
        'max_attendees' => (int) env('EVENT_MAX_ATTENDEES', 100000),
        // Supporting documents (E4): optional, images re-encoded, PDFs stored as uploaded after checks.
        // Duplicate protection (E9): identical submissions are serialized with a cache
        // lock (database store on live), held across the duplicate check and the save.
        'duplicate_lock_seconds' => 10,
        'duplicate_lock_wait_seconds' => 5,
        'max_documents' => 3,
        'document_max_kb' => 5120,
        'document_mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
        'document_mimetypes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
    ],

    /*
     * AI-assisted concern classification (Phase 6). The AI only suggests a
     * category; the destination comes from the configured routing rules, and
     * authorized personnel confirm both.
     *
     * Providers: "anthropic" (Claude, App\Services\Ai\ClaudeClassifier) is used only with
     * AI_API_KEY set and AI_EXTERNAL_CALLS_ENABLED=true; AI_MODEL defaults to
     * claude-opus-5-5. "fake" exists only for automated tests (APP_ENV=testing). Any
     * other value means "not configured". External processing of resident text still
     * needs the LGU Data Protection Officer's approval before real use (D15).
     */
    'ai' => [
        'provider' => env('AI_PROVIDER') ?: null,
        'api_key' => env('AI_API_KEY') ?: null,
        'model' => env('AI_MODEL') ?: null,
        'base_url' => env('AI_BASE_URL') ?: null,
        // Explicit second switch (AI-2): no resident text is sent to an external AI service
        // unless this is true, even when a provider and key are set.
        'external_calls_enabled' => filter_var(env('AI_EXTERNAL_CALLS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 20),
        // Enforced by the Guzzle client given to the SDK (ClaudeClassifier::httpClient()); minimum 1 second each.
        'connect_timeout_seconds' => (int) env('AI_CONNECT_TIMEOUT_SECONDS', 5),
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
