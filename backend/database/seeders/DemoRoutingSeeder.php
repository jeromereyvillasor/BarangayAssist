<?php

namespace Database\Seeders;

use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\RoutingConfigurationService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DEVELOPMENT / DEMONSTRATION ONLY. Not part of DatabaseSeeder; run it explicitly:
 *
 *   php artisan db:seed --class=DemoRoutingSeeder
 *
 * Creates what automatic routing needs, so a concern can be routed and assigned:
 * - one municipal office per category, with the provisional names from
 *   REQUIREMENTS_SPECIFICATION.md (the real names must be confirmed by the LGU);
 * - one Authorized Personnel demo reviewer;
 * - one Assigned Personnel demo account per office, linked to that office;
 * - one municipality-wide routing rule per category, with that account as the
 *   suggested default personnel.
 *
 * Every account is fictional and clearly named "Demo …", with an @barangayassist.test
 * address (.test is a reserved, never-routable domain). The password is DEMO_PASSWORD
 * (at least 12 characters) when set, or a random one; it is printed once, for new
 * accounts only.
 *
 * Safe to run again: existing records are reused and never changed, so a second run
 * creates nothing and resets no password. The one exception is explicit: with
 * DEMO_RESET_PASSWORD=1 (and DEMO_PASSWORD set), the password of the six demo accounts
 * listed here, and only those, is set to DEMO_PASSWORD. No other account is ever touched. Existing routing configuration is never
 * overridden: a category that already has an active municipality-wide rule (to any
 * office), or an inactive office or rule with a demo name, is reported and left alone.
 * Nothing is ever deleted. Refuses to run when APP_ENV is production.
 */
class DemoRoutingSeeder extends Seeder
{
    public const DOMAIN = 'barangayassist.test';

    /** Category => [provisional office name, demo account email prefix]. */
    public const OFFICES = [
        'Environment' => ['Environment Office', 'environment.staff'],
        'Health and Welfare' => ['Health and Welfare Office', 'health.staff'],
        'Infrastructure' => ['Infrastructure Office', 'infrastructure.staff'],
        'Public Safety' => ['Public Safety Office', 'safety.staff'],
        'Sanitation' => ['Sanitation Office', 'sanitation.staff'],
    ];

    public const REVIEWER_EMAIL = 'reviewer.demo@'.self::DOMAIN;

    /** @var array<int, array{email: string, role: string, office: ?string}> accounts created by this run */
    public array $created = [];

    /** @var array<int, string> problems that were reported and left unchanged */
    public array $skipped = [];

    /** @var array<int, string> existing demo accounts whose password was reset (DEMO_RESET_PASSWORD=1) */
    public array $reset = [];

    private bool $resetPasswords = false;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoRoutingSeeder never runs in production: it creates demonstration accounts.');
        }

        $this->resetPasswords = filter_var(env('DEMO_RESET_PASSWORD', false), FILTER_VALIDATE_BOOL);
        if ($this->resetPasswords && ! env('DEMO_PASSWORD')) {
            throw new RuntimeException('DEMO_RESET_PASSWORD needs DEMO_PASSWORD, so the new password is known.');
        }

        $password = (string) (env('DEMO_PASSWORD') ?: Str::password(16, symbols: false));
        if (mb_strlen($password) < 12) {
            throw new RuntimeException('DEMO_PASSWORD must be at least 12 characters, like every staff password.');
        }

        DB::transaction(function () use ($password) {
            $this->account('Demo Reviewer', self::REVIEWER_EMAIL, Role::AUTHORIZED_PERSONNEL, $password, null);

            foreach (self::OFFICES as $categoryName => [$officeName, $prefix]) {
                $this->routeCategory($categoryName, $officeName, $prefix.'.demo@'.self::DOMAIN, $password);
            }
        });

        $this->report($password);
    }

    private function routeCategory(string $categoryName, string $officeName, string $email, string $password): void
    {
        $category = ConcernCategory::where('category_name', $categoryName)->first();
        if ($category === null || $category->status !== 'active') {
            $this->skipped[] = "{$categoryName}: the category is missing or inactive; nothing was created for it.";

            return;
        }

        // Existing routing wins: a category already routed elsewhere gets nothing from this seeder.
        $existing = RoutingConfigurationService::activeMunicipalRuleFor($category->category_id);
        $namedOfficeId = Office::whereNull('barangay_id')->where('office_name', $officeName)->value('office_id');
        if ($existing !== null && ($namedOfficeId === null || (int) $existing->office_id !== (int) $namedOfficeId)) {
            $this->skipped[] = "{$categoryName}: already has an active municipality-wide rule (to {$existing->office?->office_name}); nothing was created or changed for it.";

            return;
        }

        $office = Office::firstOrCreate(
            ['barangay_id' => null, 'office_name' => $officeName],
            ['description' => 'Demo office for testing routing. Provisional name; confirm with the LGU.', 'status' => 'active'],
        );
        if ($office->status !== 'active') {
            $this->skipped[] = "{$categoryName}: the office \"{$officeName}\" exists but is inactive; it was left unchanged.";

            return;
        }

        $user = $this->account("Demo {$categoryName} Staff", $email, Role::ASSIGNED_PERSONNEL, $password, $officeName);
        if ($user === null) {
            return;
        }

        $personnel = Personnel::firstOrCreate(
            ['user_id' => $user->user_id, 'office_id' => $office->office_id],
            ['position' => 'Demo field personnel', 'status' => 'active'],
        );

        if ($existing !== null) {
            return; // Already routed to this office.
        }

        $inactive = RoutingDestination::where('category_id', $category->category_id)->where('office_id', $office->office_id)->whereNull('barangay_id')->exists();
        if ($inactive) {
            $this->skipped[] = "{$categoryName}: an inactive rule to {$officeName} already exists; reactivate it on the Routing destinations page if wanted.";

            return;
        }

        RoutingDestination::create([
            'category_id' => $category->category_id,
            'office_id' => $office->office_id,
            'barangay_id' => null,
            'personnel_id' => $personnel->status === 'active' ? $personnel->personnel_id : null,
            'notes' => 'Demo routing rule.',
            'status' => 'active',
        ]);
    }

    /** The account with this email, created with $roleKey when missing; null when it exists with another role. */
    private function account(string $name, string $email, string $roleKey, string $password, ?string $officeName): ?User
    {
        $user = User::with('role')->where('email', $email)->first();
        if ($user !== null) {
            if (! $user->hasRole($roleKey)) {
                $this->skipped[] = "{$email} already exists with another role; it was left unchanged.";

                return null;
            }

            // Only on explicit request, and only for this seeder's own demo emails.
            if ($this->resetPasswords) {
                $user->forceFill(['password_hash' => $password])->save();
                $this->reset[] = $email;
            }

            return $user;
        }

        $user = User::create([
            'role_id' => Role::where('role_key', $roleKey)->value('role_id') ?? throw new RuntimeException("Role {$roleKey} is missing. Run php artisan db:seed first."),
            'full_name' => $name,
            'email' => $email,
            'password_hash' => $password,
            'account_status' => 'active',
        ]);
        $this->created[] = ['email' => $email, 'role' => $roleKey, 'office' => $officeName];

        return $user;
    }

    private function report(string $password): void
    {
        $out = $this->command;
        if ($out === null) {
            return;
        }

        $out->warn('Demo data only: fictional accounts with provisional office names. Do not use in production.');
        foreach ($this->skipped as $line) {
            $out->warn('Skipped: '.$line);
        }
        foreach ($this->reset as $email) {
            $out->info("Password reset to DEMO_PASSWORD: {$email}");
        }
        if ($this->created === [] && $this->reset !== []) {
            $out->info('Sign in with the DEMO_PASSWORD you set.');

            return;
        }
        if ($this->created === []) {
            $out->info('No new accounts were created (they already exist; their passwords were not changed).');

            return;
        }
        $out->table(['Email', 'Role', 'Office'], array_map(fn (array $a) => [$a['email'], $a['role'], $a['office'] ?? '—'], $this->created));
        $out->info('Password for the new accounts above: '.$password);
        $out->info('It is shown only now. Change it on the Staff Accounts page if these accounts are kept.');
    }
}
