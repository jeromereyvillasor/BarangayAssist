<?php

namespace Tests\Feature\Admin;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Shared setup for Phase 5 configuration tests (in-memory SQLite, isolated storage).
 */
abstract class AdminTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    protected function actingAsRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->role($role)->create($attributes);
        Sanctum::actingAs($user);

        return $user;
    }

    protected function actingAsAdmin(): User
    {
        return $this->actingAsRole(Role::ADMINISTRATOR);
    }

    /**
     * Every non-administrator staff role and the resident role must be refused.
     *
     * @return array<int, string>
     */
    protected static function nonAdministratorRoles(): array
    {
        return [Role::AUTHORIZED_PERSONNEL, Role::ASSIGNED_PERSONNEL, Role::RESIDENT];
    }

    /** Asserts that each non-administrator role gets a JSON 403 for the request. */
    protected function assertOnlyAdministratorsMay(string $method, string $uri, array $data = []): void
    {
        foreach (self::nonAdministratorRoles() as $role) {
            $this->actingAsRole($role);
            $this->json($method, $uri, $data)
                ->assertForbidden()
                ->assertJsonPath('success', false);
        }
    }
}
