<?php

namespace Tests\Feature\Security;

use App\Models\Role;
use App\Models\User;
use App\Services\AuthService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * CP-07 L1: failed sign-ins are limited per account (normalized email), from any
 * IP address, in addition to the existing per email + IP and per IP limits.
 * Each attempt below comes from its own IP, so only the per-account limit applies.
 */
class AccountSignInLimitTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-staple';

    private int $ip = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Referer', 'http://localhost:5173/');
    }

    private function staff(string $email = 'reviewer@limit.test'): User
    {
        return User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create(['email' => $email, 'password_hash' => self::PASSWORD]);
    }

    /** A sign-in attempt from a new IP address each time. */
    private function attempt(string $email, string $password): TestResponse
    {
        $this->ip++;
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => '10.20.'.intdiv($this->ip, 250).'.'.($this->ip % 250 + 1)])
            ->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    private function failSignIns(string $email, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->attempt($email, 'wrong-password-123')->assertUnprocessable();
        }
    }

    public function test_the_account_is_limited_after_ten_failures_from_different_ips(): void
    {
        $this->assertSame(10, AuthService::ACCOUNT_MAX_FAILURES);
        $this->assertSame(900, AuthService::ACCOUNT_DECAY_SECONDS);
        $user = $this->staff();

        $this->failSignIns($user->email, 10);

        // Even the correct password is refused until the window passes.
        $response = $this->attempt($user->email, self::PASSWORD)->assertStatus(429)->assertJsonPath('success', false);
        $this->assertMatchesRegularExpression('/^Too many sign-in attempts\. Try again in \d+ seconds\.$/', $response->json('message'));
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(900, (int) $response->headers->get('Retry-After'));
        $this->assertGuest('web');
    }

    public function test_nine_failures_still_allow_the_correct_password(): void
    {
        $user = $this->staff();

        $this->failSignIns($user->email, 9);

        $this->attempt($user->email, self::PASSWORD)->assertOk()->assertJsonPath('data.user_id', $user->user_id);
    }

    public function test_a_successful_sign_in_clears_the_account_counter(): void
    {
        $user = $this->staff();

        $this->failSignIns($user->email, 9);
        $this->attempt($user->email, self::PASSWORD)->assertOk();

        // The counter started again: nine more failures still leave the account usable.
        $this->failSignIns($user->email, 9);
        $this->attempt($user->email, self::PASSWORD)->assertOk();
    }

    public function test_the_limit_ends_after_fifteen_minutes(): void
    {
        $user = $this->staff();
        $this->failSignIns($user->email, 10);
        $this->attempt($user->email, self::PASSWORD)->assertStatus(429);

        $this->travel(AuthService::ACCOUNT_DECAY_SECONDS + 1)->seconds();

        $this->attempt($user->email, self::PASSWORD)->assertOk();
    }

    public function test_letter_case_and_spaces_do_not_create_a_separate_counter(): void
    {
        $user = $this->staff('reviewer@limit.test');

        $this->failSignIns('Reviewer@Limit.TEST', 5);
        $this->failSignIns(' reviewer@limit.test ', 5);

        $this->attempt('reviewer@limit.test', self::PASSWORD)->assertStatus(429);
    }

    public function test_one_account_being_limited_does_not_affect_another(): void
    {
        $first = $this->staff('first@limit.test');
        $second = $this->staff('second@limit.test');

        $this->failSignIns($first->email, 10);

        $this->attempt($first->email, self::PASSWORD)->assertStatus(429);
        $this->attempt($second->email, self::PASSWORD)->assertOk();
    }

    public function test_the_limit_does_not_reveal_whether_an_email_is_registered(): void
    {
        $user = $this->staff();

        $this->failSignIns($user->email, 10);
        $this->failSignIns('nobody@limit.test', 10);

        $registered = $this->attempt($user->email, 'wrong-password-123');
        $unknown = $this->attempt('nobody@limit.test', 'wrong-password-123');

        // Same status, same message (apart from the countdown), same header.
        foreach ([$registered, $unknown] as $response) {
            $response->assertStatus(429)->assertHeader('Retry-After');
            $this->assertMatchesRegularExpression('/^Too many sign-in attempts\. Try again in \d+ seconds\.$/', $response->json('message'));
        }
        $this->assertSame(array_keys($registered->json()), array_keys($unknown->json()));
    }

    public function test_the_existing_email_and_ip_limit_still_applies_first(): void
    {
        $user = $this->staff();

        // Five failures from one IP trigger the older per email + IP limit (60 seconds).
        for ($i = 0; $i < AuthService::MAX_ATTEMPTS; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.99.0.1'])
                ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong-password-123'])->assertUnprocessable();
        }
        $response = $this->withServerVariables(['REMOTE_ADDR' => '10.99.0.1'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertStatus(429);
        $this->assertLessThanOrEqual(AuthService::DECAY_SECONDS, (int) $response->headers->get('Retry-After'));

        // From another IP the account is still usable (5 of 10 account failures used).
        $this->attempt($user->email, self::PASSWORD)->assertOk();
    }
}
