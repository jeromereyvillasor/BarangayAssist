<?php

namespace Tests\Feature\EventRequests;

use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Models\EventRequestHistory;
use App\Services\EventRequests\EventRequestDuplicateGuard;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Admin\AdminTestCase;

/**
 * The duplicate lock that closes the race between identical submissions sent at
 * the same instant (CP4 fix). Real concurrency is tested on MySQL separately;
 * these tests cover the lock key, waiting, release on every path, and scope.
 */
class EventRequestDuplicateLockTest extends AdminTestCase
{
    use EventRequestTestHelpers;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = today()->addDays(10)->toDateString();
        // Fail fast instead of waiting the configured 5 seconds.
        config(['barangayassist.event_requests.duplicate_lock_wait_seconds' => 0]);
    }

    private function holdLock(string $title, ?string $date = null, string $phone = self::PHONE_NORMALIZED): Lock
    {
        $lock = Cache::lock(EventRequestDuplicateGuard::lockKey($phone, $date ?? $this->date, $title), 10);
        $this->assertTrue((bool) $lock->get(), 'test could take the lock');

        return $lock;
    }

    private function assertLockFree(string $title, ?string $date = null, string $phone = self::PHONE_NORMALIZED): void
    {
        $lock = Cache::lock(EventRequestDuplicateGuard::lockKey($phone, $date ?? $this->date, $title), 10);
        $this->assertTrue((bool) $lock->get(), 'the lock was released');
        $lock->release();
    }

    public function test_lock_key_uses_the_normalized_duplicate_values(): void
    {
        $key = EventRequestDuplicateGuard::lockKey(self::PHONE_NORMALIZED, $this->date, 'Barangay Youth Basketball League');

        $this->assertSame($key, EventRequestDuplicateGuard::lockKey(self::PHONE_NORMALIZED, $this->date, '  barangay youth BASKETBALL league '));
        $this->assertStringStartsWith('event-request-submit:', $key);
        $this->assertNotSame($key, EventRequestDuplicateGuard::lockKey('09181234567', $this->date, 'Barangay Youth Basketball League'));
        $this->assertNotSame($key, EventRequestDuplicateGuard::lockKey(self::PHONE_NORMALIZED, today()->addDays(11)->toDateString(), 'Barangay Youth Basketball League'));
        $this->assertNotSame($key, EventRequestDuplicateGuard::lockKey(self::PHONE_NORMALIZED, $this->date, 'Barangay Youth Volleyball League'));
    }

    public function test_an_identical_submission_waits_for_the_lock_and_is_refused_when_it_stays_busy(): void
    {
        $lock = $this->holdLock('Barangay Youth Basketball League');

        // Submitted with a different spelling of the same mobile number: the key uses the normalized number.
        $this->submitEventRequest(['contact_number' => '0917-123-4567'])
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', EventRequestDuplicateGuard::BUSY_MESSAGE);
        $this->assertSame(0, EventRequest::count());

        $lock->release();
        $this->submitEventRequest()->assertCreated();
    }

    public function test_unrelated_submissions_are_not_blocked(): void
    {
        $this->holdLock('Barangay Youth Basketball League');

        $this->submitEventRequest(['event_title' => 'Barangay Youth Volleyball League'])->assertCreated();
        $this->submitEventRequest(['proposed_date' => today()->addDays(11)->toDateString()])->assertCreated();
        $this->submitEventRequest(['contact_number' => '09181234567'])->assertCreated();
        $this->assertSame(3, EventRequest::count());
    }

    public function test_the_lock_is_released_after_success_duplicate_refusal_and_failed_documents(): void
    {
        $this->submitEventRequest()->assertCreated();
        $this->assertLockFree('Barangay Youth Basketball League');

        $this->submitEventRequest()->assertUnprocessable()->assertJsonValidationErrors(['event_title' => EventRequestDuplicateGuard::MESSAGE]);
        $this->assertLockFree('Barangay Youth Basketball League');

        $this->submitEventRequest(['event_title' => 'Event with an unsafe document'], [$this->image(), $this->pdf('script.pdf', "%PDF-1.4\n<< /S /JavaScript /JS (x) >>\n%%EOF\n")])
            ->assertUnprocessable()->assertJsonValidationErrors('documents.1');
        $this->assertLockFree('Event with an unsafe document');

        $this->assertSame([1, 1, 0], [EventRequest::count(), EventRequestHistory::count(), EventRequestAttachment::count()]);
        $this->assertSame([], $this->uploadsDisk()->allFiles());
    }

    public function test_an_update_that_changes_title_or_date_takes_the_lock_for_the_new_values(): void
    {
        $eventRequest = $this->submitted();
        $this->returnForRevision($eventRequest);
        $newDate = today()->addDays(20)->toDateString();
        $lock = $this->holdLock('Barangay Youth Basketball League', $newDate);

        $this->resubmit($eventRequest, ['response_note' => 'Moving the event to a later date.', 'proposed_date' => $newDate])
            ->assertStatus(409)
            ->assertJsonPath('message', EventRequestDuplicateGuard::BUSY_MESSAGE);
        $this->assertSame('for_revision', $eventRequest->fresh()->status);

        // An update that keeps the title and date takes no lock.
        $this->resubmit($eventRequest, ['response_note' => 'Only adding the expected number of players.', 'expected_attendees' => 150])->assertOk();
        $this->assertSame('for_review', $eventRequest->fresh()->status);
        $lock->release();
    }

    public function test_the_update_lock_is_released_after_success_and_after_a_refused_update(): void
    {
        $eventRequest = $this->submitted();
        $this->returnForRevision($eventRequest);

        $this->resubmit($eventRequest, ['response_note' => 'Renaming and ending too early.', 'event_title' => 'Barangay Youth Sports Festival', 'proposed_end_time' => '07:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('proposed_end_time');
        $this->assertLockFree('Barangay Youth Sports Festival');

        $this->resubmit($eventRequest, ['response_note' => 'Renamed the event as asked.', 'event_title' => 'Barangay Youth Sports Festival'])->assertOk();
        $this->assertLockFree('Barangay Youth Sports Festival');
        $this->assertSame('Barangay Youth Sports Festival', $eventRequest->fresh()->event_title);
    }
}
