<?php

namespace Tests\Feature\EventRequests;

use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Models\EventRequestHistory;
use App\Services\EventRequests\EventRequestDuplicateGuard;
use App\Services\EventRequests\EventRequestResubmissionService;
use Tests\Feature\Admin\AdminTestCase;

/**
 * The requester's update to a request returned For Revision (E2).
 */
class EventRequestResubmissionTest extends AdminTestCase
{
    use EventRequestTestHelpers;

    private EventRequest $eventRequest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eventRequest = $this->submitted();
        $this->returnForRevision($this->eventRequest);
    }

    private function latestHistory(): EventRequestHistory
    {
        return EventRequestHistory::orderByDesc('history_id')->first();
    }

    public function test_update_returns_the_request_to_review_with_a_change_summary(): void
    {
        $newDate = today()->addDays(20)->toDateString();
        $oldDate = $this->eventRequest->proposed_date->toDateString();

        $this->resubmit($this->eventRequest, [
            'response_note' => 'Moved to a later date and expected more players.',
            'proposed_date' => $newDate,
            'expected_attendees' => 150,
            'proposed_end_time' => '18:00',
            'purpose' => 'A two-day basketball league for the youth of Purok 3, now including a skills clinic.',
            'contact_email' => 'new.organizer@example.test',
            'event_title' => 'Barangay Youth Basketball League',
        ], [$this->pdf()])
            ->assertOk()
            ->assertJsonPath('data.status', 'for_review')
            ->assertJsonPath('data.can_resubmit', false)
            ->assertJsonPath('data.proposed_date', $newDate)
            ->assertJsonPath('data.timeline.2.decision', 'resubmitted');

        $fresh = $this->eventRequest->fresh();
        $this->assertSame([$newDate, 150, '18:00:00', 'new.organizer@example.test'], [$fresh->proposed_date->toDateString(), $fresh->expected_attendees, $fresh->proposed_end_time, $fresh->contact_email]);
        $this->assertSame(1, EventRequestAttachment::count());

        $history = $this->latestHistory();
        $this->assertSame(['resubmitted', 'for_revision', 'for_review', null, true], [$history->decision, $history->previous_status, $history->new_status, $history->reviewed_by, $history->is_public]);
        $this->assertSame(
            "Requester response: Moved to a later date and expected more players.\nChanges: Purpose and justification updated; Proposed date: {$oldDate} → {$newDate}; End time: 17:00 → 18:00; Expected attendees: 120 → 150; Contact email updated; documents added: 1",
            $history->remarks,
        );
        $this->assertStringNotContainsString('new.organizer', $history->remarks, 'email values are not written to the history');
    }

    public function test_a_response_alone_records_no_changes_and_a_blank_email_keeps_the_stored_one(): void
    {
        $this->resubmit($this->eventRequest, ['response_note' => 'The endorsement letter was sent to the barangay hall.', 'contact_email' => ''])->assertOk();

        $this->assertSame("Requester response: The endorsement letter was sent to the barangay hall.\nChanges: none", $this->latestHistory()->remarks);
        $this->assertSame('organizer@example.test', $this->eventRequest->fresh()->contact_email);
    }

    public function test_response_note_is_required(): void
    {
        $this->resubmit($this->eventRequest, ['expected_attendees' => 150])->assertUnprocessable()->assertJsonValidationErrors('response_note');
        $this->resubmit($this->eventRequest, ['response_note' => 'Too short'])->assertUnprocessable()->assertJsonValidationErrors('response_note');
        $this->assertSame('for_revision', $this->eventRequest->fresh()->status);
    }

    public function test_only_requests_waiting_for_an_update_can_be_changed(): void
    {
        foreach (['submitted', 'for_review', 'approved', 'rejected'] as $status) {
            $this->eventRequest->update(['status' => $status]);
            $this->resubmit($this->eventRequest, ['response_note' => 'Trying to change a request.'])
                ->assertStatus(409)
                ->assertJsonPath('message', EventRequestResubmissionService::NOT_WAITING_MESSAGE);
        }
        $this->assertSame(2, EventRequestHistory::count(), 'no history added');
    }

    public function test_verification_and_locked_fields(): void
    {
        $this->resubmit($this->eventRequest, ['response_note' => 'Response from a wrong number.'], [], '09999999999')->assertNotFound();
        $this->resubmit($this->eventRequest, ['response_note' => 'Trying to change the barangay.', 'barangay_id' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('barangay_id');
        $this->resubmit($this->eventRequest, ['response_note' => 'Trying to change the organizer.', 'organizer_name' => 'Someone else'])
            ->assertUnprocessable()->assertJsonValidationErrors('organizer_name');
        $this->assertSame('for_revision', $this->eventRequest->fresh()->status);
    }

    public function test_business_rules_use_the_stored_request(): void
    {
        // A new date must respect the lead time; the unchanged date is accepted even when it is now close.
        $this->resubmit($this->eventRequest, ['response_note' => 'Moving the event earlier.', 'proposed_date' => today()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['proposed_date' => 'Choose a date at least 3 days from today.']);
        $this->resubmit($this->eventRequest, ['response_note' => 'Ending before it starts.', 'proposed_end_time' => '07:00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['proposed_end_time' => 'The end time must be later than the start time.']);

        $this->travel(9)->days();
        $this->resubmit($this->eventRequest, ['response_note' => 'Keeping the original date.', 'proposed_date' => $this->eventRequest->proposed_date->toDateString()])->assertOk();
    }

    public function test_document_total_and_duplicates_are_checked(): void
    {
        $this->resubmit($this->eventRequest, ['response_note' => 'Adding four documents.'], [$this->image('a.jpg'), $this->image('b.jpg'), $this->image('c.jpg'), $this->image('d.jpg')])
            ->assertUnprocessable()->assertJsonValidationErrors('documents');
        $this->resubmit($this->eventRequest, ['response_note' => 'Adding two documents.'], [$this->image('a.jpg'), $this->image('b.jpg')])->assertOk();

        $this->returnForRevision($this->eventRequest->fresh());
        $this->resubmit($this->eventRequest, ['response_note' => 'Adding two more documents.'], [$this->image('c.jpg'), $this->image('d.jpg')])
            ->assertUnprocessable()->assertJsonValidationErrors(['documents' => 'A request can have at most 3 documents in total.']);
        $this->assertSame(2, EventRequestAttachment::count());
        $this->assertCount(2, $this->uploadsDisk()->allFiles());

        $other = $this->submitted(['event_title' => 'Barangay Youth Volleyball League']);
        $this->resubmit($this->eventRequest, ['response_note' => 'Renaming the event.', 'event_title' => 'barangay youth volleyball league'])
            ->assertUnprocessable()->assertJsonValidationErrors(['event_title' => EventRequestDuplicateGuard::MESSAGE]);
        $this->assertSame('open', in_array($other->fresh()->status, EventRequest::OPEN_STATUSES, true) ? 'open' : 'closed');
    }

    public function test_type_can_change_to_other_with_a_description(): void
    {
        $this->resubmit($this->eventRequest, ['response_note' => 'Changed the event type.', 'event_type' => 'Other'])
            ->assertUnprocessable()->assertJsonValidationErrors('event_type_other');
        $this->resubmit($this->eventRequest, ['response_note' => 'Changed the event type.', 'event_type' => 'Other', 'event_type_other' => 'Inter-purok sportsfest'])->assertOk();

        $this->assertSame('Other: Inter-purok sportsfest', $this->eventRequest->fresh()->event_type);
        $this->assertStringContainsString('Event type: Sports or recreational activity → Other: Inter-purok sportsfest', $this->latestHistory()->remarks);
    }

    public function test_failures_are_counted_for_the_reference_and_rate_limited(): void
    {
        config(['barangayassist.rate_limits.event_track_per_minute' => 100]);
        foreach (range(1, 5) as $_) {
            $this->resubmit($this->eventRequest, ['response_note' => 'Guessing the mobile number.'], [], '09999999999')->assertNotFound();
        }
        $this->resubmit($this->eventRequest, ['response_note' => 'Correct number after lockout.'])->assertStatus(429);
        $this->track($this->eventRequest->reference_no)->assertStatus(429);
    }
}
