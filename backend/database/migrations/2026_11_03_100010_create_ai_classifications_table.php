<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'ai_classifications';

    protected function createTable(): void
    {
        // The ORIGINAL advisory AI output, never overwritten by human review.
        // A failed call is stored with result_status = 'failed'.
        Schema::create('ai_classifications', function (Blueprint $table) {
            $table->increments('ai_id');
            $table->unsignedInteger('concern_id');
            $table->enum('result_status', ['completed', 'failed', 'invalid']);
            $table->string('provider', 60)->nullable();
            $table->string('model', 100)->nullable();
            $table->unsignedSmallInteger('suggested_category_id')->nullable();
            $table->unsignedSmallInteger('suggested_office_id')->nullable();
            $table->unsignedInteger('suggested_personnel_id')->nullable();
            $table->string('suggested_route', 255)->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->text('explanation')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->enum('review_outcome', ['confirmed', 'modified'])->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->index('concern_id', 'idx_ai_concern');
            $table->foreign('concern_id', 'fk_ai_concern')->references('concern_id')->on('concerns')
                ->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreign('suggested_category_id', 'fk_ai_category')->references('category_id')->on('concern_categories')
                ->cascadeOnUpdate()->nullOnDelete();
            $table->foreign('suggested_office_id', 'fk_ai_office')->references('office_id')->on('offices')
                ->cascadeOnUpdate()->nullOnDelete();
            $table->foreign('suggested_personnel_id', 'fk_ai_personnel')->references('personnel_id')->on('personnel')
                ->cascadeOnUpdate()->nullOnDelete();
            $table->foreign('reviewed_by', 'fk_ai_reviewed_by')->references('user_id')->on('users')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
