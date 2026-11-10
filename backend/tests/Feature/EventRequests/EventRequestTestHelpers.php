<?php

namespace Tests\Feature\EventRequests;

use App\Models\Barangay;
use App\Models\EventRequest;
use App\Models\EventRequestHistory;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * Shared helpers for Phase 7 event request tests (in-memory SQLite and
 * isolated temporary storage; see Tests\TestCase). All records are test data.
 */
trait EventRequestTestHelpers
{
    protected const PHONE = '+63 917 123 4567';

    protected const PHONE_NORMALIZED = '09171234567';

    /** A minimal, harmless PDF. */
    protected const PLAIN_PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R /AAPL:Keywords [] >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    /** @return array<string, mixed> */
    protected function validEventRequest(array $overrides = []): array
    {
        return [
            'barangay_id' => Barangay::where('barangay_name', 'Poblacion')->value('barangay_id'),
            'organizer_name' => 'Purok 3 Youth Organization',
            'contact_number' => self::PHONE,
            'contact_email' => 'Organizer@Example.test',
            'event_title' => 'Barangay Youth Basketball League',
            'event_type' => 'Sports or recreational activity',
            'purpose' => 'A two-day basketball league for the youth of Purok 3 to promote sports and community spirit.',
            'proposed_date' => today()->addDays(10)->toDateString(),
            'proposed_start_time' => '08:00',
            'proposed_end_time' => '17:00',
            'proposed_venue' => 'Barangay covered court',
            'expected_attendees' => 120,
            ...$overrides,
        ];
    }

    /** @param  array<int, UploadedFile>  $documents */
    protected function submitEventRequest(array $overrides = [], array $documents = []): TestResponse
    {
        $data = $this->validEventRequest($overrides);
        if ($documents !== []) {
            $data['documents'] = $documents;
        }

        return $this->post('/api/v1/public/event-requests', $data, ['Accept' => 'application/json']);
    }

    protected function submitted(array $overrides = [], array $documents = []): EventRequest
    {
        $reference = $this->submitEventRequest($overrides, $documents)->assertCreated()->json('data.reference_no');

        return EventRequest::where('reference_no', $reference)->firstOrFail();
    }

    protected function track(string $reference, string $contact = self::PHONE): TestResponse
    {
        return $this->postJson('/api/v1/public/event-requests/track', ['reference_no' => $reference, 'contact_number' => $contact]);
    }

    /** @param  array<int, UploadedFile>  $documents */
    protected function resubmit(EventRequest $eventRequest, array $fields, array $documents = [], string $contact = self::PHONE): TestResponse
    {
        $data = ['reference_no' => $eventRequest->reference_no, 'contact_number' => $contact, ...$fields];
        if ($documents !== []) {
            $data['documents'] = $documents;
        }

        return $this->post('/api/v1/public/event-requests/resubmit', $data, ['Accept' => 'application/json']);
    }

    /** Puts a request in For Revision the way a reviewer decision would (used before the staff endpoints are exercised). */
    protected function returnForRevision(EventRequest $eventRequest, string $remarks = 'Please attach the endorsement letter from the Purok leader.'): void
    {
        EventRequestHistory::create([
            'event_request_id' => $eventRequest->event_request_id,
            'decision' => 'request_revision',
            'previous_status' => $eventRequest->status,
            'new_status' => 'for_revision',
            'remarks' => $remarks,
            'is_public' => true,
        ]);
        $eventRequest->update(['status' => 'for_revision']);
    }

    protected function pdf(string $name = 'endorsement.pdf', string $content = self::PLAIN_PDF): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    protected function image(string $name = 'venue.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 800, 600);
    }
}
