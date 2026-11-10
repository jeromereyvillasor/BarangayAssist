<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'barangays';

    protected function createTable(): void
    {
        Schema::create('barangays', function (Blueprint $table) {
            $table->smallIncrements('barangay_id');
            $table->string('barangay_name', 120);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('barangay_name', 'uq_barangays_name');
        });
    }
};
