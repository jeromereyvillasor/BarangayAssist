<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'personnel';

    protected function createTable(): void
    {
        Schema::create('personnel', function (Blueprint $table) {
            $table->increments('personnel_id');
            $table->unsignedInteger('user_id');
            $table->unsignedSmallInteger('office_id');
            $table->string('position', 120);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['user_id', 'office_id'], 'uq_personnel_user_office');
            $table->index('office_id', 'idx_personnel_office');
            $table->foreign('user_id', 'fk_personnel_user')->references('user_id')->on('users')
                ->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('office_id', 'fk_personnel_office')->references('office_id')->on('offices')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
