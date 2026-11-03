<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'reference_sequences';

    protected function createTable(): void
    {
        // Per-prefix, per-year counters (e.g. 'C-2026') used to issue unique
        // reference numbers inside a transaction with SELECT ... FOR UPDATE.
        Schema::create('reference_sequences', function (Blueprint $table) {
            $table->string('sequence_key', 20)->primary();
            $table->unsignedInteger('current_value')->default(0);
        });
    }
};
