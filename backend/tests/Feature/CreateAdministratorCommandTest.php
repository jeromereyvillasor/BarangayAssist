<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateAdministratorCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_creates_an_administrator_with_a_hashed_password(): void
    {
        $this->artisan('barangayassist:create-admin', ['name' => 'Test Admin', 'email' => 'Admin@Example.test'])
            ->expectsQuestion('Password (min. 12 characters)', 'correct-horse-battery')
            ->expectsQuestion('Confirm password', 'correct-horse-battery')
            ->assertSuccessful();

        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $this->assertTrue($user->hasRole(Role::ADMINISTRATOR));
        $this->assertTrue(password_verify('correct-horse-battery', $user->password_hash));
    }

    public function test_rejects_short_passwords(): void
    {
        $this->artisan('barangayassist:create-admin', ['name' => 'Test Admin', 'email' => 'admin@example.test'])
            ->expectsQuestion('Password (min. 12 characters)', 'short')
            ->expectsQuestion('Confirm password', 'short')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_rejects_mismatched_confirmation(): void
    {
        $this->artisan('barangayassist:create-admin', ['name' => 'Test Admin', 'email' => 'admin@example.test'])
            ->expectsQuestion('Password (min. 12 characters)', 'correct-horse-battery')
            ->expectsQuestion('Confirm password', 'different-horse-battery')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }
}
