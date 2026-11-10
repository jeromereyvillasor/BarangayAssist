<?php

namespace Tests\Feature\Admin;

use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class StaffAccountManagementTest extends AdminTestCase
{
    private const PASSWORD = 'correct-horse-battery';

    /** @return array<string, string> */
    private function newAccount(array $overrides = []): array
    {
        return [
            'full_name' => 'Test Reviewer',
            'email' => 'Reviewer@Example.test',
            'role' => Role::AUTHORIZED_PERSONNEL,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            ...$overrides,
        ];
    }

    public function test_only_administrators_may_manage_accounts(): void
    {
        $staff = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create();

        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/users');
        $this->assertOnlyAdministratorsMay('POST', '/api/v1/admin/users', $this->newAccount());
        $this->assertOnlyAdministratorsMay('PATCH', "/api/v1/admin/users/{$staff->user_id}", ['account_status' => 'inactive']);
        $this->assertOnlyAdministratorsMay('POST', "/api/v1/admin/users/{$staff->user_id}/password", ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);

        $this->assertSame('active', $staff->fresh()->account_status);
        $this->assertSame(0, User::where('email', 'reviewer@example.test')->count());
    }

    public function test_administrator_creates_staff_accounts_with_hashed_passwords(): void
    {
        $this->actingAsAdmin();

        $response = $this->postJson('/api/v1/admin/users', $this->newAccount())
            ->assertCreated()
            ->assertJsonPath('data.email', 'reviewer@example.test')
            ->assertJsonPath('data.role.role_key', Role::AUTHORIZED_PERSONNEL)
            ->assertJsonPath('data.account_status', 'active')
            ->assertJsonPath('data.editable', true);
        $this->assertStringNotContainsString('password', strtolower(json_encode($response->json('data'))));
        $this->assertStringNotContainsString(self::PASSWORD, $response->getContent());

        $account = User::where('email', 'reviewer@example.test')->sole();
        $this->assertSame('bcrypt', password_get_info($account->password_hash)['algoName']);
        $this->assertTrue(password_verify(self::PASSWORD, $account->password_hash));

        $this->postJson('/api/v1/admin/users', $this->newAccount(['email' => 'worker@example.test', 'role' => Role::ASSIGNED_PERSONNEL]))
            ->assertCreated()->assertJsonPath('data.role.role_key', Role::ASSIGNED_PERSONNEL);
    }

    public function test_administrator_and_resident_accounts_cannot_be_created_from_the_web(): void
    {
        $this->actingAsAdmin();

        foreach ([Role::ADMINISTRATOR, Role::RESIDENT, 'superuser'] as $role) {
            $this->postJson('/api/v1/admin/users', $this->newAccount(['role' => $role]))
                ->assertStatus(422)->assertJsonValidationErrors(['role']);
        }

        $this->assertSame(0, User::where('email', 'reviewer@example.test')->count());
    }

    public function test_account_creation_validation(): void
    {
        $this->actingAsAdmin();
        User::factory()->create(['email' => 'taken@example.test']);

        $this->postJson('/api/v1/admin/users', $this->newAccount(['email' => 'TAKEN@example.test']))->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->postJson('/api/v1/admin/users', $this->newAccount(['email' => 'not-an-email']))->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->postJson('/api/v1/admin/users', $this->newAccount(['full_name' => '']))->assertStatus(422)->assertJsonValidationErrors(['full_name']);
        $this->postJson('/api/v1/admin/users', $this->newAccount(['password' => 'short-pass', 'password_confirmation' => 'short-pass']))->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->postJson('/api/v1/admin/users', $this->newAccount(['password_confirmation' => 'different-horse-battery']))->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->postJson('/api/v1/admin/users', $this->newAccount(['account_status' => 'locked']))->assertStatus(422)->assertJsonValidationErrors(['account_status']);
    }

    public function test_administrator_edits_a_staff_account(): void
    {
        $this->actingAsAdmin();
        $staff = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create(['password_hash' => 'original-password-1']);
        $hashBefore = $staff->fresh()->password_hash;

        $this->patchJson("/api/v1/admin/users/{$staff->user_id}", ['full_name' => 'Renamed Staff', 'email' => 'Renamed@Example.test', 'role' => Role::AUTHORIZED_PERSONNEL])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Renamed Staff')
            ->assertJsonPath('data.email', 'renamed@example.test')
            ->assertJsonPath('data.role.role_key', Role::AUTHORIZED_PERSONNEL);

        $this->assertSame($hashBefore, $staff->fresh()->password_hash, 'Editing details must not change the password.');
        $this->patchJson("/api/v1/admin/users/{$staff->user_id}", ['password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])
            ->assertStatus(422)->assertJsonValidationErrors(['password']);
    }

    public function test_a_staff_account_cannot_be_promoted_to_administrator_or_resident(): void
    {
        $this->actingAsAdmin();
        $staff = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();

        foreach ([Role::ADMINISTRATOR, Role::RESIDENT] as $role) {
            $this->patchJson("/api/v1/admin/users/{$staff->user_id}", ['role' => $role])->assertStatus(422)->assertJsonValidationErrors(['role']);
        }

        $this->assertTrue($staff->fresh()->hasRole(Role::AUTHORIZED_PERSONNEL));
    }

    public function test_administrator_accounts_including_their_own_are_read_only_on_the_web(): void
    {
        $self = $this->actingAsAdmin();
        $otherAdmin = User::factory()->role(Role::ADMINISTRATOR)->create();

        foreach ([$self, $otherAdmin] as $admin) {
            $before = $admin->fresh()->getAttributes();

            $this->patchJson("/api/v1/admin/users/{$admin->user_id}", ['account_status' => 'inactive'])->assertForbidden();
            $this->patchJson("/api/v1/admin/users/{$admin->user_id}", ['role' => Role::AUTHORIZED_PERSONNEL])->assertForbidden();
            // Invalid input still gets 403, not a validation response, for a non-editable account.
            $this->patchJson("/api/v1/admin/users/{$admin->user_id}", ['email' => 'not-an-email'])->assertForbidden();
            $this->postJson("/api/v1/admin/users/{$admin->user_id}/password", ['password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])->assertForbidden();

            $this->assertSame($before, $admin->fresh()->getAttributes());
        }

        $this->getJson('/api/v1/admin/users?role=administrator')
            ->assertOk()
            ->assertJsonPath('data.0.editable', false);
    }

    public function test_resident_accounts_are_read_only_on_the_web(): void
    {
        $this->actingAsAdmin();
        $resident = User::factory()->role(Role::RESIDENT)->create();

        $this->patchJson("/api/v1/admin/users/{$resident->user_id}", ['role' => Role::AUTHORIZED_PERSONNEL])->assertForbidden();
        $this->assertTrue($resident->fresh()->hasRole(Role::RESIDENT));
    }

    public function test_deactivated_or_locked_accounts_are_blocked_on_their_next_request(): void
    {
        $staff = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();

        foreach (['inactive', 'locked'] as $status) {
            $this->actingAsAdmin();
            $this->patchJson("/api/v1/admin/users/{$staff->user_id}", ['account_status' => $status])
                ->assertOk()->assertJsonPath('data.account_status', $status);

            Sanctum::actingAs($staff->fresh());
            $this->getJson('/api/v1/staff/concerns')->assertForbidden()->assertJsonPath('message', 'This account is not active.');
        }

        $this->actingAsAdmin();
        $this->patchJson("/api/v1/admin/users/{$staff->user_id}", ['account_status' => 'active'])->assertOk();
        Sanctum::actingAs($staff->fresh());
        $this->getJson('/api/v1/staff/concerns')->assertOk();
    }

    public function test_administrator_resets_a_staff_password(): void
    {
        $this->actingAsAdmin();
        $staff = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create(['password_hash' => 'original-password-1']);

        $this->postJson("/api/v1/admin/users/{$staff->user_id}/password", ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->postJson("/api/v1/admin/users/{$staff->user_id}/password", ['password' => 'new-password-123', 'password_confirmation' => 'different-pass-123'])
            ->assertStatus(422)->assertJsonValidationErrors(['password']);

        $response = $this->postJson("/api/v1/admin/users/{$staff->user_id}/password", ['password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])
            ->assertOk()->assertExactJson(['success' => true, 'data' => ['password_reset' => true]]);

        $this->assertStringNotContainsString('new-password-123', $response->getContent());
        $hash = $staff->fresh()->password_hash;
        $this->assertSame('bcrypt', password_get_info($hash)['algoName']);
        $this->assertTrue(password_verify('new-password-123', $hash));
        $this->assertFalse(password_verify('original-password-1', $hash));
    }

    public function test_list_filters_shows_office_links_and_never_exposes_hashes(): void
    {
        $this->actingAsAdmin();
        $staff = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create(['full_name' => 'Findable Worker']);
        $office = Office::create(['office_name' => 'Test Office']);
        Personnel::create(['user_id' => $staff->user_id, 'office_id' => $office->office_id, 'position' => 'Test position']);
        User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create(['account_status' => 'inactive']);

        $response = $this->getJson('/api/v1/admin/users')->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertStringNotContainsString('$2y$', $response->getContent());
        $this->assertStringNotContainsString('password_hash', $response->getContent());

        $this->getJson('/api/v1/admin/users?search=findable')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.offices.0.office_name', 'Test Office');
        $this->getJson('/api/v1/admin/users?role=assigned_personnel')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/users?status=inactive')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/users?role=superuser')->assertStatus(422);
    }

    /** Stores a session row for the user, as the "database" session driver would. */
    private function storeSession(User $user): string
    {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->user_id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => base64_encode('test'), 'last_activity' => time(),
        ]);

        return $id;
    }

    private function sessionCount(User $user): int
    {
        return DB::table('sessions')->where('user_id', $user->user_id)->count();
    }

    public function test_password_reset_ends_only_the_target_accounts_sessions(): void
    {
        config(['session.driver' => 'database']);
        $admin = $this->actingAsAdmin();
        $target = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();
        $bystander = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create();
        $this->storeSession($target);
        $this->storeSession($target);
        $this->storeSession($bystander);
        $this->storeSession($admin);

        $this->postJson("/api/v1/admin/users/{$target->user_id}/password", ['password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])
            ->assertOk();

        $this->assertSame(0, $this->sessionCount($target), "The reset account's sessions must be ended.");
        $this->assertSame(1, $this->sessionCount($bystander), "Other accounts' sessions must remain.");
        $this->assertSame(1, $this->sessionCount($admin), "The administrator's own session must remain.");
    }

    public function test_a_rejected_password_reset_keeps_existing_sessions(): void
    {
        config(['session.driver' => 'database']);
        $this->actingAsAdmin();
        $target = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();
        $this->storeSession($target);

        $this->postJson("/api/v1/admin/users/{$target->user_id}/password", ['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422);

        $this->assertSame(1, $this->sessionCount($target));
    }

    public function test_deactivating_or_locking_an_account_ends_its_sessions(): void
    {
        config(['session.driver' => 'database']);
        $this->actingAsAdmin();

        foreach (['inactive', 'locked'] as $status) {
            $target = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create();
            $bystander = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create();
            $this->storeSession($target);
            $this->storeSession($bystander);

            $this->patchJson("/api/v1/admin/users/{$target->user_id}", ['account_status' => $status])->assertOk();

            $this->assertSame(0, $this->sessionCount($target), "Setting the account to {$status} must end its sessions.");
            $this->assertSame(1, $this->sessionCount($bystander));
        }
    }

    public function test_other_account_edits_keep_existing_sessions(): void
    {
        config(['session.driver' => 'database']);
        $this->actingAsAdmin();
        $target = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create();
        $this->storeSession($target);

        $this->patchJson("/api/v1/admin/users/{$target->user_id}", ['full_name' => 'Renamed Staff', 'role' => Role::AUTHORIZED_PERSONNEL])->assertOk();
        $this->patchJson("/api/v1/admin/users/{$target->user_id}", ['account_status' => 'active'])->assertOk();

        $this->assertSame(1, $this->sessionCount($target));
    }

    public function test_session_ending_is_skipped_for_drivers_that_cannot_list_sessions_by_user(): void
    {
        config(['session.driver' => 'file']);
        $this->actingAsAdmin();
        $target = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create();
        $this->storeSession($target);

        $this->postJson("/api/v1/admin/users/{$target->user_id}/password", ['password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])->assertOk();

        $this->assertSame(1, $this->sessionCount($target), 'Without the database driver the table is not the session store, so it is left untouched.');
        $this->assertTrue(password_verify('new-password-123', $target->fresh()->password_hash));
    }

    public function test_accounts_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $staff = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create();

        $this->deleteJson("/api/v1/admin/users/{$staff->user_id}")->assertStatus(405);
        $this->assertNotNull($staff->fresh());
    }
}
