<?php

namespace Tests\Feature\Concerns;

use App\Models\Barangay;
use App\Models\Concern;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Concerns from a barangay that was later deactivated stay visible and
 * filterable for staff, while new public submissions cannot use it.
 */
class StaffBarangayFilterTest extends TestCase
{
    use ConcernTestHelpers, RefreshDatabase;

    private Barangay $tawas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->tawas = Barangay::where('barangay_name', 'Tawas')->sole();
    }

    public function test_staff_barangay_list_includes_inactive_barangays_with_their_status(): void
    {
        $this->tawas->update(['status' => 'inactive']);
        Sanctum::actingAs(User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create());

        $barangays = collect($this->getJson('/api/v1/staff/barangays')->assertOk()->assertJsonCount(36, 'data')->json('data'))->keyBy('barangay_name');

        $this->assertSame('inactive', $barangays['Tawas']['status']);
        $this->assertSame('active', $barangays['Poblacion']['status']);
    }

    public function test_staff_barangay_list_requires_a_staff_role(): void
    {
        $this->getJson('/api/v1/staff/barangays')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->role(Role::RESIDENT)->create());
        $this->getJson('/api/v1/staff/barangays')->assertForbidden();
    }

    public function test_existing_concerns_from_a_deactivated_barangay_remain_listed_and_filterable(): void
    {
        $this->submitConcern(['barangay_id' => $this->tawas->barangay_id])->assertCreated();
        $concern = Concern::sole();
        $this->tawas->update(['status' => 'inactive']);

        Sanctum::actingAs(User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create());
        $this->getJson("/api/v1/staff/concerns?barangay_id={$this->tawas->barangay_id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.barangay', 'Tawas');
        $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()->assertJsonPath('data.barangay.barangay_name', 'Tawas');

        // The historical record itself is unchanged.
        $this->assertSame($this->tawas->barangay_id, $concern->fresh()->barangay_id);
    }

    public function test_new_public_submissions_cannot_use_a_deactivated_barangay(): void
    {
        $this->tawas->update(['status' => 'inactive']);

        $public = collect($this->getJson('/api/v1/public/barangays')->assertOk()->json('data'))->pluck('barangay_name');
        $this->assertNotContains('Tawas', $public);

        $this->submitConcern(['barangay_id' => $this->tawas->barangay_id])->assertStatus(422)->assertJsonValidationErrors(['barangay_id']);
    }
}
