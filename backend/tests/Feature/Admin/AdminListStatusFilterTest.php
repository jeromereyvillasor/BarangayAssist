<?php

namespace Tests\Feature\Admin;

use App\Models\Role;
use App\Models\User;

/** Each list accepts only the status values its record type supports. */
class AdminListStatusFilterTest extends AdminTestCase
{
    private const ACTIVE_INACTIVE_LISTS = [
        '/api/admin/offices',
        '/api/admin/personnel',
        '/api/admin/routing-destinations',
        '/api/admin/categories',
        '/api/admin/barangays',
    ];

    public function test_lists_without_a_locked_status_reject_it(): void
    {
        $this->actingAsAdmin();

        foreach (self::ACTIVE_INACTIVE_LISTS as $uri) {
            $this->getJson("{$uri}?status=locked")->assertStatus(422)->assertJsonValidationErrors(['status']);
            $this->getJson("{$uri}?status=deleted")->assertStatus(422)->assertJsonValidationErrors(['status']);
            $this->getJson("{$uri}?status=active")->assertOk();
            $this->getJson("{$uri}?status=inactive")->assertOk();
        }
    }

    public function test_staff_accounts_accept_the_locked_status(): void
    {
        $this->actingAsAdmin();
        User::factory()->role(Role::ASSIGNED_PERSONNEL)->create(['account_status' => 'locked']);

        $this->getJson('/api/admin/users?status=locked')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/users?status=deleted')->assertStatus(422)->assertJsonValidationErrors(['status']);
    }
}
