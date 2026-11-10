<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'concerns';

    protected function createTable(): void
    {
        // category_id and office_id hold the FINAL human-confirmed decision and
        // stay NULL until authorized personnel confirm. The original AI
        // suggestion lives only in ai_classifications.
        Schema::create('concerns', function (Blueprint $table) {
            $statuses = ['submitted', 'for_review', 'assigned', 'in_progress', 'resolved'];

            $table->increments('concern_id');
            $table->string('reference_no', 20);
            $table->unsignedInteger('user_id')->nullable();
            $table->unsignedSmallInteger('barangay_id');
            $table->unsignedSmallInteger('category_id')->nullable();
            $table->unsignedSmallInteger('office_id')->nullable();
            $table->string('submitter_name', 150);
            $table->string('contact_number', 20);
            $table->string('contact_email', 190)->nullable();
            $table->string('location', 255);
            $table->text('description');
            $table->enum('status', $statuses)->default('submitted');
            $table->unsignedInteger('classified_by')->nullable();
            $table->dateTime('classified_at')->nullable();
            $table->string('classification_remarks', 500)->nullable();
            $table->dateTime('submitted_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('reference_no', 'uq_concerns_reference');
            $table->index('status', 'idx_concerns_status');
            $table->index('barangay_id', 'idx_concerns_barangay');
            $table->index('category_id', 'idx_concerns_category');
            $table->index('office_id', 'idx_concerns_office');
            $table->index('submitted_at', 'idx_concerns_submitted');
            $table->foreign('user_id', 'fk_concerns_user')->references('user_id')->on('users')
                ->cascadeOnUpdate()->nullOnDelete();
            $table->foreign('barangay_id', 'fk_concerns_barangay')->references('barangay_id')->on('barangays')
                ->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('category_id', 'fk_concerns_category')->references('category_id')->on('concern_categories')
                ->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('office_id', 'fk_concerns_office')->references('office_id')->on('offices')
                ->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('classified_by', 'fk_concerns_classified_by')->references('user_id')->on('users')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
