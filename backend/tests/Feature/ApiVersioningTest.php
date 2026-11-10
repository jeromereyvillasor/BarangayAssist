<?php

namespace Tests\Feature;

use App\Models\Concern;
use App\Models\Role;
use App\Models\User;
use App\Support\ApiVersion;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Feature\Concerns\ConcernTestHelpers;
use Tests\Feature\EventRequests\EventRequestTestHelpers;

/**
 * API versioning (CP-03): /api/v1 is the official prefix and /api is a
 * temporary, deprecated alias that serves the same route definitions.
 * The response envelope (CP-01) is the same under both prefixes.
 */
class ApiVersioningTest extends AdminTestCase
{
    // Both helpers define the same PHONE constants with the same values, which PHP accepts.
    use ConcernTestHelpers, EventRequestTestHelpers;

    private const SUCCESSOR = 'successor-version';

    // --- Route registration --------------------------------------------------------

    /**
     * Routes under a prefix, keyed by "METHOD path-after-prefix".
     *
     * @return array<string, array{action: string, middleware: array<int, string>}>
     */
    private function routesUnder(string $prefix, ?string $exclude = null): array
    {
        return collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $r) => str_starts_with($r->uri(), $prefix.'/') && ($exclude === null || ! str_starts_with($r->uri(), $exclude.'/')))
            ->flatMap(fn (Route $r) => collect($r->methods())
                ->reject(fn (string $m) => $m === 'HEAD')
                ->mapWithKeys(fn (string $m) => ["{$m} ".substr($r->uri(), strlen($prefix)) => [
                    'action' => $r->getActionName(),
                    'middleware' => $r->gatherMiddleware(),
                ]]))
            ->sortKeys()
            ->all();
    }

    public function test_every_route_is_served_under_v1_and_under_the_legacy_alias(): void
    {
        $v1 = collect(Router::getRoutes()->getRoutes())->filter(fn (Route $r) => str_starts_with($r->uri(), ApiVersion::PREFIX.'/'));
        $legacy = collect(Router::getRoutes()->getRoutes())->filter(fn (Route $r) => str_starts_with($r->uri(), ApiVersion::LEGACY_PREFIX.'/') && ! str_starts_with($r->uri(), ApiVersion::PREFIX.'/'));

        $this->assertCount(47, $v1);
        $this->assertCount(47, $legacy);
    }

    public function test_v1_and_legacy_routes_have_the_same_methods_actions_and_middleware(): void
    {
        $v1 = $this->routesUnder(ApiVersion::PREFIX);
        $legacy = $this->routesUnder(ApiVersion::LEGACY_PREFIX, exclude: ApiVersion::PREFIX);

        $this->assertSame(array_keys($v1), array_keys($legacy));
        $this->assertSame($v1, $legacy);

        // Both keep the "api" middleware group (Sanctum's stateful SPA sessions and CSRF).
        foreach ($v1 as $route => $definition) {
            $this->assertContains('api', $definition['middleware'], $route);
        }
    }

    // --- Deprecation headers ---------------------------------------------------------

    /** RFC 9745 value for 2026-11-10T00:00:00+08:00, the approved deprecation date. */
    private const DEPRECATION = '@1794240000';

    private function assertDeprecated(TestResponse $response, string $successorPath): void
    {
        $response->assertHeader('Deprecation', self::DEPRECATION);
        $response->assertHeader('Link', '<'.$successorPath.'>; rel="'.self::SUCCESSOR.'"');
        // No removal date has been approved, so nothing announces one.
        $response->assertHeaderMissing('Sunset');
    }

    private function assertNotDeprecated(TestResponse $response): void
    {
        $response->assertHeaderMissing('Deprecation');
        $response->assertHeaderMissing('Link');
        $response->assertHeaderMissing('Sunset');
    }

    public function test_the_deprecation_date_is_the_approved_rfc_9745_value(): void
    {
        $this->assertSame('2026-11-10T00:00:00+08:00', ApiVersion::LEGACY_DEPRECATED_AT);
        $this->assertSame(self::DEPRECATION, ApiVersion::legacyDeprecationHeader());
        // A Structured Field Date: "@" followed by an integer number of seconds.
        $this->assertMatchesRegularExpression('/^@-?\d{1,15}$/', ApiVersion::legacyDeprecationHeader());
    }

    public function test_legacy_success_responses_are_deprecated_and_otherwise_identical(): void
    {
        $legacy = $this->getJson('/api/public/barangays')->assertOk();
        $v1 = $this->getJson('/api/v1/public/barangays')->assertOk();

        $this->assertDeprecated($legacy, '/api/v1/public/barangays');
        $this->assertNotDeprecated($v1);
        $this->assertSame($v1->json(), $legacy->json());
        $legacy->assertJsonPath('success', true);
    }

    public function test_legacy_error_responses_are_deprecated_and_keep_the_envelope(): void
    {
        // 401: signed out
        $unauthorized = $this->getJson('/api/staff/overview')->assertUnauthorized()
            ->assertExactJson(['success' => false, 'message' => 'Authentication is required.']);
        $this->assertDeprecated($unauthorized, '/api/v1/staff/overview');

        // 422: validation
        $invalid = $this->postJson('/api/public/concerns', [])->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['message', 'errors' => ['barangay_id']]);
        $this->assertDeprecated($invalid, '/api/v1/public/concerns');

        // 404: a path that matches no route (only global middleware runs)
        $unknown = $this->getJson('/api/no-such-endpoint')->assertNotFound()
            ->assertExactJson(['success' => false, 'message' => 'The requested endpoint does not exist.']);
        $this->assertDeprecated($unknown, '/api/v1/no-such-endpoint');

        // 404: a route whose record does not exist
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $missing = $this->getJson('/api/staff/concerns/999999')->assertNotFound()
            ->assertExactJson(['success' => false, 'message' => 'The requested resource was not found.']);
        $this->assertDeprecated($missing, '/api/v1/staff/concerns/999999');
    }

    public function test_the_successor_link_never_includes_the_query_string(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $response = $this->getJson('/api/staff/concerns?search=BA-C-2026&status=submitted')->assertOk();

        $this->assertDeprecated($response, '/api/v1/staff/concerns');
    }

    public function test_v1_responses_are_never_deprecated(): void
    {
        $this->assertNotDeprecated($this->getJson('/api/v1/health')->assertOk());
        $this->assertNotDeprecated($this->getJson('/api/v1/staff/overview')->assertUnauthorized());
        $this->assertNotDeprecated($this->postJson('/api/v1/public/concerns', [])->assertUnprocessable());
        $this->assertNotDeprecated($this->getJson('/api/v1/no-such-endpoint')->assertNotFound());
    }

    public function test_non_api_paths_are_never_deprecated(): void
    {
        $this->assertNotDeprecated($this->get('/sanctum/csrf-cookie'));
        $this->assertNotDeprecated($this->get('/up'));
    }

    // --- Unknown versions and paths ------------------------------------------------

    public function test_unknown_versions_and_v1_paths_get_the_json_404_envelope(): void
    {
        foreach (['/api/v2/health', '/api/v2', '/api/v10/public/barangays', '/api/v1/no-such-endpoint', '/api/v1/public/nothing-here'] as $path) {
            $response = $this->getJson($path)->assertNotFound()
                ->assertExactJson(['success' => false, 'message' => 'The requested endpoint does not exist.']);
            $this->assertNotDeprecated($response);
        }

        // Even a browser request (no JSON Accept header) gets the JSON envelope under /api.
        $this->get('/api/v2/health', ['Accept' => 'text/html'])->assertNotFound()->assertJsonPath('success', false);
    }

    // --- Sanctum session authentication through v1 -----------------------------------

    public function test_sanctum_sign_in_session_and_sign_out_work_through_v1(): void
    {
        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeader('Referer', 'http://localhost:5173/');
        $user = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create(['password_hash' => 'correct-horse-battery-staple']);

        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('success', false);
        $this->get('/sanctum/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery-staple'])
            ->assertOk()->assertJsonPath('data.user_id', $user->user_id);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.user_id', $user->user_id);
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('success', true);

        $this->postJson('/api/v1/auth/logout')->assertOk()->assertJsonPath('data.signed_out', true);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_sign_in_without_a_frontend_session_is_refused_through_v1(): void
    {
        $user = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create(['password_hash' => 'correct-horse-battery-staple']);

        $this->withHeader('Referer', 'http://elsewhere.test/')
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery-staple'])
            ->assertStatus(400);
    }

    // --- Shared rate limits ------------------------------------------------------------

    public function test_both_prefixes_share_one_rate_limit_budget(): void
    {
        config(['barangayassist.rate_limits.concern_submit_max' => 2]);

        $this->post('/api/v1/public/concerns', $this->validConcern(), ['Accept' => 'application/json'])->assertCreated();
        $this->post('/api/public/concerns', $this->validConcern(['description' => 'A second concern sent through the legacy alias.']), ['Accept' => 'application/json'])->assertCreated();

        // The budget of 2 is used up for both prefixes.
        $this->post('/api/v1/public/concerns', $this->validConcern(), ['Accept' => 'application/json'])->assertTooManyRequests()->assertJsonPath('success', false);
        $this->assertDeprecated(
            $this->post('/api/public/concerns', $this->validConcern(), ['Accept' => 'application/json'])->assertTooManyRequests(),
            '/api/v1/public/concerns',
        );
        $this->assertSame(2, Concern::count());
    }

    // --- Attachment URLs ---------------------------------------------------------------

    public function test_concern_photo_urls_use_v1_and_download(): void
    {
        $reference = $this->submitConcern([], $this->photo())->assertCreated()->json('data.reference_no');
        $concern = Concern::where('reference_no', $reference)->firstOrFail();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $url = $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()->json('data.attachments.0.url');
        $this->assertStringStartsWith("/api/v1/staff/concerns/{$concern->concern_id}/attachments/", $url);

        // The legacy detail returns the same, official URL.
        $this->assertSame($url, $this->getJson("/api/staff/concerns/{$concern->concern_id}")->json('data.attachments.0.url'));

        $download = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('image/', $download->headers->get('Content-Type'));
        $this->assertNotDeprecated($download);
    }

    public function test_event_request_document_urls_use_v1_and_download(): void
    {
        $eventRequest = $this->submitted([], [$this->pdf()]);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $url = $this->getJson("/api/v1/staff/event-requests/{$eventRequest->event_request_id}")->assertOk()->json('data.attachments.0.url');
        $this->assertStringStartsWith("/api/v1/staff/event-requests/{$eventRequest->event_request_id}/attachments/", $url);

        $download = $this->get($url)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment;', $download->headers->get('Content-Disposition'));
    }
}
