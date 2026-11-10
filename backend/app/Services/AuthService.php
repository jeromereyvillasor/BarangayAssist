<?php

namespace App\Services;

use App\Models\LoginAttempt;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Staff sign-in for the Sanctum SPA (session cookie) guard.
 *
 * - At most MAX_ATTEMPTS failed attempts per email + IP within DECAY_SECONDS.
 * - At most ACCOUNT_MAX_FAILURES failed attempts per email (from any IP) within
 *   ACCOUNT_DECAY_SECONDS, so guesses spread over many addresses are limited too.
 *   It counts every submitted email, registered or not, so a 429 never reveals
 *   whether an account exists. A successful sign-in clears both counters.
 * - Every attempt is recorded in login_attempts.
 * - Only active accounts with a staff role may sign in.
 */
class AuthService
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 60;

    /** Failed attempts per account (normalized email), from any IP. */
    public const ACCOUNT_MAX_FAILURES = 10;

    public const ACCOUNT_DECAY_SECONDS = 900;

    /** A syntactically valid bcrypt hash that matches no password; used only for timing equalisation. */
    private const TIMING_DUMMY_HASH = '$2y$12$aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** Roles that may use the staff sign-in. Resident accounts are not part of this workflow. */
    public const STAFF_ROLES = Role::STAFF_ROLES;

    public function login(Request $request, string $email, string $password): User
    {
        $throttleKey = $this->throttleKey($email, $request->ip());
        $accountKey = $this->accountThrottleKey($email);

        foreach ([$throttleKey => self::MAX_ATTEMPTS, $accountKey => self::ACCOUNT_MAX_FAILURES] as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                $this->record($email, $request->ip(), false);
                $seconds = RateLimiter::availableIn($key);

                throw new HttpException(429, "Too many sign-in attempts. Try again in {$seconds} seconds.", null, ['Retry-After' => $seconds]);
            }
        }

        $user = User::with('role')->where('email', $email)->first();

        if ($user === null) {
            // Still run a bcrypt check so the response time does not reveal
            // which email addresses are registered.
            Hash::check($password, self::TIMING_DUMMY_HASH);
            $valid = false;
        } else {
            $valid = Hash::check($password, $user->getAuthPassword());
        }

        if (! $valid) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);
            RateLimiter::hit($accountKey, self::ACCOUNT_DECAY_SECONDS);
            $this->record($email, $request->ip(), false);

            throw ValidationException::withMessages(['email' => 'The email address or password is incorrect.']);
        }

        // Status and role are only disclosed after the password is verified.
        if (! $user->isActive()) {
            $this->record($email, $request->ip(), false);

            throw new AccessDeniedHttpException('This account is not active. Contact the LGU administrator.');
        }

        if (! $user->hasRole(...self::STAFF_ROLES)) {
            $this->record($email, $request->ip(), false);

            throw new AccessDeniedHttpException('This sign-in is for authorized LGU and barangay personnel only.');
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($accountKey);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();
        $this->record($email, $request->ip(), true);

        return $user;
    }

    public function logout(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function throttleKey(string $email, ?string $ip): string
    {
        return 'login:'.$this->normalizedEmail($email).'|'.$ip;
    }

    private function accountThrottleKey(string $email): string
    {
        return 'login-account:'.$this->normalizedEmail($email);
    }

    private function normalizedEmail(string $email): string
    {
        return Str::transliterate(Str::lower(trim($email)));
    }

    private function record(string $email, ?string $ip, bool $succeeded): void
    {
        LoginAttempt::create([
            'email' => Str::limit($email, 190, ''),
            'ip_address' => (string) $ip,
            'succeeded' => $succeeded,
        ]);
    }
}
