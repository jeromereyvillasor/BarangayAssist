<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ApiContractFixtureController;
use Tests\TestCase;
use Throwable;

/**
 * The API response contract the React app depends on (frontend/src/services/api/client.ts):
 *
 * - Success: HTTP 2xx and { "success": true, "data": ... } (plus "links" and "meta" on paginated lists).
 * - Failure: HTTP 4xx/5xx and { "success": false, "message": "..." } (plus "errors" on 422 only).
 * - "success" always matches the HTTP status, and failure messages never leak internals.
 *
 * The routes below exist only for this test.
 */
class ApiResponseContractTest extends TestCase
{
    /** Text that must never appear in a response: it stands for internal details. */
    private const SECRET = 'internal-detail-db-host-10.0.0.5';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->prefix('api/v1/__contract')->group(function () {
            foreach (['plain', 'resource', 'collection', 'paginated', 'created', 'accepted'] as $action) {
                Route::get($action, [ApiContractFixtureController::class, $action]);
            }

            Route::get('throw/{case}', fn (string $case) => throw $this->exceptionFor($case));
            Route::get('method-only', fn () => 'ok');
        });

        // A non-API page: errors here are left to Laravel's normal (HTML) handling.
        Route::get('__contract-web/throw', fn () => throw new RuntimeException(self::SECRET));
    }

    private function exceptionFor(string $case): Throwable
    {
        return match ($case) {
            'validation' => ValidationException::withMessages(['barangay_id' => ['Select a barangay.']]),
            'forbidden' => new AuthorizationException,
            'forbidden-custom' => new AuthorizationException('This account is not active.'),
            'model-missing' => (new ModelNotFoundException)->setModel(User::class, [5]),
            'conflict' => new ConflictHttpException('This request changed since you opened it. Reload to see the latest.'),
            'csrf' => new TokenMismatchException('CSRF token mismatch.'),
            'throttled' => new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 30]),
            'http-no-message' => new HttpException(503),
            default => new RuntimeException(self::SECRET),
        };
    }

    private function assertFailure(TestResponse $response, int $status, string $message): void
    {
        $response->assertStatus($status)
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['success' => false, 'message' => $message]);
    }

    // --- Success envelope -------------------------------------------------------

    public function test_plain_data_is_wrapped_in_the_success_envelope(): void
    {
        $this->getJson('/api/v1/__contract/plain')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['reference_no' => 'BA-C-2026-TEST0001']]);
    }

    public function test_a_resource_keeps_its_data_wrapper_and_gains_success(): void
    {
        $this->getJson('/api/v1/__contract/resource')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['id' => 7, 'name' => 'Anilao']]);
    }

    public function test_a_resource_collection_uses_the_same_envelope(): void
    {
        $this->getJson('/api/v1/__contract/collection')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => [['id' => 1], ['id' => 2]]]);
    }

    public function test_a_paginated_list_adds_links_and_the_meta_the_frontend_reads(): void
    {
        $this->getJson('/api/v1/__contract/paginated')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure([
                'success',
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                // The fields of PaginationMeta in frontend/src/types/api.ts
                'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
            ])
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);
    }

    public function test_created_and_accepted_statuses_keep_the_envelope(): void
    {
        $this->getJson('/api/v1/__contract/created')
            ->assertCreated()
            ->assertExactJson(['success' => true, 'data' => ['id' => 9]]);

        $this->getJson('/api/v1/__contract/accepted')
            ->assertAccepted()
            ->assertExactJson(['success' => true, 'data' => ['queued' => true]]);
    }

    public function test_ok_refuses_a_non_2xx_status_so_success_always_matches_the_status(): void
    {
        foreach ([199, 302, 404, 422, 503] as $status) {
            try {
                (new ApiContractFixtureController)->respond([], $status);
                $this->fail("ok() accepted status {$status}.");
            } catch (LogicException $e) {
                $this->assertStringContainsString((string) $status, $e->getMessage());
            }
        }

        $this->assertSame(204, (new ApiContractFixtureController)->respond(null, 204)->getStatusCode());
    }

    // --- Failure envelope -------------------------------------------------------

    public function test_validation_failures_add_field_errors(): void
    {
        $this->getJson('/api/v1/__contract/throw/validation')
            ->assertUnprocessable()
            ->assertExactJson([
                'success' => false,
                'message' => 'Some fields need your attention.',
                'errors' => ['barangay_id' => ['Select a barangay.']],
            ]);
    }

    public function test_a_default_authorization_message_is_replaced_and_a_specific_one_is_kept(): void
    {
        $this->assertFailure($this->getJson('/api/v1/__contract/throw/forbidden'), 403, 'You do not have permission to perform this action.');
        $this->assertFailure($this->getJson('/api/v1/__contract/throw/forbidden-custom'), 403, 'This account is not active.');
    }

    public function test_not_found_messages_never_reveal_models_or_routes(): void
    {
        $model = $this->getJson('/api/v1/__contract/throw/model-missing');
        $this->assertFailure($model, 404, 'The requested resource was not found.');
        $this->assertStringNotContainsString('User', $model->getContent());

        $route = $this->getJson('/api/v1/__contract/no-such-endpoint');
        $this->assertFailure($route, 404, 'The requested endpoint does not exist.');
        $this->assertStringNotContainsString('no-such-endpoint', $route->getContent());
    }

    public function test_method_not_allowed_conflict_and_csrf_failures(): void
    {
        $this->assertFailure($this->postJson('/api/v1/__contract/method-only'), 405, 'This method is not allowed for the requested resource.');
        $this->assertFailure($this->getJson('/api/v1/__contract/throw/conflict'), 409, 'This request changed since you opened it. Reload to see the latest.');
        $this->assertFailure($this->getJson('/api/v1/__contract/throw/csrf'), 419, 'Your session has expired. Refresh the page and try again.');
    }

    public function test_rate_limit_failures_keep_the_retry_after_header(): void
    {
        $response = $this->getJson('/api/v1/__contract/throw/throttled');

        $this->assertFailure($response, 429, 'Too many attempts. Please wait and try again.');
        $response->assertHeader('Retry-After', '30');
    }

    public function test_an_http_error_without_a_message_gets_a_generic_one(): void
    {
        $this->assertFailure($this->getJson('/api/v1/__contract/throw/http-no-message'), 503, 'The request could not be completed.');
    }

    public function test_unexpected_errors_never_leak_details_even_with_debug_enabled(): void
    {
        // Details are added only in the local environment; tests run as "testing".
        config(['app.debug' => true]);

        $response = $this->getJson('/api/v1/__contract/throw/unexpected');

        $this->assertFailure($response, 500, 'An unexpected server error occurred. Please try again later.');
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function test_api_errors_are_json_even_without_an_accept_header(): void
    {
        $this->assertFailure(
            $this->get('/api/v1/__contract/throw/conflict'),
            409,
            'This request changed since you opened it. Reload to see the latest.'
        );
    }

    public function test_errors_on_non_api_pages_are_not_turned_into_api_json(): void
    {
        $response = $this->get('/__contract-web/throw', ['Accept' => 'text/html']);

        $response->assertStatus(500);
        $this->assertStringStartsWith('text/html', $response->headers->get('Content-Type'));
    }

    // --- Health check -----------------------------------------------------------

    public function test_health_uses_the_failure_envelope_when_the_database_is_unreachable(): void
    {
        DB::shouldReceive('select')->once()->andThrow(new RuntimeException(self::SECRET));

        $response = $this->getJson('/api/v1/health');

        $this->assertFailure($response, 503, 'The database is unavailable.');
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }
}
