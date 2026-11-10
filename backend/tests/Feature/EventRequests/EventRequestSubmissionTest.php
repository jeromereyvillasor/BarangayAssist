<?php

namespace Tests\Feature\EventRequests;

use App\Models\Barangay;
use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Models\EventRequestHistory;
use App\Services\EventRequests\EventRequestDuplicateGuard;
use App\Services\EventRequests\EventRequestSubmissionService;
use App\Services\ReferenceNumberService;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Public event request submission (research FR 123–125; E3, E5, E9).
 */
class EventRequestSubmissionTest extends AdminTestCase
{
    use EventRequestTestHelpers;

    public function test_event_types_are_listed_for_the_form(): void
    {
        $this->getJson('/api/v1/public/event-types')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', config('barangayassist.event_requests.types'))
            ->assertJsonPath('data.6', 'Other');
    }

    public function test_valid_submission_is_recorded_with_a_reference_and_first_history_entry(): void
    {
        $response = $this->submitEventRequest()
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'submitted');

        $this->assertMatchesRegularExpression(ReferenceNumberService::EVENT_REQUEST_PATTERN, $response->json('data.reference_no'));
        $this->assertSame(['reference_no', 'status', 'submitted_at'], array_keys($response->json('data')), 'no personal data echoed');

        $eventRequest = EventRequest::sole();
        $this->assertSame([self::PHONE_NORMALIZED, 'organizer@example.test', 'submitted', null, '08:00:00', '17:00:00', 120], [
            $eventRequest->contact_number, $eventRequest->contact_email, $eventRequest->status, $eventRequest->user_id,
            $eventRequest->proposed_start_time, $eventRequest->proposed_end_time, $eventRequest->expected_attendees,
        ]);

        $history = EventRequestHistory::sole();
        $this->assertSame(['submitted', null, 'submitted', null, EventRequestSubmissionService::RECEIVED_REMARK, true], [
            $history->decision, $history->previous_status, $history->new_status, $history->reviewed_by, $history->remarks, $history->is_public,
        ]);
    }

    public function test_other_type_requires_and_stores_a_description(): void
    {
        $this->submitEventRequest(['event_type' => 'Other'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['event_type_other' => 'Describe the type of event or activity.']);

        $this->submitEventRequest(['event_type' => 'Other', 'event_type_other' => 'Senior citizens dance contest'])->assertCreated();
        $this->assertSame('Other: Senior citizens dance contest', EventRequest::sole()->event_type);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidFields(): array
    {
        return [
            'missing title' => [['event_title' => ''], 'event_title'],
            'short title' => [['event_title' => 'Fun'], 'event_title'],
            'unknown type' => [['event_type' => 'Concert of the century'], 'event_type'],
            'short purpose' => [['purpose' => 'Basketball'], 'purpose'],
            'bad date format' => [['proposed_date' => '12/01/2026'], 'proposed_date'],
            'bad start time' => [['proposed_start_time' => '8 AM'], 'proposed_start_time'],
            'end before start' => [['proposed_start_time' => '10:00', 'proposed_end_time' => '09:00'], 'proposed_end_time'],
            'end equal to start' => [['proposed_start_time' => '10:00', 'proposed_end_time' => '10:00'], 'proposed_end_time'],
            'missing venue' => [['proposed_venue' => ''], 'proposed_venue'],
            'zero attendees' => [['expected_attendees' => 0], 'expected_attendees'],
            'too many attendees' => [['expected_attendees' => 100001], 'expected_attendees'],
            'fractional attendees' => [['expected_attendees' => '12.5'], 'expected_attendees'],
            'invalid mobile' => [['contact_number' => '12345'], 'contact_number'],
            'invalid email' => [['contact_email' => 'not-an-email'], 'contact_email'],
            'missing organizer' => [['organizer_name' => ''], 'organizer_name'],
            'missing barangay' => [['barangay_id' => null], 'barangay_id'],
        ];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_fields_are_refused(array $overrides, string $field): void
    {
        $this->submitEventRequest($overrides)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(0, EventRequest::count());
    }

    public function test_proposed_date_lead_time_and_maximum_use_the_interim_limits(): void
    {
        $this->submitEventRequest(['proposed_date' => today()->addDays(2)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['proposed_date' => 'Choose a date at least 3 days from today.']);
        $this->submitEventRequest(['proposed_date' => today()->addDays(366)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['proposed_date' => 'Choose a date within 365 days from today.']);

        $this->submitEventRequest(['proposed_date' => today()->addDays(3)->toDateString(), 'event_title' => 'Earliest allowed date'])->assertCreated();
        $this->submitEventRequest(['proposed_date' => today()->addDays(365)->toDateString(), 'event_title' => 'Latest allowed date'])->assertCreated();
    }

    public function test_end_time_is_optional(): void
    {
        $this->submitEventRequest(['proposed_end_time' => ''])->assertCreated();
        $this->assertNull(EventRequest::sole()->proposed_end_time);
    }

    public function test_inactive_barangay_is_refused(): void
    {
        Barangay::where('barangay_name', 'Poblacion')->update(['status' => 'inactive']);

        $this->submitEventRequest()->assertUnprocessable()->assertJsonValidationErrors('barangay_id');
    }

    public function test_control_characters_are_removed_and_text_trimmed(): void
    {
        $this->submitEventRequest(['event_title' => "  Barangay\u{0007} Youth League  ", 'organizer_name' => "\tPurok 3 Youth "])->assertCreated();

        $eventRequest = EventRequest::sole();
        $this->assertSame(['Barangay Youth League', 'Purok 3 Youth'], [$eventRequest->event_title, $eventRequest->organizer_name]);
    }

    public function test_duplicate_open_request_is_refused_without_revealing_its_reference(): void
    {
        $first = $this->submitted();

        $response = $this->submitEventRequest(['event_title' => '  barangay youth BASKETBALL league ', 'contact_number' => '0917-123-4567'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['event_title' => EventRequestDuplicateGuard::MESSAGE]);
        $this->assertStringNotContainsString($first->reference_no, $response->getContent());

        // A different date, title, or mobile number is not a duplicate.
        $this->submitEventRequest(['proposed_date' => today()->addDays(11)->toDateString()])->assertCreated();
        $this->submitEventRequest(['event_title' => 'Barangay Youth Volleyball League'])->assertCreated();
        $this->submitEventRequest(['contact_number' => '09181234567'])->assertCreated();
        $this->assertSame(4, EventRequest::count());
    }

    public function test_a_request_with_a_final_decision_no_longer_blocks_a_new_one(): void
    {
        $this->submitEventRequest()->assertCreated();
        foreach (['approved', 'rejected'] as $status) {
            EventRequest::query()->update(['status' => $status]);
            $this->submitEventRequest()->assertCreated();
        }
        // The newest request is still open, so an identical one is refused again.
        $this->submitEventRequest()->assertUnprocessable();
        $this->assertSame(3, EventRequest::count());
    }

    public function test_submissions_are_rate_limited_per_ip(): void
    {
        config(['barangayassist.rate_limits.event_submit_max' => 2]);
        RateLimiter::clear('event-submit');

        $this->submitEventRequest(['event_title' => 'First request title'])->assertCreated();
        $this->submitEventRequest(['event_title' => 'Second request title'])->assertCreated();
        $this->submitEventRequest(['event_title' => 'Third request title'])->assertStatus(429)->assertJsonPath('success', false);
    }

    public function test_a_failed_document_rolls_back_the_request_and_removes_stored_files(): void
    {
        $this->submitEventRequest([], [$this->image(), $this->pdf('script.pdf', "%PDF-1.4\n<< /S /JavaScript /JS (app.alert(1)) >>\n%%EOF\n")])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('documents.1');

        $this->assertSame([0, 0, 0], [EventRequest::count(), EventRequestHistory::count(), EventRequestAttachment::count()]);
        $this->assertSame([], $this->uploadsDisk()->allFiles());
    }
}
