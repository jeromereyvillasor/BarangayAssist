<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        // A route that exists only inside this test, to exercise the role middleware.
        Route::middleware(['api', 'auth:sanctum', 'active', 'role:administrator'])
            ->get('/api/v1/_test/admin-only', fn () => response()->json(['success' => true]));
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['success' => false, 'message' => 'Authentication is required.']);
    }

    public function test_me_returns_the_signed_in_user_without_the_password_hash(): void
    {
        $user = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user_id', $user->user_id)
            ->assertJsonPath('data.role.role_key', Role::AUTHORIZED_PERSONNEL)
            ->assertJsonMissingPath('data.password_hash');
    }

    public function test_inactive_accounts_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create(['account_status' => 'inactive']));

        $this->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => 'This account is not active.']);
    }

    public function test_role_middleware_blocks_other_roles(): void
    {
        Sanctum::actingAs(User::factory()->role(Role::ASSIGNED_PERSONNEL)->create());

        $this->getJson('/api/v1/_test/admin-only')
            ->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => 'You do not have permission to perform this action.']);
    }

    public function test_role_middleware_allows_matching_role(): void
    {
        Sanctum::actingAs(User::factory()->role(Role::ADMINISTRATOR)->create());

        $this->getJson('/api/v1/_test/admin-only')->assertOk();
    }

    public function test_passwords_are_stored_hashed_and_verify(): void
    {
        $user = User::factory()->create(['password_hash' => 'a-long-test-password']);

        $this->assertNotSame('a-long-test-password', $user->getAuthPassword());
        $this->assertTrue(password_verify('a-long-test-password', $user->getAuthPassword()));
        $this->assertSame('password_hash', $user->getAuthPasswordName());
    }
}
