<?php

namespace App\Services\EventRequests;

use App\Models\EventRequest;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Duplicate prevention (E9): a request is refused when an open request
 * (Submitted, For Review, or For Revision) already has the same mobile
 * number, proposed date, and title (ignoring case and surrounding spaces).
 * The existing reference number is never revealed.
 *
 * check() alone cannot stop identical requests sent at the same instant, so
 * callers run the check and their save inside exclusively(): a cache lock
 * (the database store on live) keyed on the same three values. Only requests
 * with the same key wait for each other; the lock is released after the save
 * has committed, and also when anything fails.
 */
class EventRequestDuplicateGuard
{
    public const MESSAGE = 'An open event suggestion with this title and date already exists for this mobile number. Track it with the reference number you received.';

    public const BUSY_MESSAGE = 'An identical event suggestion is being submitted right now. Wait a moment, then try again or track the suggestion with its reference number.';

    /**
     * @param  string  $contactNumber  normalized mobile number
     *
     * @throws ValidationException
     */
    public function check(string $contactNumber, string $proposedDate, string $title, ?int $exceptId = null): void
    {
        $duplicate = EventRequest::query()
            ->whereIn('status', EventRequest::OPEN_STATUSES)
            ->where('contact_number', $contactNumber)
            ->whereDate('proposed_date', $proposedDate)
            ->whereRaw('LOWER(TRIM(event_title)) = ?', [mb_strtolower(trim($title))])
            ->when($exceptId !== null, fn ($q) => $q->where('event_request_id', '!=', $exceptId))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages(['event_title' => self::MESSAGE]);
        }
    }

    /**
     * Runs $callback while holding the lock for these values. The callback must
     * contain both the duplicate check and the complete save (including its
     * transaction), so the lock is released only after the save has committed.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws ConflictHttpException when an identical request holds the lock for too long
     */
    public function exclusively(string $contactNumber, string $proposedDate, string $title, Closure $callback): mixed
    {
        $config = config('barangayassist.event_requests');

        try {
            // block() releases the lock in a finally clause, whether the callback returns or throws.
            return Cache::lock(self::lockKey($contactNumber, $proposedDate, $title), (int) $config['duplicate_lock_seconds'])
                ->block((int) $config['duplicate_lock_wait_seconds'], $callback);
        } catch (LockTimeoutException) {
            throw new ConflictHttpException(self::BUSY_MESSAGE);
        }
    }

    /** The lock key: the same normalized values the duplicate check compares. */
    public static function lockKey(string $contactNumber, string $proposedDate, string $title): string
    {
        return 'event-request-submit:'.sha1(implode('|', [$contactNumber, $proposedDate, mb_strtolower(trim($title))]));
    }
}
