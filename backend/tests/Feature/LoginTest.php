<?php

namespace Tests\Feature;

use App\Models\LoginAttempt;
use App\Models\Role;
use App\Models\User;
use App\Services\AuthService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-staple';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        // Requests from the React app are "stateful" for Sanctum, which gives them a session.
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Referer', 'http://localhost:5173/');
    }

    private function staff(string $role = Role::ADMINISTRATOR, array $attributes = []): User
    {
        return User::factory()->role($role)->create(['password_hash' => self::PASSWORD, ...$attributes]);
    }

    private function login(string $email, string $password = self::PASSWORD)
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function test_staff_can_sign_in_with_valid_credentials(): void
    {
        $user = $this->staff();

        $this->login(strtoupper($user->email))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user_id', $user->user_id)
            ->assertJsonPath('data.role.role_key', Role::ADMINISTRATOR)
            ->assertJsonMissingPath('data.password_hash');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('login_attempts', ['email' => $user->email, 'succeeded' => true]);

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.user_id', $user->user_id);
    }

    public function test_wrong_password_is_rejected_and_recorded(): void
    {
        $user = $this->staff();

        $this->login($user->email, 'wrong-password')
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.email.0', 'The email address or password is incorrect.');

        $this->assertGuest('web');
        $this->assertNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('login_attempts', ['email' => $user->email, 'succeeded' => false]);
    }

    public function test_unknown_email_gets_the_same_generic_error(): void
    {
        $this->login('nobody@example.test')
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'The email address or password is incorrect.');

        $this->assertGuest('web');
    }

    public function test_missing_fields_fail_validation(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_inactive_and_locked_accounts_cannot_sign_in(): void
    {
        foreach (['inactive', 'locked'] as $status) {
            $user = $this->staff(Role::AUTHORIZED_PERSONNEL, ['account_status' => $status]);

            $this->login($user->email)
                ->assertForbidden()
                ->assertJsonPath('message', 'This account is not active. Contact the LGU administrator.');

            $this->assertGuest('web');
            $this->assertNull($user->fresh()->last_login_at);
        }
    }

    public function test_resident_accounts_cannot_use_staff_sign_in(): void
    {
        $user = $this->staff(Role::RESIDENT);

        $this->login($user->email)->assertForbidden();
        $this->assertGuest('web');
    }

    public function test_sign_in_is_rate_limited_after_repeated_failures(): void
    {
        $user = $this->staff();

        for ($i = 0; $i < AuthService::MAX_ATTEMPTS; $i++) {
            $this->login($user->email, 'wrong-password')->assertStatus(422);
        }

        // Even the correct password is refused while the limit is active.
        $this->login($user->email)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('success', false);

        $this->assertGuest('web');
        $this->assertSame(AuthService::MAX_ATTEMPTS + 1, LoginAttempt::where('email', $user->email)->where('succeeded', false)->count());
    }

    public function test_logout_ends_the_session(): void
    {
        $user = $this->staff();
        $this->login($user->email)->assertOk();

        $this->postJson('/api/v1/auth/logout')->assertOk()->assertJsonPath('data.signed_out', true);

        $this->assertGuest('web');

        // A real follow-up request starts with fresh guards; the test app reuses them.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_logout_requires_authentication(): void
    {
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
    }

    public function test_sign_in_requires_a_frontend_session(): void
    {
        $user = $this->staff();

        // No Referer/Origin from a stateful domain: Sanctum provides no session.
        $this->withHeaders(['Referer' => 'http://elsewhere.test/'])
            ->login($user->email)
            ->assertStatus(400);

        $this->assertGuest('web');
    }
}
