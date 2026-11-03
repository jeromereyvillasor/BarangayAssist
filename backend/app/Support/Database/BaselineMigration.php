<?php

namespace App\Support\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Base class for the baseline migrations that describe the schema which
 * existed before the project moved to Laravel (see DEVELOPMENT_NOTES.md).
 *
 * - up() creates the table only when it does not exist yet, so running
 *   `php artisan migrate` against the existing barangayassist_db records
 *   the migration without touching any data, while a new, empty database
 *   gets the full schema.
 * - down() refuses to run, so `php artisan migrate:rollback` can never drop
 *   a table that holds existing records. Later feature migrations are
 *   ordinary, reversible migrations.
 */
abstract class BaselineMigration extends Migration
{
    /** The table this migration owns. */
    protected string $table;

    abstract protected function createTable(): void;

    public function up(): void
    {
        if (Schema::hasTable($this->table)) {
            return;
        }

        $this->createTable();
    }

    public function down(): void
    {
        throw new RuntimeException(
            "The baseline migration for [{$this->table}] cannot be rolled back because it protects existing records. "
            .'Create a new migration to change this table instead.'
        );
    }
}
