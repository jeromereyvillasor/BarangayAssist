<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'event_requests';

    protected function createTable(): void
    {
        // Separate from concerns; never processed by the AI component.
        Schema::create('event_requests', function (Blueprint $table) {
            $table->increments('event_request_id');
            $table->string('reference_no', 20);
            $table->unsignedInteger('user_id')->nullable();
            $table->unsignedSmallInteger('barangay_id');
            $table->string('organizer_name', 150);
            $table->string('contact_number', 20);
            $table->string('contact_email', 190)->nullable();
            $table->string('event_title', 200);
            $table->string('event_type', 100);
            $table->text('purpose');
            $table->date('proposed_date');
            $table->time('proposed_start_time');
            $table->time('proposed_end_time')->nullable();
            $table->string('proposed_venue', 255);
            $table->unsignedInteger('expected_attendees');
            $table->enum('status', ['submitted', 'for_review', 'for_revision', 'approved', 'rejected'])->default('submitted');
            $table->dateTime('submitted_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('reference_no', 'uq_event_requests_reference');
            $table->index('status', 'idx_event_requests_status');
            $table->index('barangay_id', 'idx_event_requests_barangay');
            $table->index('proposed_date', 'idx_event_requests_date');
            $table->foreign('user_id', 'fk_event_requests_user')->references('user_id')->on('users')
                ->cascadeOnUpdate()->nullOnDelete();
            $table->foreign('barangay_id', 'fk_event_requests_barangay')->references('barangay_id')->on('barangays')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
