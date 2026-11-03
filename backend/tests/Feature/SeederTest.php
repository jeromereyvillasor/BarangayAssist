<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_twice_does_not_duplicate_records(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(4, Role::count());
        $this->assertSame(36, Barangay::count());
        $this->assertSame(5, ConcernCategory::count());
    }

    public function test_reseeding_preserves_administrator_changes(): void
    {
        $this->seed(DatabaseSeeder::class);
        Barangay::where('barangay_name', 'Tawas')->update(['status' => 'inactive']);
        ConcernCategory::where('category_name', 'Environment')->update(['description' => 'Edited by administrator']);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame('inactive', Barangay::where('barangay_name', 'Tawas')->value('status'));
        $this->assertSame('Edited by administrator', ConcernCategory::where('category_name', 'Environment')->value('description'));
    }

    public function test_no_user_accounts_are_seeded(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::count());
    }
}
