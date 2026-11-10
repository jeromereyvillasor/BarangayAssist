<?php

namespace Database\Factories;

use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test-only factory. By default it creates an Assigned Personnel account in a
 * new test office, the combination the concern workflow assigns work to.
 *
 * @extends Factory<Personnel>
 */
class PersonnelFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->role(Role::ASSIGNED_PERSONNEL),
            'office_id' => Office::factory(),
            'position' => 'Test position',
            'status' => 'active',
        ];
    }

    public function inOffice(Office $office): static
    {
        return $this->state(fn () => ['office_id' => $office->office_id]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => 'inactive']);
    }
}
