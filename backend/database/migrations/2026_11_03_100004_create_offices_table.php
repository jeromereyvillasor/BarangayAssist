<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'offices';

    protected function createTable(): void
    {
        // barangay_id is NULL for municipal-level offices.
        Schema::create('offices', function (Blueprint $table) {
            $table->smallIncrements('office_id');
            $table->unsignedSmallInteger('barangay_id')->nullable();
            $table->string('office_name', 150);
            $table->string('description', 255)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['barangay_id', 'office_name'], 'uq_offices_barangay_name');
            $table->foreign('barangay_id', 'fk_offices_barangay')->references('barangay_id')->on('barangays')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
