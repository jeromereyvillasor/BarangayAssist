<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * System roles (Chapter 3, UML Use-Case actors). Roles are defined by the
 * application, so names and descriptions are kept in sync on every run.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            Role::ADMINISTRATOR => [
                'LGU Administrator',
                'Manages users, barangays, offices, categories, and routing destinations; may also review submissions.',
            ],
            Role::AUTHORIZED_PERSONNEL => [
                'Authorized LGU / Barangay Personnel',
                'Reviews AI recommendations, confirms classification and assignment, and reviews event suggestions.',
            ],
            Role::ASSIGNED_PERSONNEL => [
                'Assigned Personnel',
                'Views concerns assigned to them, updates status, and records progress and resolution notes.',
            ],
            Role::RESIDENT => [
                'Resident / Event Organizer',
                'Reserved for optional resident accounts. Guest submission and reference-number tracking do not require an account.',
            ],
        ];

        foreach ($roles as $key => [$name, $description]) {
            Role::updateOrCreate(['role_key' => $key], ['role_name' => $name, 'description' => $description]);
        }
    }
}
