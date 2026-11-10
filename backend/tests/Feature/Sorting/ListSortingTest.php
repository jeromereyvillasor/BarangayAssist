<?php

namespace Tests\Feature\Sorting;

use App\Models\Barangay;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\EventRequest;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Sorting on the list endpoints (CP-06).
 *
 * Expected orders are computed here in PHP from the raw stored values, not by
 * repeating the controller's query: NULL sorts first ascending (last descending),
 * strings compare byte by byte (SQLite's default, like strcmp), the concern and
 * event request statuses sort in their declared workflow order, and ties fall
 * back to the ascending primary key. The seeded data contains deliberate ties.
 */
class ListSortingTest extends AdminTestCase
{
    /**
     * Endpoint settings: URL, role, model, primary key, and the sortable fields
     * (public name => column, or [column, declared enum order]).
     *
     * @return array{url: string, role: string, model: class-string<Model>, pk: string, fields: array<string, string|array{0: string, 1: array<int, string>}>}
     */
    private function endpoint(string $key): array
    {
        return [
            'concerns' => ['url' => '/api/v1/staff/concerns', 'role' => Role::AUTHORIZED_PERSONNEL, 'model' => Concern::class, 'pk' => 'concern_id',
                'fields' => ['submitted_at' => 'submitted_at', 'status' => ['status', Concern::STATUSES], 'reference_no' => 'reference_no']],
            'event_requests' => ['url' => '/api/v1/staff/event-requests', 'role' => Role::AUTHORIZED_PERSONNEL, 'model' => EventRequest::class, 'pk' => 'event_request_id',
                'fields' => ['submitted_at' => 'submitted_at', 'proposed_date' => 'proposed_date', 'status' => ['status', EventRequest::STATUSES], 'event_title' => 'event_title']],
            'offices' => ['url' => '/api/v1/admin/offices', 'role' => Role::ADMINISTRATOR, 'model' => Office::class, 'pk' => 'office_id',
                'fields' => ['office_name' => 'office_name', 'status' => 'status', 'created_at' => 'created_at']],
            'users' => ['url' => '/api/v1/admin/users', 'role' => Role::ADMINISTRATOR, 'model' => User::class, 'pk' => 'user_id',
                'fields' => ['full_name' => 'full_name', 'email' => 'email', 'account_status' => 'account_status', 'last_login_at' => 'last_login_at']],
            'personnel' => ['url' => '/api/v1/admin/personnel', 'role' => Role::ADMINISTRATOR, 'model' => Personnel::class, 'pk' => 'personnel_id',
                'fields' => ['personnel_id' => 'personnel_id', 'position' => 'position', 'status' => 'status']],
            'routing' => ['url' => '/api/v1/admin/routing-destinations', 'role' => Role::ADMINISTRATOR, 'model' => RoutingDestination::class, 'pk' => 'routing_id',
                'fields' => ['category_id' => 'category_id', 'status' => 'status', 'created_at' => 'created_at']],
        ][$key];
    }

    // --- Seed data with ties ---------------------------------------------------------

    private function seedEndpoint(string $key): void
    {
        match ($key) {
            'concerns' => $this->seedConcerns(),
            'event_requests' => $this->seedEventRequests(),
            'offices' => $this->seedOffices(),
            'users' => $this->seedUsers(),
            'personnel' => $this->seedPersonnel(),
            'routing' => $this->seedRouting(),
        };
    }

    private function setRaw(Model $model, array $values): void
    {
        DB::table($model->getTable())->where($model->getKeyName(), $model->getKey())->update($values);
    }

    private function seedConcerns(): void
    {
        $times = ['2026-03-10 08:00:00', '2026-03-12 08:00:00', '2026-03-12 08:00:00', '2026-03-11 09:30:00', '2026-03-15 07:00:00', '2026-03-09 18:00:00'];
        $states = ['create', 'forReview', 'assigned', 'create', 'assigned', 'forReview'];
        foreach ($times as $i => $time) {
            $state = $states[$i];
            $concern = $state === 'create' ? Concern::factory()->create() : Concern::factory()->{$state}()->create();
            $this->setRaw($concern, ['submitted_at' => $time]);
        }
    }

    private function seedEventRequests(): void
    {
        $base = today()->addDays(30);
        $rows = [
            ['create', 'Purok Clean-up Drive', 0, '2026-03-10 08:00:00'],
            ['underReview', 'Barangay Fiesta Night', 3, '2026-03-12 08:00:00'],
            ['approved', 'Purok Clean-up Drive', 3, '2026-03-12 08:00:00'],
            ['rejected', 'Community Health Day', 1, '2026-03-11 09:30:00'],
            ['forRevision', 'Barangay Fiesta Night', 0, '2026-03-15 07:00:00'],
            ['create', 'Youth Basketball League', 2, '2026-03-09 18:00:00'],
        ];
        foreach ($rows as [$state, $title, $days, $time]) {
            $request = $state === 'create' ? EventRequest::factory()->create() : EventRequest::factory()->{$state}()->create();
            $this->setRaw($request, ['event_title' => $title, 'proposed_date' => $base->copy()->addDays($days)->toDateString(), 'submitted_at' => $time]);
        }
    }

    private function seedOffices(): void
    {
        $barangays = Barangay::where('status', 'active')->orderBy('barangay_id')->limit(3)->pluck('barangay_id');
        $rows = [
            ['Test Office Alpha', $barangays[0], 'active', '2026-01-05 10:00:00'],
            ['Test Office Alpha', $barangays[1], 'inactive', '2026-01-03 10:00:00'],
            ['Test Office Delta', null, 'active', '2026-01-05 10:00:00'],
            ['Test Office Bravo', $barangays[2], 'inactive', '2026-01-04 10:00:00'],
            ['Test Office Charlie', null, 'active', '2026-01-01 10:00:00'],
            ['Test Office Bravo', null, 'active', '2026-01-02 10:00:00'],
        ];
        foreach ($rows as [$name, $barangay, $status, $created]) {
            $office = Office::factory()->create(['office_name' => $name, 'barangay_id' => $barangay, 'status' => $status]);
            $this->setRaw($office, ['created_at' => $created]);
        }
    }

    private function seedUsers(): void
    {
        $rows = [
            ['Test User Garcia', 'active', '2026-03-01 08:00:00'],
            ['Test User Abad', 'inactive', null],
            ['Test User Garcia', 'locked', '2026-03-03 08:00:00'],
            ['Test User Cruz', 'active', null],
            ['Test User Abad', 'active', '2026-03-01 08:00:00'],
            ['Test User Bautista', 'inactive', '2026-03-02 08:00:00'],
        ];
        foreach ($rows as $i => [$name, $status, $login]) {
            $user = User::factory()->create(['full_name' => $name, 'email' => "user{$i}@sorting.test", 'account_status' => $status]);
            $this->setRaw($user, ['last_login_at' => $login]);
        }
    }

    private function seedPersonnel(): void
    {
        foreach ([['Field staff', 'active'], ['Clerk', 'inactive'], ['Field staff', 'inactive'], ['Admin aide', 'active'], ['Clerk', 'active'], ['Driver', 'active']] as [$position, $status]) {
            Personnel::factory()->create(['position' => $position, 'status' => $status]);
        }
    }

    private function seedRouting(): void
    {
        $categories = ConcernCategory::orderBy('category_id')->limit(3)->pluck('category_id');
        $rows = [[$categories[2], 'active', '2026-02-02 10:00:00'], [$categories[0], 'inactive', '2026-02-01 10:00:00'], [$categories[1], 'active', '2026-02-02 10:00:00'],
            [$categories[0], 'active', '2026-02-03 10:00:00'], [$categories[2], 'inactive', '2026-02-01 10:00:00'], [$categories[1], 'active', '2026-02-04 10:00:00']];
        foreach ($rows as [$category, $status, $created]) {
            $office = Office::factory()->create();
            $rule = RoutingDestination::create(['category_id' => $category, 'office_id' => $office->office_id, 'status' => $status]);
            $this->setRaw($rule, ['created_at' => $created]);
        }
    }

    // --- Expected order, computed in PHP ----------------------------------------------

    /**
     * IDs of every row, ordered by the given keys and then the ascending primary key.
     *
     * @param  array<int, array{0: string|array{0: string, 1: array<int, string>}, 1: bool}>  $keys  [field spec, descending?]
     * @return array<int, int>
     */
    private function expectedOrder(string $model, string $pk, array $keys, bool $appendPrimaryKey = true): array
    {
        $rows = DB::table((new $model)->getTable())->get()->all();
        $value = function (object $row, string|array $spec) {
            if (is_array($spec)) {
                [$column, $order] = $spec;

                return array_search($row->{$column}, $order, true);
            }

            return $row->{$spec};
        };
        $compare = function ($a, $b): int {
            if ($a === null || $b === null) {
                return ($a === null ? 0 : 1) <=> ($b === null ? 0 : 1); // NULL first when ascending
            }

            return is_int($a) || is_int($b) ? ((int) $a <=> (int) $b) : strcmp((string) $a, (string) $b);
        };
        if ($appendPrimaryKey) {
            $keys[] = [$pk, false];
        }
        usort($rows, function (object $x, object $y) use ($keys, $value, $compare) {
            foreach ($keys as [$spec, $descending]) {
                $result = $compare($value($x, $spec), $value($y, $spec));
                if ($result !== 0) {
                    return $descending ? -$result : $result;
                }
            }

            return 0;
        });

        return array_map(fn (object $row) => (int) $row->{$pk}, $rows);
    }

    /** @return array<int, int> */
    private function returnedIds(string $url, string $pk): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck($pk)->map(fn ($id) => (int) $id)->all();
    }

    private function withQuery(string $url, string $query): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').$query;
    }

    // --- Every allowed field, both directions, and two-field sorts --------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function sortCases(): array
    {
        $fields = [
            'concerns' => ['submitted_at', 'status', 'reference_no'],
            'event_requests' => ['submitted_at', 'proposed_date', 'status', 'event_title'],
            'offices' => ['office_name', 'status', 'created_at'],
            'users' => ['full_name', 'email', 'account_status', 'last_login_at'],
            'personnel' => ['personnel_id', 'position', 'status'],
            'routing' => ['category_id', 'status', 'created_at'],
        ];
        $pairs = [
            'concerns' => 'status,-submitted_at', 'event_requests' => '-proposed_date,event_title', 'offices' => 'office_name,-created_at',
            'users' => 'account_status,-last_login_at', 'personnel' => '-status,position', 'routing' => 'status,-category_id',
        ];
        $cases = [];
        foreach ($fields as $endpoint => $names) {
            foreach ($names as $name) {
                $cases["{$endpoint} {$name}"] = [$endpoint, $name];
                $cases["{$endpoint} -{$name}"] = [$endpoint, "-{$name}"];
            }
            $cases["{$endpoint} {$pairs[$endpoint]}"] = [$endpoint, $pairs[$endpoint]];
        }

        return $cases;
    }

    #[DataProvider('sortCases')]
    public function test_each_allowed_sort_orders_rows_with_a_primary_key_tie_breaker(string $endpoint, string $sort): void
    {
        $config = $this->endpoint($endpoint);
        $this->seedEndpoint($endpoint);
        $this->actingAsRole($config['role']);

        $keys = array_map(fn (string $field) => [$config['fields'][ltrim($field, '-')], str_starts_with($field, '-')], explode(',', $sort));
        $expected = $this->expectedOrder($config['model'], $config['pk'], $keys);

        $this->assertSame($expected, $this->returnedIds($this->withQuery($config['url'], "per_page=50&sort={$sort}"), $config['pk']), "sort={$sort}");
    }

    // --- Defaults (no sort) on all eight lists ----------------------------------------

    public function test_default_orders_are_unchanged_on_all_eight_lists(): void
    {
        foreach (['concerns', 'event_requests', 'offices', 'users', 'personnel', 'routing'] as $endpoint) {
            $this->seedEndpoint($endpoint);
        }

        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        // Newest submission first; the frontend lists say "newest first".
        $this->assertSame($this->expectedOrder(Concern::class, 'concern_id', [['submitted_at', true], ['concern_id', true]], false),
            $this->returnedIds('/api/v1/staff/concerns?per_page=50', 'concern_id'));
        $this->assertSame($this->expectedOrder(EventRequest::class, 'event_request_id', [['submitted_at', true], ['event_request_id', true]], false),
            $this->returnedIds('/api/v1/staff/event-requests?per_page=50', 'event_request_id'));

        $this->actingAsAdmin();
        $this->assertSame($this->expectedOrder(Office::class, 'office_id', [['office_name', false]]), $this->returnedIds('/api/v1/admin/offices?per_page=100', 'office_id'));
        $this->assertSame($this->expectedOrder(User::class, 'user_id', [['full_name', false]]), $this->returnedIds('/api/v1/admin/users?per_page=100', 'user_id'));
        $this->assertSame($this->expectedOrder(Personnel::class, 'personnel_id', []), $this->returnedIds('/api/v1/admin/personnel?per_page=100', 'personnel_id'));

        // Routing: category, then rules for every barangay (no barangay) first, then ID.
        $rules = RoutingDestination::query()->get()->sort(fn ($a, $b) => [$a->category_id, $a->barangay_id === null ? 0 : 1, $a->routing_id] <=> [$b->category_id, $b->barangay_id === null ? 0 : 1, $b->routing_id]);
        $this->assertSame($rules->pluck('routing_id')->values()->all(), $this->returnedIds('/api/v1/admin/routing-destinations?per_page=100', 'routing_id'));

        // Not paginated: by name.
        $this->assertSame($this->expectedOrder(ConcernCategory::class, 'category_id', [['category_name', false]]), $this->returnedIds('/api/v1/admin/categories', 'category_id'));
        $this->assertSame($this->expectedOrder(Barangay::class, 'barangay_id', [['barangay_name', false]]), $this->returnedIds('/api/v1/admin/barangays', 'barangay_id'));
    }

    // --- Stable pages with duplicate names --------------------------------------------

    /**
     * The ORDER BY of the paginated list query a request runs. SQLite returns tied
     * rows in row-ID order even without a tie-breaker (the primary key is the row
     * ID), so the results alone cannot prove the tie-breaker is there; MySQL makes
     * no such promise. The tests therefore also check the query itself.
     */
    private function orderByOf(string $url, string $table): string
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        DB::disableQueryLog();

        $sql = collect(DB::getQueryLog())->pluck('query')
            ->first(fn (string $q) => str_contains($q, "from \"{$table}\"") && str_contains($q, 'order by') && str_contains($q, 'limit'));
        $this->assertNotNull($sql, "no paginated query on {$table}");

        return substr($sql, strpos($sql, 'order by'));
    }

    public function test_paginated_queries_always_end_with_the_primary_key(): void
    {
        // An empty list skips the row query (the paginator counts zero first), so add rows.
        foreach (['concerns', 'event_requests', 'offices', 'users', 'personnel', 'routing'] as $endpoint) {
            $this->seedEndpoint($endpoint);
        }
        $this->actingAsAdmin();

        $this->assertStringStartsWith('order by "office_name" asc, "office_id" asc', $this->orderByOf('/api/v1/admin/offices', 'offices'));
        $this->assertStringStartsWith('order by "status" desc, "office_id" asc', $this->orderByOf('/api/v1/admin/offices?sort=-status', 'offices'));
        $this->assertStringStartsWith('order by "full_name" asc, "user_id" asc', $this->orderByOf('/api/v1/admin/users', 'users'));
        $this->assertStringStartsWith('order by "email" asc, "user_id" asc', $this->orderByOf('/api/v1/admin/users?sort=email', 'users'));
        $this->assertStringStartsWith('order by "position" asc, "personnel_id" asc', $this->orderByOf('/api/v1/admin/personnel?sort=position', 'personnel'));
        // personnel_id is itself the primary key: it is not added twice.
        $this->assertSame(1, substr_count($this->orderByOf('/api/v1/admin/personnel?sort=-personnel_id', 'personnel'), '"personnel_id"'));
        $this->assertStringStartsWith('order by "category_id" desc, "routing_id" asc', $this->orderByOf('/api/v1/admin/routing-destinations?sort=-category_id', 'routing_destinations'));

        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->assertStringStartsWith('order by "submitted_at" desc, "concern_id" desc', $this->orderByOf('/api/v1/staff/concerns', 'concerns'));
        $this->assertStringStartsWith('order by "reference_no" asc, "concern_id" asc', $this->orderByOf('/api/v1/staff/concerns?sort=reference_no', 'concerns'));
        $this->assertStringStartsWith('order by "event_title" asc, "event_request_id" asc', $this->orderByOf('/api/v1/staff/event-requests?sort=event_title', 'event_requests'));
    }

    public function test_pages_are_stable_when_office_names_repeat(): void
    {
        $barangays = Barangay::where('status', 'active')->orderBy('barangay_id')->limit(7)->pluck('barangay_id');
        $ids = $barangays->map(fn ($id) => Office::factory()->inBarangay($id)->create(['office_name' => 'Test Shared Office'])->office_id)->all();
        $this->actingAsAdmin();

        foreach (['', '&sort=office_name', '&sort=status'] as $sort) {
            $page1 = $this->returnedIds("/api/v1/admin/offices?per_page=5&page=1{$sort}", 'office_id');
            $page2 = $this->returnedIds("/api/v1/admin/offices?per_page=5&page=2{$sort}", 'office_id');
            $this->assertSame($ids, [...$page1, ...$page2], "every office exactly once, by ID within the tie ({$sort})");
            $this->assertSame($page1, $this->returnedIds("/api/v1/admin/offices?per_page=5&page=1{$sort}", 'office_id'), 'repeatable');
        }
    }

    public function test_pages_are_stable_when_staff_names_repeat(): void
    {
        $ids = collect(range(1, 7))->map(fn ($i) => User::factory()->create(['full_name' => 'Test Same Name', 'email' => "same{$i}@sorting.test"])->user_id)->all();
        $this->actingAsAdmin();

        foreach (['', '&sort=full_name', '&sort=account_status'] as $sort) {
            $page1 = $this->returnedIds("/api/v1/admin/users?search=Test%20Same%20Name&per_page=5&page=1{$sort}", 'user_id');
            $page2 = $this->returnedIds("/api/v1/admin/users?search=Test%20Same%20Name&per_page=5&page=2{$sort}", 'user_id');
            $this->assertSame($ids, [...$page1, ...$page2], "every account exactly once, by ID within the tie ({$sort})");
        }
    }

    // --- History stays oldest-first (the frontend reverses it) -------------------------

    public function test_history_and_timelines_stay_oldest_first(): void
    {
        $concern = Concern::factory()->assigned()->create();
        $eventRequest = EventRequest::factory()->approved()->create();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->assertSame(['submitted', 'for_review', 'assigned'],
            collect($this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->json('data.history'))->pluck('new_status')->all());
        $this->assertSame(['submitted', 'approved'],
            collect($this->getJson("/api/v1/staff/event-requests/{$eventRequest->event_request_id}")->json('data.history'))->pluck('decision')->all());

        $track = fn (string $url, string $ref, string $phone) => collect($this->postJson($url, ['reference_no' => $ref, 'contact_number' => $phone])->assertOk()->json('data.timeline'));
        $this->assertSame(['submitted', 'for_review', 'assigned'], $track('/api/v1/public/concerns/track', $concern->reference_no, $concern->contact_number)->pluck('status')->all());
        $this->assertSame(['submitted', 'approved'], $track('/api/v1/public/event-requests/track', $eventRequest->reference_no, $eventRequest->contact_number)->pluck('decision')->all());
    }

    // --- Invalid sort values -------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function invalidSorts(): array
    {
        $cases = [];
        $bad = [
            'unknown field' => 'sort=location',
            'primary key not allowed' => 'sort=concern_id',
            'related field' => 'sort=barangay.barangay_name',
            'empty first field' => 'sort=,status',
            'empty last field' => 'sort=status,',
            'lone minus' => 'sort=-',
            'double minus' => 'sort=--status',
            'repeated field' => 'sort=status,status',
            'repeated with other direction' => 'sort=status,-status',
            'three fields' => 'sort=status,reference_no,submitted_at',
            'array' => 'sort[]=status',
            'upper case' => 'sort=STATUS',
            'space inside' => 'sort=status,%20submitted_at',
            'direction word' => 'sort=submitted_at%20desc',
            'sql injection' => 'sort=status;DROP%20TABLE%20users',
            'subquery' => 'sort=(select%201)',
            'quote' => "sort=status'",
            'too long' => 'sort='.str_repeat('a', 101),
        ];
        foreach ($bad as $label => $query) {
            $cases["concerns: {$label}"] = ["/api/v1/staff/concerns?{$query}"];
        }
        $cases['event requests: unknown'] = ['/api/v1/staff/event-requests?sort=organizer_name'];
        $cases['offices: unknown'] = ['/api/v1/admin/offices?sort=barangay_id'];
        $cases['users: password column'] = ['/api/v1/admin/users?sort=password_hash'];
        $cases['personnel: three fields'] = ['/api/v1/admin/personnel?sort=status,position,personnel_id'];
        $cases['routing: injection'] = ['/api/v1/admin/routing-destinations?sort=category_id%20IS%20NULL'];
        $cases['legacy alias'] = ['/api/staff/concerns?sort=location'];

        return $cases;
    }

    #[DataProvider('invalidSorts')]
    public function test_invalid_sort_values_are_refused(string $url): void
    {
        $this->actingAsAdmin();

        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('sort')->assertJsonPath('success', false);
    }

    /**
     * A malformed sort must never be validated for someone who may not use the
     * list: signed-out callers get 401 and other roles 403, before validation.
     * Only roles that can open the list see the 422.
     *
     * @return array<string, array{0: ?string, 1: string, 2: int}>
     */
    public static function sortAccessMatrix(): array
    {
        $lists = [
            'concerns' => '/api/v1/staff/concerns',
            'event requests' => '/api/v1/staff/event-requests',
            'offices' => '/api/v1/admin/offices',
            'users' => '/api/v1/admin/users',
            'personnel' => '/api/v1/admin/personnel',
            'routing' => '/api/v1/admin/routing-destinations',
        ];
        // Expected status per role for [concerns, event requests, and the four admin lists].
        $expected = [
            'signed out' => [null, [401, 401, 401]],
            'resident' => [Role::RESIDENT, [403, 403, 403]],
            'assigned personnel' => [Role::ASSIGNED_PERSONNEL, [422, 403, 403]],
            'authorized personnel' => [Role::AUTHORIZED_PERSONNEL, [422, 422, 403]],
            'administrator' => [Role::ADMINISTRATOR, [422, 422, 422]],
        ];
        $cases = [];
        foreach ($expected as $who => [$role, [$concerns, $events, $admin]]) {
            foreach ($lists as $name => $url) {
                $status = match ($name) {
                    'concerns' => $concerns,
                    'event requests' => $events,
                    default => $admin,
                };
                $cases["{$who} on {$name}"] = [$role, $url, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('sortAccessMatrix')]
    public function test_authorization_is_checked_before_sort_validation(?string $role, string $url, int $status): void
    {
        if ($role === Role::ASSIGNED_PERSONNEL) {
            Sanctum::actingAs(Personnel::factory()->create()->user); // a real assignee with an office
        } elseif ($role !== null) {
            $this->actingAsRole($role);
        }

        $response = $this->getJson("{$url}?sort=status;DROP%20TABLE%20users")->assertStatus($status)->assertJsonPath('success', false);

        if ($status === 422) {
            $response->assertJsonValidationErrors('sort');
        } else {
            // Refused before validation: no field errors are revealed.
            $response->assertJsonMissingPath('errors');
        }
    }

    public function test_a_field_with_a_trailing_newline_fails_the_character_check(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        // "status\n" as the first of two fields (the middleware only trims the whole value).
        // With a "$" anchor it would pass the character check and be reported as unknown;
        // with "\z" it fails the character check itself.
        $this->getJson('/api/v1/staff/concerns?sort=status%0A,reference_no')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sort' => 'may contain only lower-case letters and underscores']);
    }

    public function test_an_empty_sort_parameter_uses_the_default_order(): void
    {
        $this->seedConcerns();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        // Like every empty filter value, "sort=" is ignored.
        $this->assertSame($this->returnedIds('/api/v1/staff/concerns', 'concern_id'), $this->returnedIds('/api/v1/staff/concerns?sort=', 'concern_id'));
    }

    // --- Combined with filters, pagination, scope, and the legacy alias ------------------

    public function test_sort_combines_with_filters_and_pagination_links(): void
    {
        $this->seedEventRequests();
        EventRequest::factory()->count(4)->create();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $query = 'awaiting_decision=1&sort=event_title,-submitted_at&per_page=5';
        $first = $this->getJson("/api/v1/staff/event-requests?{$query}")->assertOk();
        $this->assertStringContainsString('sort=event_title%2C-submitted_at', $first->json('links.next'));
        $this->assertStringContainsString('awaiting_decision=1', $first->json('links.next'));

        $all = [...collect($first->json('data'))->pluck('event_request_id')->all(),
            ...$this->returnedIds("/api/v1/staff/event-requests?{$query}&page=2", 'event_request_id')];
        $openIds = EventRequest::whereIn('status', EventRequest::OPEN_STATUSES)->pluck('event_request_id')->all();
        $expected = array_values(array_filter(
            $this->expectedOrder(EventRequest::class, 'event_request_id', [['event_title', false], ['submitted_at', true]]),
            fn (int $id) => in_array($id, $openIds, true),
        ));
        $this->assertSame($expected, $all);
    }

    public function test_sorting_never_widens_the_assigned_personnel_scope(): void
    {
        $mine = Personnel::factory()->create();
        $own = Concern::factory()->assigned($mine)->create();
        Concern::factory()->assigned()->create();
        Concern::factory()->count(2)->create();

        Sanctum::actingAs($mine->user);
        foreach (['status', '-status', 'reference_no', '-submitted_at', 'status,-reference_no'] as $sort) {
            $response = $this->getJson("/api/v1/staff/concerns?sort={$sort}")->assertOk();
            $this->assertSame([$own->concern_id], collect($response->json('data'))->pluck('concern_id')->all(), "sort={$sort}");
            $this->assertSame(1, $response->json('meta.total'));
        }
    }

    public function test_the_legacy_alias_sorts_the_same_way(): void
    {
        $this->seedUsers();
        $this->actingAsAdmin();

        $v1 = $this->getJson('/api/v1/admin/users?sort=-last_login_at,full_name&per_page=50')->assertOk();
        $legacy = $this->getJson('/api/admin/users?sort=-last_login_at,full_name&per_page=50')->assertOk()->assertHeader('Deprecation', '@1794240000');
        $this->assertSame(collect($v1->json('data'))->pluck('user_id')->all(), collect($legacy->json('data'))->pluck('user_id')->all());
    }

    // --- Query counts stay flat with sorting -------------------------------------------

    public function test_sorting_does_not_add_queries_per_row(): void
    {
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $url = '/api/v1/staff/concerns?sort=status,-reference_no';

        $this->seedConcerns();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->getJson($url)->assertOk(); // warm-up
        $few = $count($url);
        $this->seedConcerns();
        $this->assertSame($few, $count($url));
    }
}
