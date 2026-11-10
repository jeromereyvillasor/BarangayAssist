<?php

namespace Database\Factories;

use App\Models\Barangay;
use App\Models\Office;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test-only factory. Office names are clearly test data ("Test Office 123");
 * they never describe real LGU offices.
 *
 * @extends Factory<Office>
 */
class OfficeFactory extends Factory
{
    public function definition(): array
    {
        return [
            // NULL = a municipal-level office.
            'barangay_id' => null,
            'office_name' => 'Test Office '.fake()->unique()->numberBetween(100, 999999),
            'description' => null,
            'status' => 'active',
        ];
    }

    /** A barangay-level office. */
    public function inBarangay(Barangay|int $barangay): static
    {
        return $this->state(fn () => [
            'barangay_id' => $barangay instanceof Barangay ? $barangay->barangay_id : $barangay,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => 'inactive']);
    }
}
