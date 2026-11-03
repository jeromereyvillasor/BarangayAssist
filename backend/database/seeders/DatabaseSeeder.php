<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds reference data only. Every seeder is idempotent: running
 * `php artisan db:seed` again never duplicates or resets records.
 *
 * No user accounts are seeded. Create the first administrator with:
 *   php artisan barangayassist:create-admin
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            BarangaySeeder::class,
            ConcernCategorySeeder::class,
        ]);
    }
}
