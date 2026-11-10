<?php

namespace Tests\Feature;

use App\Console\Commands\CreateStaffAccount;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CreateStaffAccountCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_creates_an_authorized_personnel_account_with_a_hashed_password(): void
    {
        $this->artisan('barangayassist:create-staff', ['name' => '  Test Reviewer  ', 'email' => 'Reviewer@Example.test', '--role' => Role::AUTHORIZED_PERSONNEL])
            ->expectsQuestion('Password (min. 12 characters)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->expectsOutput('Authorized LGU / Barangay Personnel account created for reviewer@example.test.')
            ->assertSuccessful();

        $user = User::where('email', 'reviewer@example.test')->sole();
        $this->assertSame('Test Reviewer', $user->full_name);
        $this->assertTrue($user->hasRole(Role::AUTHORIZED_PERSONNEL));
        $this->assertSame('active', $user->account_status);
        $this->assertNull($user->last_login_at);
    }

    public function test_password_is_stored_as_a_bcrypt_hash(): void
    {
        $this->artisan('barangayassist:create-staff', ['name' => 'Test Reviewer', 'email' => 'reviewer@example.test', '--role' => Role::AUTHORIZED_PERSONNEL])
            ->expectsQuestion('Password (min. 12 characters)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertSuccessful();

        $hash = User::where('email', 'reviewer@example.test')->value('password_hash');
        $this->assertNotSame(self::PASSWORD, $hash);
        $this->assertSame('bcrypt', password_get_info($hash)['algoName']);
        $this->assertTrue(password_verify(self::PASSWORD, $hash));
    }

    public function test_creates_an_assigned_personnel_account(): void
    {
        $this->artisan('barangayassist:create-staff', ['name' => 'Field Worker', 'email' => 'worker@example.test', '--role' => Role::ASSIGNED_PERSONNEL])
            ->expectsQuestion('Password (min. 12 characters)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertSuccessful();

        $this->assertTrue(User::where('email', 'worker@example.test')->sole()->hasRole(Role::ASSIGNED_PERSONNEL));
    }

    public function test_prompts_for_details_and_defaults_to_authorized_personnel(): void
    {
        $this->artisan('barangayassist:create-staff')
            ->expectsChoice('Role', Role::AUTHORIZED_PERSONNEL, CreateStaffAccount::ALLOWED_ROLES)
            ->expectsQuestion('Full name', 'Test Reviewer')
            ->expectsQuestion('Email address', 'reviewer@example.test')
            ->expectsQuestion('Password (min. 12 characters)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertSuccessful();

        $this->assertTrue(User::sole()->hasRole(Role::AUTHORIZED_PERSONNEL));
    }

    /** @return array<string, array{0: string}> */
    public static function disallowedRoleProvider(): array
    {
        return [
            'administrator' => [Role::ADMINISTRATOR],
            'resident' => [Role::RESIDENT],
            'unknown role' => ['superuser'],
        ];
    }

    #[DataProvider('disallowedRoleProvider')]
    public function test_rejects_roles_other_than_staff_roles_before_asking_for_a_password(string $role): void
    {
        $this->artisan('barangayassist:create-staff', ['name' => 'Someone', 'email' => 'someone@example.test', '--role' => $role])
            ->doesntExpectOutputToContain('account created')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_rejects_a_duplicate_email_and_leaves_the_existing_account_untouched(): void
    {
        $existing = User::factory()->role(Role::ADMINISTRATOR)->create(['email' => 'admin@example.test', 'password_hash' => 'original-admin-password']);
        $before = $existing->fresh()->getAttributes();

        $this->artisan('barangayassist:create-staff', ['name' => 'Impostor', 'email' => 'ADMIN@example.test', '--role' => Role::AUTHORIZED_PERSONNEL])
            ->expectsQuestion('Password (min. 12 characters)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->expectsOutput('The email has already been taken.')
            ->assertFailed();

        $this->assertSame(1, User::count());
        $this->assertSame($before, $existing->fresh()->getAttributes());
        $this->assertTrue(password_verify('original-admin-password', $existing->fresh()->password_hash));
    }

    public function test_rejects_a_mismatched_password_confirmation(): void
    {
        $this->artisan('barangayassist:create-staff', ['name' => 'Test Reviewer', 'email' => 'reviewer@example.test', '--role' => Role::AUTHORIZED_PERSONNEL])
            ->expectsQuestion('Password (min. 12 characters)', self::PASSWORD)
            ->expectsQuestion('Confirm password', 'different-horse-battery')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_rejects_a_password_shorter_than_twelve_characters(): void
    {
        $this->artisan('barangayassist:create-staff', ['name' => 'Test Reviewer', 'email' => 'reviewer@example.test', '--role' => Role::AUTHORIZED_PERSONNEL])
            ->expectsQuestion('Password (min. 12 characters)', 'short-pass')
            ->expectsQuestion('Confirm password', 'short-pass')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_rejects_a_missing_name_and_an_invalid_email(): void
    {
        $this->artisan('barangayassist:create-staff', ['name' => ' ', 'email' => 'not-an-email', '--role' => Role::AUTHORIZED_PERSONNEL])
            ->expectsQuestion('Password (min. 12 characters)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_the_created_account_can_sign_in_to_the_staff_workspace(): void
    {
        $this->artisan('barangayassist:create-staff', ['name' => 'Test Reviewer', 'email' => 'reviewer@example.test', '--role' => Role::AUTHORIZED_PERSONNEL])
            ->expectsQuestion('Password (min. 12 characters)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertSuccessful();

        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Referer', 'http://localhost:5173/')
            ->postJson('/api/v1/auth/login', ['email' => 'reviewer@example.test', 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.role.role_key', Role::AUTHORIZED_PERSONNEL);

        $this->getJson('/api/v1/staff/concerns')->assertOk();
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.configuration', null);
    }
}
