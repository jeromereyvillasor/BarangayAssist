<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'event_request_attachments';

    protected function createTable(): void
    {
        Schema::create('event_request_attachments', function (Blueprint $table) {
            $table->increments('attachment_id');
            $table->unsignedInteger('event_request_id');
            $table->string('file_path', 255);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedInteger('file_size');
            $table->dateTime('uploaded_at')->useCurrent();

            $table->index('event_request_id', 'idx_era_event_request');
            $table->foreign('event_request_id', 'fk_era_event_request')->references('event_request_id')->on('event_requests')
                ->cascadeOnUpdate()->cascadeOnDelete();
        });
    }
};
