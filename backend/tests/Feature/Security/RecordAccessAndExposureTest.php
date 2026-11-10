<?php

namespace Tests\Feature\Security;

use App\Models\Assignment;
use App\Models\Attachment;
use App\Models\Concern;
use App\Models\EventRequest;
use App\Models\Personnel;
use App\Models\Role;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/**
 * CP-07 security hardening: a former assignee loses access (L4), and the staff
 * list responses expose only their allow-listed fields (L5).
 */
class RecordAccessAndExposureTest extends AdminTestCase
{
    // --- L4: access ends when the assignment is no longer current ---------------------

    public function test_a_former_assignee_loses_access_to_the_concern(): void
    {
        $former = Personnel::factory()->create();
        $concern = Concern::factory()->assigned($former)->create();
        $path = "concerns/{$concern->concern_id}/test.jpg";
        $this->uploadsDisk()->put($path, 'test image bytes');
        $attachment = Attachment::create(['concern_id' => $concern->concern_id, 'file_path' => $path, 'original_name' => 'test.jpg', 'mime_type' => 'image/jpeg', 'file_size' => 16]);
        $detail = "/api/v1/staff/concerns/{$concern->concern_id}";
        $download = "{$detail}/attachments/{$attachment->attachment_id}";

        // While the assignment is current, the assignee has access.
        Sanctum::actingAs($former->user);
        $this->getJson($detail)->assertOk();
        $this->get($download)->assertOk();
        $this->getJson('/api/v1/staff/concerns')->assertOk()->assertJsonPath('meta.total', 1);

        // The concern is reassigned: the old assignment stops being current.
        $successor = Personnel::factory()->create();
        Assignment::where('concern_id', $concern->concern_id)->update(['is_current' => false]);
        Assignment::create([
            'concern_id' => $concern->concern_id,
            'assigned_personnel_id' => $successor->personnel_id,
            'confirmed_by' => $concern->classified_by,
            'is_current' => true,
        ]);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($former->user->fresh());
        $this->getJson($detail)->assertForbidden()->assertJsonPath('success', false);
        $this->getJson($download)->assertForbidden()->assertJsonPath('success', false);
        $this->getJson('/api/v1/staff/concerns')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->getJson("/api/v1/staff/concerns?search={$concern->reference_no}")->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.concerns.total', 0);

        // The new assignee has access.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($successor->user);
        $this->getJson($detail)->assertOk();
        $this->get($download)->assertOk();
    }

    // --- L5: list responses expose only their allow-listed fields ----------------------

    private const CONCERN_LIST_FIELDS = [
        'ai_category', 'ai_status', 'barangay', 'category', 'concern_id', 'confirmed', 'description_excerpt',
        'has_attachment', 'location', 'office', 'reference_no', 'status', 'submitted_at',
    ];

    private const EVENT_REQUEST_LIST_FIELDS = [
        'barangay', 'document_count', 'event_request_id', 'event_title', 'event_type', 'last_decision',
        'organizer_name', 'proposed_date', 'proposed_start_time', 'reference_no', 'status', 'submitted_at',
    ];

    /** @param  array<int, string>  $expected */
    private function assertExactKeys(array $expected, array $item, string $label): void
    {
        $keys = array_keys($item);
        sort($keys);
        $this->assertSame($expected, $keys, "{$label}: unexpected or missing fields");
    }

    public function test_the_staff_concern_list_exposes_only_its_allow_listed_fields(): void
    {
        $concern = Concern::factory()->assigned()->create(['contact_email' => 'resident@exposure.test']);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $response = $this->getJson('/api/v1/staff/concerns')->assertOk();
        $this->assertExactKeys(self::CONCERN_LIST_FIELDS, $response->json('data.0'), 'concern list item');

        $body = $response->getContent();
        foreach ([$concern->contact_number, 'resident@exposure.test', $concern->submitter_name] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
        foreach (['contact_number', 'contact_email', 'submitter', 'classified_by', 'user_id', 'password'] as $field) {
            $this->assertStringNotContainsString("\"{$field}\"", $body);
        }

        // The detail still includes the contact details for staff who may view it.
        $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()
            ->assertJsonPath('data.submitter.contact_number', $concern->contact_number)
            ->assertJsonPath('data.submitter.contact_email', 'resident@exposure.test');
    }

    public function test_the_staff_event_request_list_exposes_only_its_allow_listed_fields(): void
    {
        $eventRequest = EventRequest::factory()->approved()->create(['contact_email' => 'organizer@exposure.test']);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $response = $this->getJson('/api/v1/staff/event-requests')->assertOk();
        $item = $response->json('data.0');
        $this->assertExactKeys(self::EVENT_REQUEST_LIST_FIELDS, $item, 'event request list item');
        $this->assertSame(['decision', 'updated_at'], array_keys($item['last_decision']), 'last_decision carries no remarks or reviewer');

        $body = $response->getContent();
        foreach ([$eventRequest->contact_number, 'organizer@exposure.test'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
        foreach (['contact_number', 'contact_email', 'remarks', 'reviewed_by', 'purpose', 'user_id'] as $field) {
            $this->assertStringNotContainsString("\"{$field}\"", $body);
        }

        $this->getJson("/api/v1/staff/event-requests/{$eventRequest->event_request_id}")->assertOk()
            ->assertJsonPath('data.organizer.contact_number', $eventRequest->contact_number);
    }
}
