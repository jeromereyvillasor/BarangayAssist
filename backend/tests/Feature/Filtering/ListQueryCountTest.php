<?php

namespace Tests\Feature\Filtering;

use App\Models\AiClassification;
use App\Models\Attachment;
use App\Models\Barangay;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;

/**
 * N+1 guard for the eight filterable list endpoints (CP-05). Each list is
 * requested with 3 and then 15 records whose relations are filled in, and the
 * number of database queries must not grow with the number of rows. The test
 * compares the two counts instead of fixing an exact number, so unrelated
 * changes (an extra eager load, a new count) do not break it.
 */
class ListQueryCountTest extends AdminTestCase
{
    /** Queries run while handling one GET request. */
    private function queriesFor(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: Closure(self, int): void}>
     */
    public static function listEndpoints(): array
    {
        return [
            'staff concerns' => ['/api/v1/staff/concerns', Role::AUTHORIZED_PERSONNEL, fn (self $t, int $n) => $t->concerns($n)],
            'staff event requests' => ['/api/v1/staff/event-requests', Role::AUTHORIZED_PERSONNEL, fn (self $t, int $n) => $t->eventRequests($n)],
            'admin offices' => ['/api/v1/admin/offices', Role::ADMINISTRATOR, fn (self $t, int $n) => $t->offices($n)],
            'admin users' => ['/api/v1/admin/users', Role::ADMINISTRATOR, fn (self $t, int $n) => Personnel::factory()->count($n)->create()],
            'admin personnel' => ['/api/v1/admin/personnel', Role::ADMINISTRATOR, fn (self $t, int $n) => Personnel::factory()->count($n)->create()],
            'admin routing destinations' => ['/api/v1/admin/routing-destinations', Role::ADMINISTRATOR, fn (self $t, int $n) => $t->routingRules($n)],
            'admin categories' => ['/api/v1/admin/categories', Role::ADMINISTRATOR, fn (self $t, int $n) => $t->categories($n)],
            'admin barangays' => ['/api/v1/admin/barangays', Role::ADMINISTRATOR, fn (self $t, int $n) => $t->barangays($n)],
        ];
    }

    /** @param  Closure(self, int): void  $seed */
    #[DataProvider('listEndpoints')]
    public function test_query_count_does_not_grow_with_the_number_of_rows(string $url, string $role, Closure $seed): void
    {
        $seed($this, 3);
        $this->actingAsRole($role);
        $this->getJson($url)->assertOk(); // warm-up: the signed-in user's role is loaded once

        $withThree = $this->queriesFor($url);
        $seed($this, 12);
        $withFifteen = $this->queriesFor($url);

        $this->assertGreaterThan(0, $withThree);
        $this->assertSame($withThree, $withFifteen, "{$url}: {$withThree} queries with 3 rows, {$withFifteen} with 15 (a relation is loaded per row)");
        $this->assertGreaterThanOrEqual(15, count($this->getJson($url)->json('data')), 'all seeded rows are on the first page');
    }

    // --- Records with their relations filled in ---------------------------------------

    public function concerns(int $count): void
    {
        foreach (range(1, $count) as $i) {
            $concern = $i % 2 ? Concern::factory()->assigned()->create() : Concern::factory()->forReview()->create();
            AiClassification::create([
                'concern_id' => $concern->concern_id,
                'result_status' => 'completed',
                'suggested_category_id' => ConcernCategory::where('status', 'active')->value('category_id'),
                'confidence' => 0.9,
            ]);
            Attachment::create(['concern_id' => $concern->concern_id, 'file_path' => "concerns/{$concern->concern_id}/test.jpg", 'original_name' => 'test.jpg', 'mime_type' => 'image/jpeg', 'file_size' => 1024]);
        }
    }

    public function eventRequests(int $count): void
    {
        foreach (range(1, $count) as $i) {
            $request = $i % 2 ? EventRequest::factory()->approved()->create() : EventRequest::factory()->underReview()->create();
            EventRequestAttachment::create(['event_request_id' => $request->event_request_id, 'file_path' => "events/{$request->event_request_id}/test.pdf", 'original_name' => 'test.pdf', 'mime_type' => 'application/pdf', 'file_size' => 2048]);
        }
    }

    public function offices(int $count): void
    {
        $barangay = Barangay::where('status', 'active')->value('barangay_id');
        foreach (range(1, $count) as $i) {
            $office = $i % 2 ? Office::factory()->inBarangay($barangay)->create() : Office::factory()->create();
            Personnel::factory()->inOffice($office)->create();
        }
    }

    public function routingRules(int $count): void
    {
        $categories = ConcernCategory::where('status', 'active')->pluck('category_id');
        foreach (range(1, $count) as $i) {
            $personnel = Personnel::factory()->create();
            RoutingDestination::create([
                'category_id' => $categories[$i % $categories->count()],
                'office_id' => $personnel->office_id,
                'barangay_id' => $i % 2 ? Barangay::where('status', 'active')->value('barangay_id') : null,
                'personnel_id' => $personnel->personnel_id,
                'status' => 'active',
            ]);
        }
    }

    public function categories(int $count): void
    {
        foreach (range(1, $count) as $i) {
            ConcernCategory::create(['category_name' => 'Test Category '.uniqid(), 'status' => 'active']);
        }
        Concern::factory()->forReview()->create(); // gives the concern counts something to count
    }

    public function barangays(int $count): void
    {
        foreach (range(1, $count) as $i) {
            Barangay::create(['barangay_name' => 'Test Barangay '.uniqid(), 'status' => 'active']);
        }
        Office::factory()->inBarangay(Barangay::latest('barangay_id')->value('barangay_id'))->create();
    }
}
