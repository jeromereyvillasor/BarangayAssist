<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8, decision D9 (migration M2): at most one CURRENT assignment per concern,
 * enforced by the database. Historical rows (is_current = 0) are unlimited.
 *
 * - MySQL and MariaDB: a VIRTUAL generated column current_concern_id = IF(is_current = 1,
 *   concern_id, NULL) with a unique index. NULLs never collide, so only current
 *   rows are constrained. It must be VIRTUAL: MySQL refuses a STORED generated
 *   column whose base column (concern_id) has a cascading foreign key
 *   (fk_assignments_concern is ON UPDATE/DELETE CASCADE; error 1215). A virtual
 *   column adds no stored data and does not rewrite existing rows' values.
 * - SQLite (the automated tests): a partial unique index on concern_id
 *   WHERE is_current = 1, which enforces the same rule.
 *
 * up() refuses, before changing anything, when a concern already has more than
 * one current assignment, and lists the concern IDs (no personal data). Fixing
 * such rows is a separate, explicitly approved data change. up() can be re-run:
 * an existing guard is left as it is. down() only removes the guard; it never
 * changes or deletes assignment rows.
 */
return new class extends Migration
{
    private const TABLE = 'assignments';

    private const COLUMN = 'current_concern_id';

    private const INDEX = 'uq_assignments_current_concern';

    public function up(): void
    {
        $duplicates = DB::table(self::TABLE)
            ->where('is_current', true)
            ->groupBy('concern_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('concern_id')
            ->pluck('concern_id');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot add the one-current-assignment guard: '.$duplicates->count().' concern(s) have more than one current assignment '
                .'(concern_id: '.$duplicates->take(20)->implode(', ').($duplicates->count() > 20 ? ', …' : '').'). '
                .'Nothing was changed. Resolve these rows with an approved data correction, then run the migration again.'
            );
        }

        if ($this->hasIndex()) {
            return;
        }

        if ($this->isMysqlFamily()) {
            if (! Schema::hasColumn(self::TABLE, self::COLUMN)) {
                DB::statement('ALTER TABLE `assignments` ADD COLUMN `current_concern_id` INT UNSIGNED '
                    .'GENERATED ALWAYS AS (IF(`is_current` = 1, `concern_id`, NULL)) VIRTUAL AFTER `is_current`');
            }
            DB::statement('ALTER TABLE `assignments` ADD UNIQUE INDEX `uq_assignments_current_concern` (`current_concern_id`)');

            return;
        }

        DB::statement('CREATE UNIQUE INDEX uq_assignments_current_concern ON assignments (concern_id) WHERE is_current = 1');
    }

    public function down(): void
    {
        if ($this->hasIndex()) {
            DB::statement($this->isMysqlFamily()
                ? 'ALTER TABLE `assignments` DROP INDEX `uq_assignments_current_concern`'
                : 'DROP INDEX uq_assignments_current_concern');
        }

        if ($this->isMysqlFamily() && Schema::hasColumn(self::TABLE, self::COLUMN)) {
            DB::statement('ALTER TABLE `assignments` DROP COLUMN `current_concern_id`');
        }
    }

    /**
     * MySQL and MariaDB (Laravel's "mysql" and "mariadb" drivers) both get the
     * generated column. Without "mariadb" here, a MariaDB connection would fall
     * through to the SQLite-only partial index statement and fail.
     */
    private function isMysqlFamily(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function hasIndex(): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->contains(fn (array $index) => $index['name'] === self::INDEX);
    }
};
