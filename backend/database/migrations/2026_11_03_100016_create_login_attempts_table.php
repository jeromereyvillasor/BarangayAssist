<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'login_attempts';

    protected function createTable(): void
    {
        Schema::create('login_attempts', function (Blueprint $table) {
            $table->bigIncrements('attempt_id');
            $table->string('email', 190);
            $table->string('ip_address', 45);
            $table->boolean('succeeded')->default(false);
            $table->dateTime('attempted_at')->useCurrent();

            $table->index(['email', 'attempted_at'], 'idx_login_attempts_email');
            $table->index(['ip_address', 'attempted_at'], 'idx_login_attempts_ip');
        });
    }
};
