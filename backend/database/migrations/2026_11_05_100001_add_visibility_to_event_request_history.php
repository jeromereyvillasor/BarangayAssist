<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7 (approved decision E1): staff-only internal notes on event requests.
 *
 * - Adds event_request_history.is_public (NOT NULL, default 1). Every existing
 *   row stays public, so the requester's timeline is unchanged.
 * - Adds 'internal_note' to the end of the decision enum. Existing values keep
 *   their positions, so stored decisions are preserved.
 *
 * up() can be re-run after a partial failure (MySQL DDL is not transactional):
 * an existing compatible is_public column is kept, and an incompatible one stops
 * the migration before any change. down() refuses to run while internal notes
 * exist, because shrinking the enum would destroy them; it never deletes rows.
 */
return new class extends Migration
{
    private const TABLE = 'event_request_history';

    private const DECISIONS = [
        'submitted', 'under_review', 'approved', 'rejected',
        'request_information', 'request_revision', 'resubmitted',
    ];

    private const NOTE = 'internal_note';

    public function up(): void
    {
        $existing = $this->isPublicColumn();
        if ($existing !== null && ! $this->isCompatible($existing)) {
            throw new RuntimeException(
                'event_request_history.is_public already exists with an unexpected definition ('
                .$existing['type'].', nullable: '.var_export($existing['nullable'], true).', default: '.var_export($existing['default'], true)
                .'). Nothing was changed; resolve the column manually before migrating.'
            );
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->enum('decision', [...self::DECISIONS, self::NOTE])->change();
        });

        if ($existing === null) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->boolean('is_public')->default(true)->after('remarks');
            });
        }
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->where('decision', self::NOTE)->exists()) {
            throw new RuntimeException(
                'Cannot roll back: internal notes exist in event_request_history and would be lost. Nothing was changed.'
            );
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->enum('decision', self::DECISIONS)->change();
        });

        if ($this->isPublicColumn() !== null) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn('is_public');
            });
        }
    }

    /** @return array<string, mixed>|null */
    private function isPublicColumn(): ?array
    {
        foreach (Schema::getColumns(self::TABLE) as $column) {
            if ($column['name'] === 'is_public') {
                return $column;
            }
        }

        return null;
    }

    /** A NOT NULL boolean (tinyint) column defaulting to 1, as this migration would create. */
    private function isCompatible(array $column): bool
    {
        $type = strtolower((string) $column['type']);
        $default = trim((string) $column['default'], "'\" ");

        return (str_starts_with($type, 'tinyint') || str_starts_with($type, 'bool'))
            && $column['nullable'] === false
            && $default === '1';
    }
};
