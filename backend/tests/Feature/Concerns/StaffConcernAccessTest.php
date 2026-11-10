<?php

namespace Tests\Feature\Concerns;

use App\Models\Assignment;
use App\Models\Attachment;
use App\Models\Barangay;
use App\Models\Concern;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffConcernAccessTest extends TestCase
{
    use ConcernTestHelpers, RefreshDatabase;

    private Concern $concern;

    private Concern $otherConcern;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->submitConcern([], $this->photo())->assertCreated();
        $this->submitConcern([
            'barangay_id' => Barangay::where('barangay_name', 'Labasan')->value('barangay_id'),
            'location' => 'Market road',
            'description' => 'Uncollected garbage has been piling up beside the market road.',
        ])->assertCreated();

        [$this->concern, $this->otherConcern] = Concern::orderBy('concern_id')->get()->all();
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->role($role)->create();
        Sanctum::actingAs($user);

        return $user;
    }

    private function assignTo(User $user, Concern $concern): void
    {
        $office = Office::firstOrCreate(['office_name' => 'Barangay Maintenance Team']);
        $personnel = Personnel::create(['user_id' => $user->user_id, 'office_id' => $office->office_id, 'position' => 'Utility worker']);
        $confirmer = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();
        Assignment::create([
            'concern_id' => $concern->concern_id,
            'assigned_personnel_id' => $personnel->personnel_id,
            'confirmed_by' => $confirmer->user_id,
            'is_current' => true,
        ]);
    }

    private function attachmentUrl(Concern $concern, Attachment $attachment): string
    {
        return "/api/v1/staff/concerns/{$concern->concern_id}/attachments/{$attachment->attachment_id}";
    }

    public function test_signed_out_requests_are_rejected(): void
    {
        $attachment = Attachment::sole();

        $this->getJson('/api/v1/staff/concerns')->assertUnauthorized();
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertUnauthorized();
        $this->getJson($this->attachmentUrl($this->concern, $attachment))->assertUnauthorized();
    }

    public function test_residents_are_forbidden(): void
    {
        $this->actingAsRole(Role::RESIDENT);

        $this->getJson('/api/v1/staff/concerns')->assertForbidden();
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertForbidden();
    }

    public function test_reviewers_list_all_concerns_without_contact_details(): void
    {
        foreach ([Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL] as $role) {
            $this->actingAsRole($role);

            $response = $this->getJson('/api/v1/staff/concerns')
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('meta.total', 2)
                ->assertJsonPath('data.0.concern_id', $this->otherConcern->concern_id) // newest first
                ->assertJsonPath('data.1.has_attachment', true);

            $this->assertStringNotContainsString(self::PHONE_NORMALIZED, $response->getContent());
            $this->assertStringNotContainsString('Maria Santos', $response->getContent());
        }
    }

    public function test_list_filters_and_search(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $labasan = Barangay::where('barangay_name', 'Labasan')->value('barangay_id');
        $this->getJson("/api/v1/staff/concerns?barangay_id={$labasan}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.barangay', 'Labasan');

        $this->getJson('/api/v1/staff/concerns?status=submitted')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/staff/concerns?status=resolved')->assertOk()->assertJsonCount(0, 'data');

        $code = strtolower(substr($this->concern->reference_no, -8));
        $this->getJson("/api/v1/staff/concerns?search={$code}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference_no', $this->concern->reference_no);

        $this->getJson('/api/v1/staff/concerns?per_page=5&page=2')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.current_page', 2);

        $this->getJson('/api/v1/staff/concerns?status=closed')->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->getJson('/api/v1/staff/concerns?from=2026-12-01&to=2026-01-01')->assertStatus(422)->assertJsonValidationErrors(['to']);
    }

    public function test_detail_includes_contact_details_attachments_and_history(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $attachment = Attachment::sole();

        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")
            ->assertOk()
            ->assertJsonPath('data.reference_no', $this->concern->reference_no)
            ->assertJsonPath('data.submitter.name', 'Maria Santos')
            ->assertJsonPath('data.submitter.contact_number', self::PHONE_NORMALIZED)
            ->assertJsonPath('data.category', null)
            ->assertJsonPath('data.attachments.0.url', $this->attachmentUrl($this->concern, $attachment))
            ->assertJsonMissingPath('data.attachments.0.file_path')
            ->assertJsonPath('data.history.0.new_status', 'submitted')
            ->assertJsonPath('data.history.0.updated_by', null);
    }

    public function test_unknown_concern_is_a_generic_404(): void
    {
        $this->actingAsRole(Role::ADMINISTRATOR);

        $this->getJson('/api/v1/staff/concerns/999999')
            ->assertNotFound()
            ->assertExactJson(['success' => false, 'message' => 'The requested resource was not found.']);
    }

    public function test_assigned_personnel_only_see_concerns_assigned_to_them(): void
    {
        $worker = $this->actingAsRole(Role::ASSIGNED_PERSONNEL);

        $this->getJson('/api/v1/staff/concerns')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertForbidden();

        $this->assignTo($worker, $this->concern);

        $this->getJson('/api/v1/staff/concerns')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.concern_id', $this->concern->concern_id);
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertOk();
        $this->getJson("/api/v1/staff/concerns/{$this->otherConcern->concern_id}")->assertForbidden();
    }

    public function test_permitted_staff_can_view_the_photo_with_safe_headers(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $attachment = Attachment::sole();

        $response = $this->get($this->attachmentUrl($this->concern, $attachment))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");

        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertSame($this->uploadsDisk()->get($attachment->file_path), $response->streamedContent());
    }

    public function test_attachments_cannot_be_reached_through_another_concern(): void
    {
        $this->actingAsRole(Role::ADMINISTRATOR);

        $this->getJson($this->attachmentUrl($this->otherConcern, Attachment::sole()))->assertNotFound();
    }

    public function test_photo_download_requires_permission_for_that_concern(): void
    {
        $worker = $this->actingAsRole(Role::ASSIGNED_PERSONNEL);
        $url = $this->attachmentUrl($this->concern, Attachment::sole());

        $this->getJson($url)->assertForbidden();

        $this->assignTo($worker, $this->concern);
        $this->get($url)->assertOk();
    }

    public function test_missing_file_on_disk_is_a_404(): void
    {
        $this->actingAsRole(Role::ADMINISTRATOR);
        $attachment = Attachment::sole();
        $this->uploadsDisk()->delete($attachment->file_path);

        $this->getJson($this->attachmentUrl($this->concern, $attachment))
            ->assertNotFound()
            ->assertJsonPath('message', 'The attachment file is not available.');
    }

    /**
     * Browser-style requests (opening the URL in a tab, an <img> tag) do not ask for
     * JSON. They must still get JSON 401/403, never a redirect to a login route.
     *
     * @return array<string, array{0: string}>
     */
    public static function browserAcceptHeaderProvider(): array
    {
        return [
            'page navigation' => ['text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'],
            'image tag' => ['image/avif,image/webp,image/apng,image/*,*/*;q=0.8'],
            'any' => ['*/*'],
        ];
    }

    #[DataProvider('browserAcceptHeaderProvider')]
    public function test_signed_out_browser_requests_for_a_photo_get_json_401(string $accept): void
    {
        $response = $this->withHeaders(['Accept' => $accept])
            ->get($this->attachmentUrl($this->concern, Attachment::sole()))
            ->assertUnauthorized()
            ->assertExactJson(['success' => false, 'message' => 'Authentication is required.']);

        $this->assertStringStartsWith('application/json', $response->headers->get('Content-Type'));
        $this->assertNull($response->headers->get('Location'));
    }

    #[DataProvider('browserAcceptHeaderProvider')]
    public function test_signed_in_staff_without_permission_get_json_403_for_a_photo(string $accept): void
    {
        $this->actingAsRole(Role::ASSIGNED_PERSONNEL); // not assigned to this concern

        $this->withHeaders(['Accept' => $accept])
            ->get($this->attachmentUrl($this->concern, Attachment::sole()))
            ->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => 'You do not have permission to perform this action.']);
    }

    #[DataProvider('browserAcceptHeaderProvider')]
    public function test_signed_in_non_staff_get_json_403_for_a_photo(string $accept): void
    {
        $this->actingAsRole(Role::RESIDENT);

        $this->withHeaders(['Accept' => $accept])
            ->get($this->attachmentUrl($this->concern, Attachment::sole()))
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    #[DataProvider('browserAcceptHeaderProvider')]
    public function test_permitted_staff_get_the_photo_from_a_browser_request(string $accept): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $attachment = Attachment::sole();

        $response = $this->withHeaders(['Accept' => $accept])
            ->get($this->attachmentUrl($this->concern, $attachment))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $this->assertSame($this->uploadsDisk()->get($attachment->file_path), $response->streamedContent());
    }

    public function test_a_browser_request_for_another_concerns_photo_is_a_json_404(): void
    {
        $this->actingAsRole(Role::ADMINISTRATOR);

        $this->withHeaders(['Accept' => 'text/html'])
            ->get($this->attachmentUrl($this->otherConcern, Attachment::sole()))
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_private_files_have_no_public_storage_route(): void
    {
        $path = Attachment::sole()->file_path;

        $this->get('/storage/'.$path)->assertNotFound();
    }
}
