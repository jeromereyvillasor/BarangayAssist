<?php

namespace Database\Factories;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test-only factory. Each generated user gets a random password, so no
 * shared default credential exists even in development databases.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'role_id' => fn () => Role::where('role_key', Role::AUTHORIZED_PERSONNEL)->value('role_id'),
            'full_name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password_hash' => Str::password(16),
            'account_status' => 'active',
        ];
    }

    public function role(string $roleKey): static
    {
        return $this->state(fn () => [
            'role_id' => Role::where('role_key', $roleKey)->value('role_id'),
        ]);
    }
}
