<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'users';

    protected function createTable(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->increments('user_id');
            $table->unsignedTinyInteger('role_id');
            $table->string('full_name', 150);
            $table->string('email', 190);
            $table->string('password_hash', 255);
            $table->enum('account_status', ['active', 'inactive', 'locked'])->default('active');
            $table->dateTime('last_login_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('email', 'uq_users_email');
            $table->index('role_id', 'idx_users_role');
            $table->foreign('role_id', 'fk_users_role')->references('role_id')->on('roles')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
