<?php

namespace Tests\Feature\EventRequests;

use App\Models\EventRequestHistory;
use App\Models\Role;
use App\Models\User;
use App\Services\EventRequests\EventRequestTrackingService;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Requester tracking by reference number plus mobile number (research FR 128, E12).
 */
class EventRequestTrackingTest extends AdminTestCase
{
    use EventRequestTestHelpers;

    public function test_matching_reference_and_mobile_number_shows_the_public_view(): void
    {
        $eventRequest = $this->submitted(['event_type' => 'Other', 'event_type_other' => 'Senior citizens dance contest'], [$this->pdf()]);

        // References are normalized like concern references: case and spaces do not matter.
        $this->track(strtolower(str_replace('-', ' - ', $eventRequest->reference_no)), '0917 123 4567')->assertOk();
        $response = $this->track(strtolower($eventRequest->reference_no), '0917 123 4567')
            ->assertOk()
            ->assertJsonPath('data.reference_no', $eventRequest->reference_no)
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.event_type', 'Other: Senior citizens dance contest')
            ->assertJsonPath('data.event_type_option', 'Other')
            ->assertJsonPath('data.event_type_other', 'Senior citizens dance contest')
            ->assertJsonPath('data.barangay', 'Poblacion')
            ->assertJsonPath('data.proposed_start_time', '08:00')
            ->assertJsonPath('data.proposed_end_time', '17:00')
            ->assertJsonPath('data.documents.0.name', 'endorsement.pdf')
            ->assertJsonPath('data.can_resubmit', false)
            ->assertJsonPath('data.revision_request', null)
            ->assertJsonPath('data.timeline.0.decision', 'submitted');

        $this->assertSame([
            'reference_no', 'status', 'event_title', 'event_type', 'event_type_option', 'event_type_other', 'barangay', 'purpose',
            'proposed_date', 'proposed_start_time', 'proposed_end_time', 'proposed_venue', 'expected_attendees', 'submitted_at',
            'last_updated_at', 'documents', 'can_resubmit', 'revision_request', 'timeline',
        ], array_keys($response->json('data')));
        $this->assertSame(['name', 'uploaded_at'], array_keys($response->json('data.documents.0')), 'no download link or path');
    }

    public function test_private_details_and_internal_notes_are_never_shown(): void
    {
        $eventRequest = $this->submitted();
        $reviewer = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create(['full_name' => 'Test Reviewer Name']);
        EventRequestHistory::create(['event_request_id' => $eventRequest->event_request_id, 'reviewed_by' => $reviewer->user_id, 'decision' => 'under_review', 'previous_status' => 'submitted', 'new_status' => 'for_review', 'remarks' => 'Review started.', 'is_public' => true]);
        EventRequestHistory::create(['event_request_id' => $eventRequest->event_request_id, 'reviewed_by' => $reviewer->user_id, 'decision' => 'internal_note', 'previous_status' => 'for_review', 'new_status' => 'for_review', 'remarks' => 'Internal: check the venue calendar.', 'is_public' => false]);
        $eventRequest->update(['status' => 'for_review']);

        $content = $this->track($eventRequest->reference_no)->assertOk()->assertJsonCount(2, 'data.timeline')->getContent();

        foreach ([self::PHONE_NORMALIZED, 'organizer@example.test', 'Purok 3 Youth Organization', 'Test Reviewer Name', 'Internal: check', 'internal_note', 'event_request_id', 'reviewed_by', 'file_path', 'event-requests/'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $content, $hidden);
        }
    }

    public function test_revision_request_and_update_flag_are_shown_while_for_revision(): void
    {
        $eventRequest = $this->submitted();
        $this->returnForRevision($eventRequest, 'Please attach the endorsement letter.');

        $this->track($eventRequest->reference_no)
            ->assertOk()
            ->assertJsonPath('data.can_resubmit', true)
            ->assertJsonPath('data.revision_request.type', 'request_revision')
            ->assertJsonPath('data.revision_request.remarks', 'Please attach the endorsement letter.');
    }

    public function test_unknown_reference_and_wrong_mobile_number_give_the_same_answer(): void
    {
        $eventRequest = $this->submitted();

        $wrongNumber = $this->track($eventRequest->reference_no, '09999999999')->assertNotFound();
        $unknown = $this->track('BA-E-2026-ZZZZZZZZ')->assertNotFound();
        $malformed = $this->track('not-a-reference')->assertNotFound();
        $concernFormat = $this->track('BA-C-2026-ZZZZZZZZ')->assertNotFound();

        foreach ([$wrongNumber, $unknown, $malformed, $concernFormat] as $response) {
            $response->assertJsonPath('message', EventRequestTrackingService::NOT_FOUND_MESSAGE);
        }
        $this->postJson('/api/v1/public/event-requests/track', [])->assertUnprocessable()->assertJsonValidationErrors(['reference_no', 'contact_number']);
    }

    public function test_repeated_failures_for_one_reference_are_locked_out(): void
    {
        $eventRequest = $this->submitted();
        config(['barangayassist.rate_limits.event_track_per_minute' => 100]);

        foreach (range(1, 5) as $_) {
            $this->track($eventRequest->reference_no, '09999999999')->assertNotFound();
        }
        $this->track($eventRequest->reference_no)->assertStatus(429)->assertHeader('Retry-After');

        RateLimiter::clear('event-track-failures:'.$eventRequest->reference_no);
        $this->track($eventRequest->reference_no)->assertOk();
    }

    public function test_tracking_is_rate_limited_per_ip(): void
    {
        $eventRequest = $this->submitted();
        config(['barangayassist.rate_limits.event_track_per_minute' => 2]);

        $this->track($eventRequest->reference_no)->assertOk();
        $this->track($eventRequest->reference_no)->assertOk();
        $this->track($eventRequest->reference_no)->assertStatus(429);
    }
}
