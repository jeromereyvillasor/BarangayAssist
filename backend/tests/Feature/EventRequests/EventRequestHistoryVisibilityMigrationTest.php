<?php

namespace Tests\Feature\EventRequests;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The Phase 7 migration that adds event_request_history.is_public and the
 * internal_note decision (E1), run on the isolated in-memory SQLite database.
 *
 * Each test migrates a fresh in-memory database in setUp() and is not wrapped in
 * a transaction, so the SQLite table rebuild behind ->change() runs as it would
 * in a real migration. No rollback runs afterwards: the baseline migrations
 * refuse rollback by design, and the in-memory database is discarded.
 */
class EventRequestHistoryVisibilityMigrationTest extends TestCase
{
    private const FILE = 'database/migrations/2026_11_05_100001_add_visibility_to_event_request_history.php';

    private const OLD_DECISIONS = ['submitted', 'under_review', 'approved', 'rejected', 'request_information', 'request_revision', 'resubmitted'];

    private int $eventRequestId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $barangayId = DB::table('barangays')->insertGetId(['barangay_name' => 'Test Barangay'], 'barangay_id');
        $this->eventRequestId = DB::table('event_requests')->insertGetId([
            'reference_no' => 'BA-E-2026-TESTREF1',
            'barangay_id' => $barangayId,
            'organizer_name' => 'Test Organizer',
            'contact_number' => '09171234567',
            'event_title' => 'Test event',
            'event_type' => 'Other: test',
            'purpose' => 'Isolated migration test record.',
            'proposed_date' => '2026-12-01',
            'proposed_start_time' => '08:00:00',
            'proposed_venue' => 'Test venue',
            'expected_attendees' => 10,
        ], 'event_request_id');
    }

    private function migration(): Migration
    {
        return require base_path(self::FILE);
    }

    private function history(string $decision, array $extra = []): int
    {
        return DB::table('event_request_history')->insertGetId([
            'event_request_id' => $this->eventRequestId,
            'decision' => $decision,
            'previous_status' => 'submitted',
            'new_status' => 'for_review',
            'remarks' => "Remark for {$decision}",
            ...$extra,
        ], 'history_id');
    }

    private function assertDecisionRejected(string $decision): void
    {
        try {
            $this->history($decision);
            $this->fail("The decision '{$decision}' should be rejected by the column definition.");
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    /** Rows without the is_public column, for comparisons across schema changes. */
    private function rows(): array
    {
        return DB::table('event_request_history')->orderBy('history_id')
            ->get(['history_id', 'event_request_id', 'reviewed_by', 'decision', 'previous_status', 'new_status', 'remarks', 'updated_at'])
            ->map(fn ($row) => (array) $row)->all();
    }

    private function assertKeysAndIndexesKept(): void
    {
        $this->assertCount(2, Schema::getForeignKeys('event_request_history'));
        $this->assertContains('idx_erh_event_request', array_column(Schema::getIndexes('event_request_history'), 'name'));
    }

    public function test_migrated_schema_has_public_flag_defaulting_to_true_and_accepts_internal_notes(): void
    {
        $this->assertTrue(Schema::hasColumn('event_request_history', 'is_public'));

        $public = $this->history('approved');
        $note = $this->history('internal_note', ['is_public' => false]);

        $this->assertSame(1, (int) DB::table('event_request_history')->where('history_id', $public)->value('is_public'));
        $this->assertSame(0, (int) DB::table('event_request_history')->where('history_id', $note)->value('is_public'));
        $this->assertDecisionRejected('not_a_decision');
        $this->assertKeysAndIndexesKept();
    }

    public function test_existing_records_are_preserved_when_the_migration_is_applied(): void
    {
        $this->migration()->down();
        foreach (self::OLD_DECISIONS as $decision) {
            $this->history($decision);
        }
        $before = $this->rows();

        $this->migration()->up();

        $this->assertSame($before, $this->rows());
        $this->assertSame([1], DB::table('event_request_history')->distinct()->pluck('is_public')->map(fn ($v) => (int) $v)->all());
        $this->assertKeysAndIndexesKept();
    }

    public function test_up_can_run_again_without_changes(): void
    {
        $this->history('submitted');
        $this->history('internal_note', ['is_public' => false]);
        $before = DB::table('event_request_history')->orderBy('history_id')->get()->map(fn ($row) => (array) $row)->all();

        $this->migration()->up();

        $this->assertSame($before, DB::table('event_request_history')->orderBy('history_id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame(1, collect(Schema::getColumns('event_request_history'))->where('name', 'is_public')->count());
    }

    public function test_up_keeps_an_existing_compatible_column_and_its_values(): void
    {
        $this->migration()->down();
        Schema::table('event_request_history', fn ($table) => $table->boolean('is_public')->default(true));
        $hidden = $this->history('approved', ['is_public' => false]);

        $this->migration()->up();

        $this->assertSame(0, (int) DB::table('event_request_history')->where('history_id', $hidden)->value('is_public'));
        $this->history('internal_note', ['is_public' => false]);
        $this->assertKeysAndIndexesKept();
    }

    public function test_up_refuses_an_incompatible_existing_column_before_changing_anything(): void
    {
        $this->migration()->down();
        Schema::table('event_request_history', fn ($table) => $table->string('is_public')->nullable());
        $this->history('approved');
        $before = $this->rows();

        try {
            $this->migration()->up();
            $this->fail('up() should refuse an incompatible is_public column.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('unexpected definition', $e->getMessage());
        }

        $this->assertDecisionRejected('internal_note');
        $this->assertSame($before, $this->rows());
    }

    public function test_rollback_refuses_while_internal_notes_exist(): void
    {
        $this->history('submitted');
        $this->history('internal_note', ['is_public' => false]);
        $before = DB::table('event_request_history')->orderBy('history_id')->get()->map(fn ($row) => (array) $row)->all();

        try {
            $this->migration()->down();
            $this->fail('down() should refuse while internal notes exist.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('internal notes exist', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('event_request_history', 'is_public'));
        $this->assertSame($before, DB::table('event_request_history')->orderBy('history_id')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_rollback_restores_the_previous_schema_and_keeps_records_when_no_notes_exist(): void
    {
        foreach (self::OLD_DECISIONS as $decision) {
            $this->history($decision);
        }
        $before = $this->rows();

        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('event_request_history', 'is_public'));
        $this->assertSame($before, $this->rows());
        $this->assertDecisionRejected('internal_note');
        $this->assertKeysAndIndexesKept();
    }

    public function test_foreign_key_cascade_still_works_after_the_change(): void
    {
        $this->history('submitted');

        DB::table('event_requests')->where('event_request_id', $this->eventRequestId)->delete();

        $this->assertSame(0, DB::table('event_request_history')->count());
    }
}
