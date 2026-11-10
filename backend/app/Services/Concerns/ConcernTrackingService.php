<?php

namespace App\Services\Concerns;

use App\Models\Concern;
use App\Services\ReferenceNumberService;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resident tracking (research FR 10): a concern is shown only when both the
 * reference number and the contact number used at submission match.
 *
 * - An unknown reference and a wrong contact number produce the same 404.
 * - Failed lookups are limited per reference number, so one reference
 *   cannot be brute-forced with many phone numbers (the route also limits
 *   lookups per IP address).
 */
class ConcernTrackingService
{
    public const NOT_FOUND_MESSAGE = 'No concern matches that reference number and mobile number. Check both and try again.';

    public function find(string $referenceInput, string $contactInput): Concern
    {
        $reference = ReferenceNumberService::normalize($referenceInput);
        $limits = config('barangayassist.rate_limits');
        $key = 'concern-track-failures:'.$reference;

        if (RateLimiter::tooManyAttempts($key, $limits['concern_track_failures'])) {
            $seconds = RateLimiter::availableIn($key);

            throw new HttpException(429, 'Too many unsuccessful attempts for this reference number. Try again in '.ceil($seconds / 60).' minutes.', null, ['Retry-After' => $seconds]);
        }

        $concern = preg_match(ReferenceNumberService::CONCERN_PATTERN, $reference) === 1
            ? Concern::where('reference_no', $reference)->first()
            : null;

        $contact = PhoneNumber::normalize($contactInput);
        $matches = $concern !== null && $contact !== null && hash_equals($concern->contact_number, $contact);

        if (! $matches) {
            RateLimiter::hit($key, $limits['concern_track_failure_decay_seconds']);

            throw new NotFoundHttpException(self::NOT_FOUND_MESSAGE);
        }

        RateLimiter::clear($key);

        return $concern->load([
            'barangay:barangay_id,barangay_name',
            'category:category_id,category_name',
            'office:office_id,office_name',
            'statusHistory' => fn ($query) => $query->where('is_public', true),
        ]);
    }
}
