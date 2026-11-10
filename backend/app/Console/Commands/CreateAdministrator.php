<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Creates an LGU Administrator account interactively, so that no default
 * credentials ever exist in seeders or the repository.
 */
class CreateAdministrator extends Command
{
    protected $signature = 'barangayassist:create-admin
                            {name? : Full name of the administrator}
                            {email? : Email address used to sign in}';

    protected $description = 'Create an LGU Administrator account';

    public function handle(): int
    {
        $roleId = Role::where('role_key', Role::ADMINISTRATOR)->value('role_id');
        if ($roleId === null) {
            $this->error('The administrator role does not exist. Run `php artisan db:seed` first.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->argument('name') ?? $this->ask('Full name')));
        $email = strtolower(trim((string) ($this->argument('email') ?? $this->ask('Email address'))));
        $password = (string) $this->secret('Password (min. 12 characters)');
        $confirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make(
            ['full_name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            [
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

        $this->info("Administrator account created for {$email}.");

        return self::SUCCESS;
    }
}
