<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'assignments';

    protected function createTable(): void
    {
        // Re-assignment adds a new row and clears is_current on the old one.
        Schema::create('assignments', function (Blueprint $table) {
            $table->increments('assignment_id');
            $table->unsignedInteger('concern_id');
            $table->unsignedInteger('assigned_personnel_id');
            $table->unsignedInteger('confirmed_by');
            $table->string('remarks', 500)->nullable();
            $table->boolean('is_current')->default(true);
            $table->dateTime('assigned_at')->useCurrent();

            $table->index(['concern_id', 'is_current'], 'idx_assignments_concern');
            $table->index(['assigned_personnel_id', 'is_current'], 'idx_assignments_personnel');
            $table->foreign('concern_id', 'fk_assignments_concern')->references('concern_id')->on('concerns')
                ->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreign('assigned_personnel_id', 'fk_assignments_personnel')->references('personnel_id')->on('personnel')
                ->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('confirmed_by', 'fk_assignments_confirmed_by')->references('user_id')->on('users')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
