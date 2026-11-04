<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Creates an Authorized Personnel or Assigned Personnel account interactively.
 * Administrator accounts use barangayassist:create-admin; resident accounts are
 * not part of the staff workspace. Existing accounts are never modified.
 */
class CreateStaffAccount extends Command
{
    /** Roles this command may assign. */
    public const ALLOWED_ROLES = [Role::AUTHORIZED_PERSONNEL, Role::ASSIGNED_PERSONNEL];

    protected $signature = 'barangayassist:create-staff
                            {name? : Full name of the staff member}
                            {email? : Email address used to sign in}
                            {--role= : authorized_personnel or assigned_personnel}';

    protected $description = 'Create an Authorized Personnel or Assigned Personnel account';

    public function handle(): int
    {
        $roleKey = (string) ($this->option('role') ?? $this->choice('Role', self::ALLOWED_ROLES, Role::AUTHORIZED_PERSONNEL));

        // Checked before any password is asked for, so a wrong role fails fast.
        if (! in_array($roleKey, self::ALLOWED_ROLES, true)) {
            $this->error('The role must be one of: '.implode(', ', self::ALLOWED_ROLES).'. Use barangayassist:create-admin for administrators.');

            return self::FAILURE;
        }

        $roleId = Role::where('role_key', $roleKey)->value('role_id');
        if ($roleId === null) {
            $this->error("The {$roleKey} role does not exist. Run `php artisan db:seed` first.");

            return self::FAILURE;
        }

        $name = trim((string) ($this->argument('name') ?? $this->ask('Full name')));
        $email = strtolower(trim((string) ($this->argument('email') ?? $this->ask('Email address'))));
        $password = (string) $this->secret('Password (min. 12 characters)');
        $confirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make(
            ['role' => $roleKey, 'full_name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'role' => ['required', Rule::in(self::ALLOWED_ROLES)],
                'full_name' => ['required', 'string', 'max:150'],
                'email' => ['required', 'email', 'max:190', 'unique:users,email'],
                'password' => ['required', 'string', 'min:12', 'confirmed'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        User::create([
            'role_id' => $roleId,
            'full_name' => $name,
            'email' => $email,
            'password_hash' => $password, // hashed by the model's "hashed" cast
            'account_status' => 'active',
        ]);

        $roleName = Role::where('role_key', $roleKey)->value('role_name');
        $this->info("{$roleName} account created for {$email}.");

        return self::SUCCESS;
    }
}
