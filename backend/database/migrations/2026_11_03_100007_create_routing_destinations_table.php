<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'routing_destinations';

    protected function createTable(): void
    {
        // Maps a category to the office (and optional default personnel) that
        // receives it. A NULL barangay_id applies the rule to every barangay.
        Schema::create('routing_destinations', function (Blueprint $table) {
            $table->increments('routing_id');
            $table->unsignedSmallInteger('category_id');
            $table->unsignedSmallInteger('office_id');
            $table->unsignedSmallInteger('barangay_id')->nullable();
            $table->unsignedInteger('personnel_id')->nullable();
            $table->string('notes', 255)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['category_id', 'office_id', 'barangay_id'], 'uq_routing_rule');
            $table->index('office_id', 'idx_routing_office');
            $table->index('barangay_id', 'idx_routing_barangay');
            $table->foreign('category_id', 'fk_routing_category')->references('category_id')->on('concern_categories')
                ->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('office_id', 'fk_routing_office')->references('office_id')->on('offices')
                ->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('barangay_id', 'fk_routing_barangay')->references('barangay_id')->on('barangays')
                ->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('personnel_id', 'fk_routing_personnel')->references('personnel_id')->on('personnel')
                ->cascadeOnUpdate()->nullOnDelete();
        });
    }
};
