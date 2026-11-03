<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'event_request_history';

    protected function createTable(): void
    {
        // reviewed_by is NULL for entries created by the requester
        // (initial submission, resubmission after revision).
        Schema::create('event_request_history', function (Blueprint $table) {
            $statuses = ['submitted', 'for_review', 'for_revision', 'approved', 'rejected'];

            $table->increments('history_id');
            $table->unsignedInteger('event_request_id');
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->enum('decision', [
                'submitted', 'under_review', 'approved', 'rejected',
                'request_information', 'request_revision', 'resubmitted',
            ]);
            $table->enum('previous_status', $statuses)->nullable();
            $table->enum('new_status', $statuses);
            $table->text('remarks')->nullable();
            $table->dateTime('updated_at')->useCurrent();

            $table->index(['event_request_id', 'updated_at'], 'idx_erh_event_request');
            $table->foreign('event_request_id', 'fk_erh_event_request')->references('event_request_id')->on('event_requests')
                ->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreign('reviewed_by', 'fk_erh_reviewed_by')->references('user_id')->on('users')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
