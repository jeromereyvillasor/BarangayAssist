<?php

namespace Tests\Feature\EventRequests;

use App\Models\Barangay;
use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Models\Role;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Staff list, detail, and document download (E4, E6, E14).
 */
class EventRequestStaffAccessTest extends AdminTestCase
{
    use EventRequestTestHelpers;

    private EventRequest $eventRequest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eventRequest = $this->submitted([], [$this->image(), $this->pdf()]);
    }

    /** @return array<int, array{string, string}> */
    private function endpoints(): array
    {
        $id = $this->eventRequest->event_request_id;
        $attachment = EventRequestAttachment::first()->attachment_id;

        return [
            ['GET', '/api/v1/staff/event-requests'],
            ['GET', "/api/v1/staff/event-requests/{$id}"],
            ['GET', "/api/v1/staff/event-requests/{$id}/attachments/{$attachment}"],
            ['POST', "/api/v1/staff/event-requests/{$id}/decision"],
            ['POST', "/api/v1/staff/event-requests/{$id}/notes"],
        ];
    }

    public function test_only_administrators_and_authorized_personnel_have_access(): void
    {
        foreach ($this->endpoints() as [$method, $uri]) {
            $this->json($method, $uri)->assertUnauthorized();
        }

        foreach ([Role::ASSIGNED_PERSONNEL, Role::RESIDENT] as $role) {
            $this->actingAsRole($role);
            foreach ($this->endpoints() as [$method, $uri]) {
                $this->json($method, $uri, ['action' => 'approve', 'expected_history_id' => 1, 'note' => 'Test note'])
                    ->assertForbidden()->assertJsonPath('success', false);
            }
        }
        $this->assertSame('submitted', $this->eventRequest->fresh()->status);

        foreach ([Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/v1/staff/event-requests')->assertOk();
            $this->getJson("/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}")->assertOk();
        }
    }

    public function test_list_items_have_no_contact_details(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $response = $this->getJson('/api/v1/staff/event-requests')
            ->assertOk()
            ->assertJsonPath('data.0.reference_no', $this->eventRequest->reference_no)
            ->assertJsonPath('data.0.barangay', 'Poblacion')
            ->assertJsonPath('data.0.document_count', 2)
            ->assertJsonPath('data.0.last_decision.decision', 'submitted')
            ->assertJsonPath('meta.total', 1);

        $this->assertStringNotContainsString(self::PHONE_NORMALIZED, $response->getContent());
        $this->assertStringNotContainsString('organizer@example.test', $response->getContent());
    }

    public function test_list_filters_and_search(): void
    {
        $other = $this->submitted([
            'event_title' => 'Coastal Clean-up Drive',
            'event_type' => 'Clean-up or environmental activity',
            'barangay_id' => Barangay::where('barangay_name', 'Labasan')->value('barangay_id'),
            'proposed_date' => today()->addDays(30)->toDateString(),
        ]);
        $other->update(['status' => 'approved']);
        $this->actingAsRole(Role::ADMINISTRATOR);

        $ids = fn (string $query) => collect($this->getJson('/api/v1/staff/event-requests?'.$query)->assertOk()->json('data'))->pluck('event_request_id')->all();

        $this->assertSame([$other->event_request_id], $ids('status=approved'));
        $this->assertSame([$this->eventRequest->event_request_id], $ids('awaiting_decision=1'));
        $this->assertSame([$other->event_request_id], $ids('barangay_id='.$other->barangay_id));
        $this->assertSame([$other->event_request_id], $ids('search=clean-UP'));
        $this->assertSame([$this->eventRequest->event_request_id], $ids('search='.strtolower(substr($this->eventRequest->reference_no, -6))));
        $this->assertSame([$other->event_request_id], $ids('date_from='.today()->addDays(20)->toDateString()));
        $this->assertSame([$this->eventRequest->event_request_id], $ids('date_to='.today()->addDays(15)->toDateString()));
        $this->assertSame([], $ids('search=100%25'));
        $this->getJson('/api/v1/staff/event-requests?status=unknown')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson('/api/v1/staff/event-requests?date_from=2026-12-10&date_to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_detail_has_contacts_documents_history_actions_and_same_date_requests(): void
    {
        $sameDay = $this->submitted(['event_title' => 'Barangay Senior Citizens Assembly', 'contact_number' => '09181234567', 'proposed_start_time' => '13:00', 'proposed_end_time' => '15:00']);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $response = $this->getJson("/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}")
            ->assertOk()
            ->assertJsonPath('data.organizer.contact_number', self::PHONE_NORMALIZED)
            ->assertJsonPath('data.organizer.contact_email', 'organizer@example.test')
            ->assertJsonCount(2, 'data.attachments')
            ->assertJsonPath('data.history.0.recorded_by', 'Requester')
            ->assertJsonPath('data.history.0.is_public', true)
            ->assertJsonPath('data.allowed_actions', ['start_review', 'request_information', 'request_revision', 'approve', 'reject'])
            ->assertJsonPath('data.can_add_note', true)
            ->assertJsonPath('data.same_date.0.reference_no', $sameDay->reference_no)
            ->assertJsonPath('data.same_date.0.proposed_start_time', '13:00');

        $this->assertSame((int) $this->eventRequest->history()->max('history_id'), $response->json('data.latest_history_id'));
        $this->assertStringNotContainsString('file_path', $response->getContent());
        $this->assertStringNotContainsString('event-requests/'.$this->eventRequest->event_request_id.'/', str_replace('/api/v1/staff/event-requests/', '', $response->getContent()));
        $this->getJson('/api/v1/staff/event-requests/999999')->assertNotFound();
    }

    public function test_documents_download_with_safe_headers_pdfs_as_attachments(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        [$image, $pdf] = EventRequestAttachment::orderBy('attachment_id')->get()->all();
        $base = "/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}/attachments";

        $imageResponse = $this->get("{$base}/{$image->attachment_id}")->assertOk();
        $this->assertSame('image/jpeg', $imageResponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $imageResponse->headers->get('Content-Disposition'));

        $pdfResponse = $this->get("{$base}/{$pdf->attachment_id}")->assertOk();
        $this->assertSame('application/pdf', $pdfResponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', $pdfResponse->headers->get('Content-Disposition'));
        $this->assertStringContainsString('endorsement.pdf', $pdfResponse->headers->get('Content-Disposition'));

        foreach ([$imageResponse, $pdfResponse] as $response) {
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        }
    }

    public function test_download_is_scoped_to_its_request_and_handles_missing_files(): void
    {
        $other = $this->submitted(['event_title' => 'Another event request'], [$this->pdf('other.pdf')]);
        $otherAttachment = EventRequestAttachment::where('event_request_id', $other->event_request_id)->sole();
        $this->actingAsRole(Role::ADMINISTRATOR);

        $this->getJson("/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}/attachments/{$otherAttachment->attachment_id}")->assertNotFound();

        $this->uploadsDisk()->delete($otherAttachment->file_path);
        $this->getJson("/api/v1/staff/event-requests/{$other->event_request_id}/attachments/{$otherAttachment->attachment_id}")
            ->assertNotFound()->assertJsonPath('message', 'The attachment file is not available.');
    }

    public function test_assigned_personnel_linked_requests_do_not_grant_access(): void
    {
        // Assigned Personnel have no event request access in any form (E6).
        $user = $this->actingAsRole(Role::ASSIGNED_PERSONNEL);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/staff/event-requests')->assertForbidden();
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.event_requests', null);
    }
}
