<?php

namespace App\Services\EventRequests;

use App\Models\EventRequest;
use App\Services\ReferenceNumberService;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Requester access to an event request (research FR 128): the request is
 * found only when both the reference number and the mobile number used at
 * submission match.
 *
 * - An unknown reference and a wrong mobile number produce the same 404.
 * - Failed attempts (tracking and updates together) are limited per
 *   reference number, so one reference cannot be brute-forced with many
 *   mobile numbers; the routes also limit requests per IP address.
 */
class EventRequestTrackingService
{
    public const NOT_FOUND_MESSAGE = 'No event suggestion matches that reference number and mobile number. Check both and try again.';

    /** Relations PublicEventRequestResource reads. */
    public const PUBLIC_RELATIONS = ['barangay:barangay_id,barangay_name', 'attachments', 'publicHistory'];

    /** The verified request with what the public view needs. */
    public function find(string $referenceInput, string $contactInput): EventRequest
    {
        return $this->verify($referenceInput, $contactInput)->load(self::PUBLIC_RELATIONS);
    }

    /** Checks the reference number and mobile number, counting failures per reference. */
    public function verify(string $referenceInput, string $contactInput): EventRequest
    {
        $reference = ReferenceNumberService::normalize($referenceInput);
        $limits = config('barangayassist.rate_limits');
        $key = 'event-track-failures:'.$reference;

        if (RateLimiter::tooManyAttempts($key, $limits['event_track_failures'])) {
            $seconds = RateLimiter::availableIn($key);

            throw new HttpException(429, 'Too many unsuccessful attempts for this reference number. Try again in '.ceil($seconds / 60).' minutes.', null, ['Retry-After' => $seconds]);
        }

        $eventRequest = preg_match(ReferenceNumberService::EVENT_REQUEST_PATTERN, $reference) === 1
            ? EventRequest::where('reference_no', $reference)->first()
            : null;

        $contact = PhoneNumber::normalize($contactInput);
        $matches = $eventRequest !== null && $contact !== null && hash_equals($eventRequest->contact_number, $contact);

        if (! $matches) {
            RateLimiter::hit($key, $limits['event_track_failure_decay_seconds']);

            throw new NotFoundHttpException(self::NOT_FOUND_MESSAGE);
        }

        RateLimiter::clear($key);

        return $eventRequest;
    }
}
