<?php

use App\Support\Database\BaselineMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends BaselineMigration
{
    protected string $table = 'concern_categories';

    protected function createTable(): void
    {
        Schema::create('concern_categories', function (Blueprint $table) {
            $table->smallIncrements('category_id');
            $table->string('category_name', 120);
            $table->string('description', 255)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('category_name', 'uq_categories_name');
        });
    }
};
