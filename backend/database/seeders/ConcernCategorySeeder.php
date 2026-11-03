<?php

namespace Database\Seeders;

use App\Models\ConcernCategory;
use Illuminate\Database\Seeder;

/**
 * Initial concern categories (Figure 3.11, Administrative Configuration).
 * SUBJECT TO LGU CONFIRMATION.
 *
 * Uses firstOrCreate keyed on the name, so descriptions or status changed
 * by an administrator are never overwritten by re-seeding.
 */
class ConcernCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            'Infrastructure' => 'Roads, lights, facilities',
            'Sanitation' => 'Garbage, drainage, cleanliness',
            'Public Safety' => 'Peace and order, security',
            'Environment' => 'Trees, pollution, flooding',
            'Health and Welfare' => 'Medical, social assistance',
        ];

        foreach ($categories as $name => $description) {
            ConcernCategory::firstOrCreate(['category_name' => $name], ['description' => $description]);
        }
    }
}
