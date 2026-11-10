<?php

namespace Tests\Feature\Filtering;

use App\Models\Barangay;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\EventRequest;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Query filtering on the list endpoints (CP-05): scope safety, date aliases,
 * boolean query values, routing search, pagination, and invalid input.
 * All records are test data made with the CP-02 factories.
 */
class ListFilteringTest extends AdminTestCase
{
    private function barangayId(string $name): int
    {
        return Barangay::where('barangay_name', $name)->value('barangay_id');
    }

    private function categoryId(string $name): int
    {
        return ConcernCategory::where('category_name', $name)->value('category_id');
    }

    /** @return array<int, int> */
    private function ids(string $url, string $key): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck($key)->sort()->values()->all();
    }

    private function submittedAt(Concern $concern, string $at): Concern
    {
        $concern->forceFill(['submitted_at' => $at])->save();

        return $concern;
    }

    // --- M2: Assigned Personnel scope is never widened by filters ------------------

    public function test_filters_never_expose_concerns_outside_an_assignees_scope(): void
    {
        $poblacion = $this->barangayId('Poblacion');
        $mine = Personnel::factory()->create();
        $theirs = Personnel::factory()->create();

        // Same barangay, category, status, and day: only the assignee differs.
        $own = $this->submittedAt(Concern::factory()->assigned($mine)->create(['barangay_id' => $poblacion]), '2026-03-15 09:00:00');
        $other = $this->submittedAt(Concern::factory()->assigned($theirs)->create(['barangay_id' => $poblacion]), '2026-03-15 10:00:00');
        $waiting = $this->submittedAt(Concern::factory()->create(['barangay_id' => $poblacion]), '2026-03-15 11:00:00');

        Sanctum::actingAs($mine->user);

        $queries = [
            '' => [$own->concern_id],
            'status=assigned' => [$own->concern_id],
            'status=submitted' => [],
            "barangay_id={$poblacion}" => [$own->concern_id],
            "search={$other->reference_no}" => [],
            "search={$waiting->reference_no}" => [],
            "search={$own->reference_no}" => [$own->concern_id],
            'awaiting_review=1' => [],
            'awaiting_review=0' => [$own->concern_id],
            'date_from=2026-03-15&date_to=2026-03-15' => [$own->concern_id],
            'from=2026-03-01&to=2026-03-31' => [$own->concern_id],
            "status=assigned&barangay_id={$poblacion}&date_from=2026-03-15" => [$own->concern_id],
        ];
        foreach ($queries as $query => $expected) {
            $response = $this->getJson('/api/v1/staff/concerns?'.$query)->assertOk();
            $this->assertSame($expected, collect($response->json('data'))->pluck('concern_id')->all(), "query: {$query}");
            $this->assertSame(count($expected), $response->json('meta.total'), "meta.total for query: {$query}");
        }

        // The other assignee's concern cannot be opened either.
        $this->getJson("/api/v1/staff/concerns/{$other->concern_id}")->assertForbidden();
    }

    // --- M3: concern submission-date filters and their aliases -----------------------

    public function test_concern_date_filters_are_inclusive_and_accept_both_names(): void
    {
        $before = $this->submittedAt(Concern::factory()->create(), '2026-03-14 23:59:59');
        $first = $this->submittedAt(Concern::factory()->create(), '2026-03-15 00:00:00');
        $last = $this->submittedAt(Concern::factory()->create(), '2026-03-20 23:59:59');
        $after = $this->submittedAt(Concern::factory()->create(), '2026-03-21 00:00:00');
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $expected = [$first->concern_id, $last->concern_id];
        foreach ([
            'date_from=2026-03-15&date_to=2026-03-20',
            'from=2026-03-15&to=2026-03-20',
            'date_from=2026-03-15&to=2026-03-20',
            'date_from=2026-03-15&from=2026-03-15&date_to=2026-03-20&to=2026-03-20',
        ] as $query) {
            $this->assertSame($expected, $this->ids('/api/v1/staff/concerns?'.$query, 'concern_id'), $query);
        }

        $this->assertSame([$after->concern_id], $this->ids('/api/v1/staff/concerns?date_from=2026-03-21', 'concern_id'));
        $this->assertSame([$before->concern_id], $this->ids('/api/v1/staff/concerns?date_to=2026-03-14', 'concern_id'));
    }

    public function test_conflicting_or_reversed_concern_dates_are_refused(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->getJson('/api/v1/staff/concerns?date_from=2026-03-15&from=2026-03-16')
            ->assertUnprocessable()->assertJsonValidationErrors('date_from');
        $this->getJson('/api/v1/staff/concerns?date_to=2026-03-20&to=2026-03-21')
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
        $this->getJson('/api/v1/staff/concerns?date_from=2026-03-20&date_to=2026-03-15')
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
        $this->getJson('/api/v1/staff/concerns?from=2026-03-20&to=2026-03-15')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/staff/concerns?date_from=15-03-2026')
            ->assertUnprocessable()->assertJsonValidationErrors('date_from');
    }

    // --- L1: inclusive proposed-date range on event requests -------------------------

    public function test_event_request_date_range_includes_both_end_days(): void
    {
        $day = today()->addDays(30);
        $make = fn (int $offset) => EventRequest::factory()->create(['proposed_date' => $day->copy()->addDays($offset)->toDateString()]);
        $before = $make(-1);
        $first = $make(0);
        $last = $make(5);
        $after = $make(6);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $range = 'date_from='.$day->toDateString().'&date_to='.$day->copy()->addDays(5)->toDateString();
        $this->assertSame([$first->event_request_id, $last->event_request_id], $this->ids('/api/v1/staff/event-requests?'.$range, 'event_request_id'));
        $this->assertSame([$first->event_request_id], $this->ids('/api/v1/staff/event-requests?date_from='.$day->toDateString().'&date_to='.$day->toDateString(), 'event_request_id'));
        $this->assertNotContains($before->event_request_id, $this->ids('/api/v1/staff/event-requests?date_from='.$day->toDateString(), 'event_request_id'));
        $this->assertNotContains($after->event_request_id, $this->ids('/api/v1/staff/event-requests?date_to='.$day->copy()->addDays(5)->toDateString(), 'event_request_id'));
    }

    // --- L3: boolean query values ----------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function booleanFlags(): array
    {
        return [
            'concerns awaiting_review' => ['/api/v1/staff/concerns', 'awaiting_review'],
            'event requests awaiting_decision' => ['/api/v1/staff/event-requests', 'awaiting_decision'],
        ];
    }

    #[DataProvider('booleanFlags')]
    public function test_boolean_flags_accept_one_zero_true_and_false_in_any_case(string $url, string $flag): void
    {
        Concern::factory()->create();
        Concern::factory()->assigned()->create();
        EventRequest::factory()->create();
        EventRequest::factory()->approved()->create();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $total = fn (string $value) => $this->getJson("{$url}?{$flag}={$value}")->assertOk()->json('meta.total');
        $on = $total('1');
        $off = $total('0');
        $this->assertSame(1, $on);
        $this->assertSame(2, $off);

        foreach (['true', 'TRUE', 'True', ' true '] as $value) {
            $this->assertSame($on, $total(rawurlencode($value)), "{$flag}={$value}");
        }
        foreach (['false', 'FALSE', 'False'] as $value) {
            $this->assertSame($off, $total($value), "{$flag}={$value}");
        }
        foreach (['yes', 'no', '2', 'on', 'truee'] as $value) {
            $this->getJson("{$url}?{$flag}={$value}")->assertUnprocessable()->assertJsonValidationErrors($flag);
        }
    }

    // --- M1 and L5: routing destination filters --------------------------------------

    public function test_routing_destination_search_matches_category_or_office_names(): void
    {
        $sanitation = $this->categoryId('Sanitation');
        $infrastructure = $this->categoryId('Infrastructure');
        $river = Office::factory()->create(['office_name' => 'Test River Cleanup Team']);
        $roads = Office::factory()->create(['office_name' => 'Test Roads Office']);
        $a = RoutingDestination::create(['category_id' => $sanitation, 'office_id' => $river->office_id, 'status' => 'active']);
        $b = RoutingDestination::create(['category_id' => $infrastructure, 'office_id' => $roads->office_id, 'status' => 'active']);
        $c = RoutingDestination::create(['category_id' => $infrastructure, 'office_id' => $river->office_id, 'status' => 'inactive']);
        $this->actingAsAdmin();

        $ids = fn (string $query) => $this->ids('/api/v1/admin/routing-destinations?'.$query, 'routing_id');

        $this->assertSame([$a->routing_id], $ids('search=sanit'));                         // category name, any case
        $this->assertSame([$a->routing_id, $c->routing_id], $ids('search=river'));         // office name
        $this->assertSame([$b->routing_id, $c->routing_id], $ids('search=INFRA'));
        $this->assertSame([$c->routing_id], $ids('search=river&status=inactive'));         // AND with status
        $this->assertSame([$a->routing_id], $ids("search=river&category_id={$sanitation}")); // AND with category
        $this->assertSame([], $ids('search=%25'));                                         // "%" is literal
        $this->assertSame([], $ids('search=Test_R'));                                      // "_" is literal

        // L5: category_id and status on their own.
        $this->assertSame([$b->routing_id, $c->routing_id], $ids("category_id={$infrastructure}"));
        $this->assertSame([$c->routing_id], $ids('status=inactive'));
        $this->assertSame([$a->routing_id, $b->routing_id], $ids('status=active'));
    }

    // --- L5: admin categories and barangays (not paginated) --------------------------

    public function test_admin_categories_and_barangays_filter_without_pagination(): void
    {
        $this->actingAsAdmin();
        Barangay::where('barangay_name', 'Tawas')->update(['status' => 'inactive']);
        ConcernCategory::where('category_name', 'Sanitation')->update(['status' => 'inactive']);

        $barangays = $this->getJson('/api/v1/admin/barangays?search=tawa&page=3&per_page=5')->assertOk();
        $this->assertSame(['Tawas'], collect($barangays->json('data'))->pluck('barangay_name')->all());
        $barangays->assertJsonMissingPath('meta');

        $inactive = collect($this->getJson('/api/v1/admin/barangays?status=inactive')->json('data'))->pluck('barangay_name')->all();
        $this->assertSame(['Tawas'], $inactive);
        $this->assertCount(Barangay::count(), $this->getJson('/api/v1/admin/barangays?per_page=5')->json('data'));

        $this->assertSame(['Sanitation'], collect($this->getJson('/api/v1/admin/categories?status=inactive')->json('data'))->pluck('category_name')->all());
        $this->assertSame(['Sanitation'], collect($this->getJson('/api/v1/admin/categories?search=SANIT')->json('data'))->pluck('category_name')->all());
    }

    // --- L5: pagination ------------------------------------------------------------

    public function test_event_request_pagination_metadata_boundaries_and_links(): void
    {
        EventRequest::factory()->count(7)->create();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $first = $this->getJson('/api/v1/staff/event-requests?per_page=5&status=submitted')->assertOk()->assertJsonCount(5, 'data');
        $this->assertSame(['current_page' => 1, 'from' => 1, 'last_page' => 2, 'per_page' => 5, 'to' => 5, 'total' => 7],
            collect($first->json('meta'))->only(['current_page', 'last_page', 'per_page', 'total', 'from', 'to'])->all());
        $this->assertStringContainsString('status=submitted', $first->json('links.next'));
        $this->assertStringContainsString('per_page=5', $first->json('links.next'));

        $this->getJson('/api/v1/staff/event-requests?per_page=5&page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.from', 6);

        // Beyond the last page: an empty page, not an error.
        $this->getJson('/api/v1/staff/event-requests?per_page=5&page=9')->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('meta.current_page', 9)->assertJsonPath('meta.total', 7)->assertJsonPath('meta.from', null);

        $this->getJson('/api/v1/staff/event-requests')->assertOk()->assertJsonPath('meta.per_page', 15);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function outOfRange(): array
    {
        return [
            'concerns per_page 4' => ['/api/v1/staff/concerns?per_page=4', 'per_page'],
            'concerns per_page 51' => ['/api/v1/staff/concerns?per_page=51', 'per_page'],
            'events per_page 4' => ['/api/v1/staff/event-requests?per_page=4', 'per_page'],
            'events per_page 51' => ['/api/v1/staff/event-requests?per_page=51', 'per_page'],
            'events page 0' => ['/api/v1/staff/event-requests?page=0', 'page'],
            'concerns page 0' => ['/api/v1/staff/concerns?page=0', 'page'],
            'concerns unknown barangay' => ['/api/v1/staff/concerns?barangay_id=999999', 'barangay_id'],
            'concerns long search' => ['/api/v1/staff/concerns?search='.str_repeat('A', 41), 'search'],
            'admin per_page 101' => ['/api/v1/admin/offices?per_page=101', 'per_page'],
            'admin per_page 4' => ['/api/v1/admin/users?per_page=4', 'per_page'],
            'admin unknown status' => ['/api/v1/admin/personnel?status=archived', 'status'],
        ];
    }

    #[DataProvider('outOfRange')]
    public function test_out_of_range_values_are_refused(string $url, string $field): void
    {
        $this->actingAsAdmin();

        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors($field)->assertJsonPath('success', false);
    }

    // --- L5: arrays, repeated, unknown, and conflicting parameters -------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function arrayValues(): array
    {
        return [
            'concerns status[]' => ['/api/v1/staff/concerns?status[]=submitted', 'status'],
            'concerns search[]' => ['/api/v1/staff/concerns?search[]=BA', 'search'],
            'concerns barangay_id[]' => ['/api/v1/staff/concerns?barangay_id[]=1', 'barangay_id'],
            'concerns date_from[]' => ['/api/v1/staff/concerns?date_from[]=2026-03-01', 'date_from'],
            'concerns awaiting_review[]' => ['/api/v1/staff/concerns?awaiting_review[]=true', 'awaiting_review'],
            'events status[]' => ['/api/v1/staff/event-requests?status[]=approved', 'status'],
            'events date_to[]' => ['/api/v1/staff/event-requests?date_to[]=2026-03-01', 'date_to'],
            'admin offices barangay[]' => ['/api/v1/admin/offices?barangay[]=municipal', 'barangay'],
            'admin users role[]' => ['/api/v1/admin/users?role[]=administrator', 'role'],
            'admin categories search[]' => ['/api/v1/admin/categories?search[]=x', 'search'],
        ];
    }

    #[DataProvider('arrayValues')]
    public function test_array_values_are_refused(string $url, string $field): void
    {
        $this->actingAsAdmin();

        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_a_repeated_parameter_uses_its_last_value(): void
    {
        Concern::factory()->create();
        $assigned = Concern::factory()->assigned()->create();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        // PHP keeps the last of repeated "name=value" pairs.
        $this->assertSame([$assigned->concern_id], $this->ids('/api/v1/staff/concerns?status=submitted&status=assigned', 'concern_id'));
    }

    public function test_unknown_parameters_are_ignored(): void
    {
        Concern::factory()->count(2)->create();
        EventRequest::factory()->count(2)->create();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->assertSame($this->ids('/api/v1/staff/concerns', 'concern_id'), $this->ids('/api/v1/staff/concerns?category_id=1&unknown=1', 'concern_id'));
        $this->assertSame($this->ids('/api/v1/staff/event-requests', 'event_request_id'), $this->ids('/api/v1/staff/event-requests?office_id=2&order=asc', 'event_request_id'));

        // Since CP-06, `sort` is supported on the six paginated lists (see ListSortingTest);
        // on the two lists without sorting it is still an unknown, ignored parameter.
        $this->actingAsAdmin();
        foreach (['/api/v1/admin/categories' => 'category_id', '/api/v1/admin/barangays' => 'barangay_id'] as $url => $key) {
            $this->assertSame(
                collect($this->getJson($url)->json('data'))->pluck($key)->all(),
                collect($this->getJson($url.'?sort=-'.$key.'&unknown=1')->assertOk()->json('data'))->pluck($key)->all(),
            );
        }
    }

    public function test_conflicting_filters_return_an_empty_list(): void
    {
        Concern::factory()->assigned()->create();
        Concern::factory()->create();
        EventRequest::factory()->approved()->create();
        EventRequest::factory()->create();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $empty = fn (TestResponse $r) => $r->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        // Assigned is not "awaiting review"; Approved is not "awaiting a decision".
        $empty($this->getJson('/api/v1/staff/concerns?status=assigned&awaiting_review=1'));
        $empty($this->getJson('/api/v1/staff/event-requests?status=approved&awaiting_decision=1'));
    }
}
