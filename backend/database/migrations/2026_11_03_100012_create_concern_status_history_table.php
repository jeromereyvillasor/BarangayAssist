<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'concern_status_history';

    protected function createTable(): void
    {
        // updated_by is NULL for entries created by the system on submission.
        // is_public controls whether the remark appears on resident tracking.
        Schema::create('concern_status_history', function (Blueprint $table) {
            $statuses = ['submitted', 'for_review', 'assigned', 'in_progress', 'resolved'];

            $table->increments('history_id');
            $table->unsignedInteger('concern_id');
            $table->unsignedInteger('updated_by')->nullable();
            $table->enum('previous_status', $statuses)->nullable();
            $table->enum('new_status', $statuses);
            $table->text('remarks')->nullable();
            $table->boolean('is_resolution')->default(false);
            $table->boolean('is_public')->default(true);
            $table->dateTime('updated_at')->useCurrent();

            $table->index(['concern_id', 'updated_at'], 'idx_csh_concern');
            $table->foreign('concern_id', 'fk_csh_concern')->references('concern_id')->on('concerns')
                ->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreign('updated_by', 'fk_csh_updated_by')->references('user_id')->on('users')
                ->cascadeOnUpdate()->restrictOnDelete();
        });
    }
};
