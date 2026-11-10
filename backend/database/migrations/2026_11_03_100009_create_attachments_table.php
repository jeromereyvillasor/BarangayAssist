<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'attachments';

    protected function createTable(): void
    {
        // file_path is relative to the private uploads disk (not web-accessible).
        Schema::create('attachments', function (Blueprint $table) {
            $table->increments('attachment_id');
            $table->unsignedInteger('concern_id');
            $table->string('file_path', 255);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedInteger('file_size');
            $table->dateTime('uploaded_at')->useCurrent();

            $table->index('concern_id', 'idx_attachments_concern');
            $table->foreign('concern_id', 'fk_attachments_concern')->references('concern_id')->on('concerns')
                ->cascadeOnUpdate()->cascadeOnDelete();
        });
    }
};
