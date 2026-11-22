<?php

namespace Tests\Feature\Seeders;

use App\Models\Assignment;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\RoutingConfigurationService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoRoutingSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Feature\Concerns\ConcernTestHelpers;

/**
 * The development-only demo seeder: offices, accounts, memberships, and routing rules
 * that let a concern be routed and assigned. In-memory test database only.
 */
class DemoRoutingSeederTest extends AdminTestCase
{
    use ConcernTestHelpers;

    private const PASSWORD = 'demo-password-for-tests';

    private function runSeeder(): DemoRoutingSeeder
    {
        putenv('DEMO_PASSWORD='.self::PASSWORD);
        $_ENV['DEMO_PASSWORD'] = $_SERVER['DEMO_PASSWORD'] = self::PASSWORD;
        $seeder = app(DemoRoutingSeeder::class);
        $seeder->run();

        return $seeder;
    }

    protected function tearDown(): void
    {
        putenv('DEMO_PASSWORD');
        unset($_ENV['DEMO_PASSWORD'], $_SERVER['DEMO_PASSWORD']);
        parent::tearDown();
    }

    public function test_it_creates_routed_offices_accounts_and_memberships_for_every_category(): void
    {
        $seeder = $this->runSeeder();

        $this->assertCount(6, $seeder->created);
        $this->assertSame([], $seeder->skipped);
        $routing = app(RoutingConfigurationService::class);

        foreach (DemoRoutingSeeder::OFFICES as $category => [$officeName, $prefix]) {
            $office = Office::where('office_name', $officeName)->sole();
            $this->assertSame([null, 'active'], [$office->barangay_id, $office->status], "{$officeName} is an active municipal office");

            $user = User::where('email', "{$prefix}.demo@barangayassist.test")->sole();
            $this->assertTrue($user->hasRole(Role::ASSIGNED_PERSONNEL));
            $this->assertSame('active', $user->account_status);
            $this->assertTrue(Hash::check(self::PASSWORD, $user->password_hash));

            $personnel = Personnel::where('user_id', $user->user_id)->sole();
            $this->assertSame([$office->office_id, 'active'], [$personnel->office_id, $personnel->status]);

            $decision = $routing->municipalDestination(ConcernCategory::where('category_name', $category)->value('category_id'));
            $this->assertSame($office->office_id, $decision->officeId(), "{$category} routes to {$officeName}");
            $this->assertSame($personnel->personnel_id, $decision->rule->personnel_id, 'suggested default personnel');
            $this->assertSame([$personnel->personnel_id], $routing->assignablePersonnel($office->office_id)->pluck('personnel_id')->all());
        }

        $reviewer = User::where('email', DemoRoutingSeeder::REVIEWER_EMAIL)->sole();
        $this->assertTrue($reviewer->hasRole(Role::AUTHORIZED_PERSONNEL));
        $this->assertSame(0, Personnel::where('user_id', $reviewer->user_id)->count(), 'the reviewer belongs to no office');

        $this->assertTrue(collect($routing->coverage())->every(fn (array $c) => $c['routing_status'] === 'routed' && $c['assignable_personnel'] === 1));
        $this->assertSame(0, User::where('email', 'like', '%@barangayassist.test')->whereHas('role', fn ($q) => $q->where('role_key', Role::ADMINISTRATOR))->count(), 'no administrator is created');
    }

    public function test_running_it_again_creates_nothing_and_changes_no_password(): void
    {
        $this->runSeeder();
        $counts = [User::count(), Office::count(), Personnel::count(), RoutingDestination::count()];
        User::where('email', DemoRoutingSeeder::REVIEWER_EMAIL)->update(['password_hash' => Hash::make('changed-by-the-owner')]);

        putenv('DEMO_PASSWORD=another-password-123');
        $_ENV['DEMO_PASSWORD'] = $_SERVER['DEMO_PASSWORD'] = 'another-password-123';
        $second = app(DemoRoutingSeeder::class);
        $second->run();

        $this->assertSame([], $second->created);
        $this->assertSame([], $second->skipped);
        $this->assertSame($counts, [User::count(), Office::count(), Personnel::count(), RoutingDestination::count()]);
        $this->assertTrue(Hash::check('changed-by-the-owner', User::where('email', DemoRoutingSeeder::REVIEWER_EMAIL)->value('password_hash')));
    }

    public function test_the_explicit_reset_switch_sets_the_password_of_the_demo_accounts_only(): void
    {
        $this->runSeeder();
        $other = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create(['email' => 'reviewer.test@barangayassist.test', 'password_hash' => 'other-reviewer-password']);
        $admin = User::factory()->role(Role::ADMINISTRATOR)->create(['password_hash' => 'administrator-password']);
        User::where('email', 'like', '%.demo@barangayassist.test')->update(['password_hash' => Hash::make('forgotten-random-password')]);
        $counts = [User::count(), Office::count(), Personnel::count(), RoutingDestination::count()];

        foreach (['DEMO_PASSWORD' => 'BarangayDemo2026!', 'DEMO_RESET_PASSWORD' => '1'] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        try {
            $seeder = app(DemoRoutingSeeder::class);
            $seeder->run();
        } finally {
            putenv('DEMO_RESET_PASSWORD');
            unset($_ENV['DEMO_RESET_PASSWORD'], $_SERVER['DEMO_RESET_PASSWORD']);
        }

        $this->assertCount(6, $seeder->reset);
        $this->assertSame([], $seeder->created);
        foreach (User::where('email', 'like', '%.demo@barangayassist.test')->get() as $demo) {
            $this->assertTrue(Hash::check('BarangayDemo2026!', $demo->password_hash), $demo->email);
        }
        $this->assertTrue(Hash::check('other-reviewer-password', $other->fresh()->password_hash), 'a non-demo account is never touched');
        $this->assertTrue(Hash::check('administrator-password', $admin->fresh()->password_hash));
        $this->assertSame($counts, [User::count(), Office::count(), Personnel::count(), RoutingDestination::count()], 'nothing else is created');
    }

    public function test_the_reset_switch_requires_demo_password_and_nothing_resets_without_it(): void
    {
        $this->runSeeder();
        User::where('email', DemoRoutingSeeder::REVIEWER_EMAIL)->update(['password_hash' => Hash::make('kept-password-123')]);

        putenv('DEMO_PASSWORD');
        unset($_ENV['DEMO_PASSWORD'], $_SERVER['DEMO_PASSWORD']);
        putenv('DEMO_RESET_PASSWORD=1');
        $_ENV['DEMO_RESET_PASSWORD'] = $_SERVER['DEMO_RESET_PASSWORD'] = '1';
        try {
            app(DemoRoutingSeeder::class)->run();
            $this->fail('A reset without DEMO_PASSWORD was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('needs DEMO_PASSWORD', $e->getMessage());
        } finally {
            putenv('DEMO_RESET_PASSWORD');
            unset($_ENV['DEMO_RESET_PASSWORD'], $_SERVER['DEMO_RESET_PASSWORD']);
        }

        $this->runSeeder();
        $this->assertTrue(Hash::check('kept-password-123', User::where('email', DemoRoutingSeeder::REVIEWER_EMAIL)->value('password_hash')), 'without the switch, passwords are kept');
    }

    public function test_existing_routing_and_records_are_never_overridden(): void
    {
        $infrastructure = ConcernCategory::where('category_name', 'Infrastructure')->value('category_id');
        $sanitation = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');
        $realOffice = Office::create(['office_name' => 'Existing Engineering Office']);
        $realRule = RoutingDestination::create(['category_id' => $infrastructure, 'office_id' => $realOffice->office_id]);
        $inactiveOffice = Office::create(['office_name' => 'Sanitation Office', 'status' => 'inactive']);
        $legacy = RoutingDestination::create(['category_id' => $sanitation, 'office_id' => $realOffice->office_id, 'barangay_id' => 28]);
        $clash = User::factory()->role(Role::ADMINISTRATOR)->create(['email' => 'health.staff.demo@barangayassist.test']);
        $before = [Office::count(), RoutingDestination::count()];

        $seeder = $this->runSeeder();

        // Infrastructure keeps its existing route; nothing demo is created for it.
        $this->assertSame($realOffice->office_id, app(RoutingConfigurationService::class)->municipalDestination($infrastructure)->officeId());
        $this->assertSame('active', $realRule->fresh()->status);
        $this->assertNull(Office::where('office_name', 'Infrastructure Office')->first());
        $this->assertNull(User::where('email', 'infrastructure.staff.demo@barangayassist.test')->first());
        // The inactive Sanitation Office, the legacy rule, and the clashing account are untouched.
        $this->assertSame('inactive', $inactiveOffice->fresh()->status);
        $this->assertSame(['active', 28], [$legacy->fresh()->status, $legacy->fresh()->barangay_id]);
        $this->assertTrue($clash->fresh()->hasRole(Role::ADMINISTRATOR));
        $this->assertSame(0, Personnel::where('user_id', $clash->user_id)->count());

        $this->assertCount(3, $seeder->skipped);
        $this->assertSame([$before[0] + 3, $before[1] + 2], [Office::count(), RoutingDestination::count()], 'only Environment and Public Safety get rules, plus the Health office without one');
    }

    public function test_it_refuses_production_and_short_passwords(): void
    {
        $this->app['env'] = 'production';
        try {
            $this->runSeeder();
            $this->fail('The demo seeder ran in production.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('never runs in production', $e->getMessage());
        }
        $this->app['env'] = 'testing';

        putenv('DEMO_PASSWORD=short');
        $_ENV['DEMO_PASSWORD'] = $_SERVER['DEMO_PASSWORD'] = 'short';
        $this->expectExceptionMessage('at least 12 characters');
        app(DemoRoutingSeeder::class)->run();
    }

    public function test_the_production_seeder_creates_no_demo_accounts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::where('email', 'like', '%@barangayassist.test')->count());
        $this->assertSame(0, Office::count());
    }

    public function test_the_demo_accounts_route_and_handle_a_concern_end_to_end(): void
    {
        $this->runSeeder();
        $this->submitConcern()->assertCreated();
        $concern = Concern::sole();
        $infrastructure = ConcernCategory::where('category_name', 'Infrastructure')->value('category_id');
        $reviewer = User::where('email', DemoRoutingSeeder::REVIEWER_EMAIL)->sole();
        $staff = User::where('email', 'infrastructure.staff.demo@barangayassist.test')->sole();
        $office = Office::where('office_name', 'Infrastructure Office')->sole();

        // The reviewer confirms Infrastructure: routed, not yet assigned.
        Sanctum::actingAs($reviewer);
        $this->postJson("/api/v1/staff/concerns/{$concern->concern_id}/review", ['ai_id' => null, 'category_id' => $infrastructure])
            ->assertOk()->assertJsonPath('data.status', 'for_review')->assertJsonPath('data.routing.office', 'Infrastructure Office');
        $options = $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}/routing-options?category_id={$infrastructure}")
            ->assertOk()->assertJsonPath('data.routing.status', 'routed')->json('data.destinations.0');
        $this->assertSame($staff->personnel()->value('personnel_id'), $options['default_personnel_id']);

        // The reviewer assigns the demo staff of the routed office.
        $this->postJson("/api/v1/staff/concerns/{$concern->concern_id}/review", [
            'ai_id' => null, 'category_id' => $infrastructure, 'office_id' => $office->office_id, 'personnel_id' => $options['default_personnel_id'],
        ])->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.assignment.personnel', 'Demo Infrastructure Staff');

        // The demo staff sees it on the dashboard, starts work, and resolves it.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.concerns.total', 1);
        $url = "/api/v1/staff/concerns/{$concern->concern_id}/status";
        $this->postJson($url, ['status' => 'in_progress', 'expected_status' => 'assigned'])->assertOk();
        $this->postJson($url, ['status' => 'resolved', 'expected_status' => 'in_progress', 'remarks' => 'The streetlight was repaired by the demo crew.'])->assertOk();

        // Another office's demo staff cannot see it.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::where('email', 'sanitation.staff.demo@barangayassist.test')->sole());
        $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertForbidden();

        $this->assertSame(['resolved', 1], [$concern->fresh()->status, Assignment::count()]);
    }

    public function test_the_artisan_command_prints_the_new_accounts_and_password_once(): void
    {
        putenv('DEMO_PASSWORD='.self::PASSWORD);
        $_ENV['DEMO_PASSWORD'] = $_SERVER['DEMO_PASSWORD'] = self::PASSWORD;

        $this->artisan('db:seed', ['--class' => DemoRoutingSeeder::class, '--force' => true])
            ->expectsOutputToContain('Demo data only')
            ->expectsOutputToContain('infrastructure.staff.demo@barangayassist.test')
            ->expectsOutputToContain(DemoRoutingSeeder::REVIEWER_EMAIL)
            ->expectsOutputToContain('Password for the new accounts above: '.self::PASSWORD)
            ->assertSuccessful();

        $this->artisan('db:seed', ['--class' => DemoRoutingSeeder::class, '--force' => true])
            ->expectsOutputToContain('No new accounts were created')
            ->doesntExpectOutputToContain('Password for the new accounts above')
            ->assertSuccessful();
    }

    public function test_demo_accounts_can_sign_in_with_the_printed_password(): void
    {
        $this->runSeeder();
        config(['sanctum.stateful' => ['localhost:5173']]);

        $this->withHeader('Referer', 'http://localhost:5173/')
            ->postJson('/api/v1/auth/login', ['email' => 'infrastructure.staff.demo@barangayassist.test', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('data.role.role_key', Role::ASSIGNED_PERSONNEL);
    }
}
