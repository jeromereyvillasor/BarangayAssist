<?php

namespace App\Services\Concerns;

/**
 * Resident-facing status history remarks for Phase 6. Interim, neutral
 * wording pending LGU confirmation (D4); it never mentions the AI service
 * or technical errors.
 */
final class PublicHistoryWording
{
    public const UNDER_REVIEW = 'Your concern is now under review.';

    public const ASSIGNED = 'Your concern has been assigned to the responsible office.';
}
