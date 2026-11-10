<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\ConcernCategory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_health_reports_api_and_database_status(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.api', 'ok')
            ->assertJsonPath('data.database', 'connected');
    }

    public function test_barangays_lists_only_active_records_sorted_by_name(): void
    {
        Barangay::where('barangay_name', 'Anilao')->update(['status' => 'inactive']);

        $response = $this->getJson('/api/v1/public/barangays')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(35, 'data')
            ->assertJsonStructure(['data' => [['barangay_id', 'barangay_name']]]);

        $names = array_column($response->json('data'), 'barangay_name');
        $this->assertNotContains('Anilao', $names);
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
    }

    public function test_categories_lists_only_active_records(): void
    {
        ConcernCategory::where('category_name', 'Sanitation')->update(['status' => 'inactive']);

        $this->getJson('/api/v1/public/categories')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonMissing(['category_name' => 'Sanitation'])
            ->assertJsonStructure(['data' => [['category_id', 'category_name', 'description']]]);
    }

    public function test_unknown_endpoint_returns_error_envelope(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertExactJson(['success' => false, 'message' => 'The requested endpoint does not exist.']);
    }

    public function test_wrong_method_returns_405_envelope(): void
    {
        $this->postJson('/api/v1/health')
            ->assertStatus(405)
            ->assertJsonPath('success', false);
    }
}
