<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'roles';

    protected function createTable(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->tinyIncrements('role_id');
            $table->string('role_key', 40);
            $table->string('role_name', 100);
            $table->string('description', 255)->nullable();

            $table->unique('role_key', 'uq_roles_key');
        });
    }
};
