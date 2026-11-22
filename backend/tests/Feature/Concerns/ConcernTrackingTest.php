<?php

namespace Tests\Feature\Concerns;

use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\ConcernStatusHistory;
use App\Models\Office;
use App\Services\Concerns\ConcernTrackingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ConcernTrackingTest extends TestCase
{
    use ConcernTestHelpers, RefreshDatabase;

    private string $reference;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->reference = $this->submitConcern([], $this->photo())->assertCreated()->json('data.reference_no');
    }

    private function track(string $reference, string $contact): TestResponse
    {
        return $this->postJson('/api/v1/public/concerns/track', ['reference_no' => $reference, 'contact_number' => $contact]);
    }

    public function test_matching_reference_and_mobile_number_shows_public_details(): void
    {
        $this->track($this->reference, self::PHONE_NORMALIZED)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reference_no', $this->reference)
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.barangay', 'Poblacion')
            ->assertJsonPath('data.location', 'Purok 3, near the basketball court')
            ->assertJsonPath('data.category', null)
            ->assertJsonPath('data.assigned_office', null)
            ->assertJsonCount(1, 'data.timeline')
            ->assertJsonPath('data.timeline.0.status', 'submitted')
            ->assertJsonStructure(['data' => ['submitted_at', 'last_updated_at', 'description']]);
    }

    public function test_reference_and_mobile_number_formats_are_normalized(): void
    {
        $lower = strtolower($this->reference);
        foreach (['+63 917 123 4567', '0917-123-4567', '9171234567', '639171234567'] as $phone) {
            $this->track(' '.$lower.' ', $phone)->assertOk();
        }
    }

    public function test_private_information_is_never_returned(): void
    {
        $json = $this->track($this->reference, self::PHONE)->assertOk()->json('data');

        $flat = json_encode($json);
        foreach (['submitter', 'Maria Santos', 'contact', self::PHONE_NORMALIZED, 'maria.santos', 'attachment', 'concern_id', 'file_path', 'updated_by', 'ai_'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $flat, "Tracking response must not contain [{$forbidden}].");
        }
    }

    public function test_wrong_mobile_number_and_unknown_reference_get_the_same_answer(): void
    {
        $wrongPhone = $this->track($this->reference, '09998887777')->assertNotFound();
        $unknownRef = $this->track('BA-C-2026-ZZZZZZZZ', self::PHONE)->assertNotFound();
        $malformed = $this->track('12345', self::PHONE)->assertNotFound();

        $expected = ['success' => false, 'message' => ConcernTrackingService::NOT_FOUND_MESSAGE];
        $wrongPhone->assertExactJson($expected);
        $unknownRef->assertExactJson($expected);
        $malformed->assertExactJson($expected);
    }

    public function test_only_public_history_entries_are_shown(): void
    {
        $concern = Concern::sole();
        ConcernStatusHistory::create([
            'concern_id' => $concern->concern_id,
            'previous_status' => 'submitted',
            'new_status' => 'submitted',
            'remarks' => 'Internal note: caller seemed upset.',
            'is_public' => false,
        ]);

        $this->track($this->reference, self::PHONE)
            ->assertOk()
            ->assertJsonCount(1, 'data.timeline')
            ->assertJsonMissing(['remarks' => 'Internal note: caller seemed upset.']);
    }

    public function test_the_confirmed_category_is_shown_and_the_office_only_once_assigned(): void
    {
        // After confirmation the concern is routed (office_id set) but still For Review:
        // the resident sees the category, not the routed office (Q1).
        $office = Office::create(['office_name' => 'Test Maintenance Office']);
        Concern::sole()->update([
            'category_id' => ConcernCategory::where('category_name', 'Infrastructure')->value('category_id'),
            'office_id' => $office->office_id,
            'status' => 'for_review',
        ]);

        $this->track($this->reference, self::PHONE)
            ->assertOk()
            ->assertJsonPath('data.category', 'Infrastructure')
            ->assertJsonPath('data.assigned_office', null);
        $this->assertStringNotContainsString('Test Maintenance Office', $this->track($this->reference, self::PHONE)->getContent());

        foreach (['assigned', 'in_progress', 'resolved'] as $status) {
            Concern::sole()->update(['status' => $status]);
            $this->track($this->reference, self::PHONE)->assertOk()->assertJsonPath('data.assigned_office', 'Test Maintenance Office');
        }
    }

    public function test_missing_fields_fail_validation(): void
    {
        $this->postJson('/api/v1/public/concerns/track', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reference_no', 'contact_number']);
    }

    public function test_repeated_failures_lock_the_reference_even_for_the_right_number(): void
    {
        config(['barangayassist.rate_limits.concern_track_failures' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->track($this->reference, '0999888777'.$i)->assertNotFound();
        }

        $this->track($this->reference, self::PHONE)->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_a_successful_lookup_resets_the_failure_count(): void
    {
        config(['barangayassist.rate_limits.concern_track_failures' => 3]);

        $this->track($this->reference, '09998887770')->assertNotFound();
        $this->track($this->reference, '09998887771')->assertNotFound();
        $this->track($this->reference, self::PHONE)->assertOk();
        $this->track($this->reference, '09998887772')->assertNotFound();
        $this->track($this->reference, '09998887773')->assertNotFound();
        $this->track($this->reference, self::PHONE)->assertOk();
    }

    public function test_lookups_are_rate_limited_per_ip(): void
    {
        config(['barangayassist.rate_limits.concern_track_per_minute' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->track($this->reference, self::PHONE)->assertOk();
        }

        $this->track($this->reference, self::PHONE)->assertStatus(429);
    }
}
