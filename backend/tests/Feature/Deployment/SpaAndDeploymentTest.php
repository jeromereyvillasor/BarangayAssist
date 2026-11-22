<?php

namespace Tests\Feature\Deployment;

use App\Http\Controllers\SpaController;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Single-origin deployment: the built React app is served by Laravel for browser
 * routes, while API, Sanctum, health, and asset paths keep their own behaviour.
 * Also checks the security headers, the queue cron entry, and the production
 * environment template. No test reads or writes backend/public.
 */
class SpaAndDeploymentTest extends TestCase
{
    private string $index;

    protected function setUp(): void
    {
        parent::setUp();
        $this->index = sys_get_temp_dir().DIRECTORY_SEPARATOR.'barangayassist-spa-'.bin2hex(random_bytes(6)).'.html';
    }

    protected function tearDown(): void
    {
        File::delete($this->index);
        parent::tearDown();
    }

    private function withBuild(): void
    {
        File::put($this->index, '<!doctype html><html><head><title>BarangayAssist</title></head><body><div id="root"></div></body></html>');
        config(['barangayassist.spa.index' => $this->index]);
    }

    // --- React routes -------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function browserRoutes(): array
    {
        return [
            'home' => ['/'],
            'login' => ['/login'],
            'nested staff route' => ['/staff/concerns/12'],
            'admin route' => ['/admin/routing-destinations'],
            'public event suggestion tracking' => ['/event-requests/track'],
            'query string' => ['/concerns/track?ref=BA-C-2026-ABCDEFGH'],
            'path that only starts with "api"' => ['/apiary'],
        ];
    }

    #[DataProvider('browserRoutes')]
    public function test_browser_routes_serve_the_react_application(string $uri): void
    {
        $this->withBuild();

        $response = $this->get($uri)->assertOk()->assertSee('<div id="root"></div>', false);

        $this->assertStringStartsWith('text/html', $response->headers->get('Content-Type'));
        $this->assertSame(SpaController::CONTENT_SECURITY_POLICY, $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));
    }

    public function test_without_a_build_the_home_page_is_the_welcome_page_and_other_routes_are_404(): void
    {
        config(['barangayassist.spa.index' => $this->index]);

        $this->get('/')->assertOk()->assertDontSee('<div id="root"></div>', false);
        $this->get('/login')->assertNotFound();
    }

    // --- Paths the React fallback must never answer -------------------------------------

    public function test_unknown_api_routes_keep_the_json_404_for_every_method(): void
    {
        $this->withBuild();

        foreach (['/api/v1/does-not-exist', '/api/no-such-endpoint', '/api/v2/anything', '/api'] as $uri) {
            $this->getJson($uri)->assertNotFound()->assertJsonPath('success', false);
            $this->get($uri)->assertNotFound()->assertDontSee('<div id="root"></div>', false);
        }
        $this->postJson('/api/v1/does-not-exist')->assertNotFound();
        $this->deleteJson('/api/v1/nothing/here')->assertNotFound();
    }

    public function test_existing_api_sanctum_and_health_routes_still_work(): void
    {
        $this->withBuild();

        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('success', true);
        $this->get('/sanctum/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');
        $this->get('/up')->assertOk()->assertDontSee('<div id="root"></div>', false);
        $this->getJson('/api/v1/staff/concerns')->assertUnauthorized();
    }

    /** @return array<string, array{0: string}> */
    public static function nonApplicationPaths(): array
    {
        return [
            'missing built asset' => ['/assets/index-missing.js'],
            'missing file with an extension' => ['/favicon.svg'],
            'environment file' => ['/.env'],
            'storage' => ['/storage/app/private/uploads/x.jpg'],
            'sanctum path' => ['/sanctum/other'],
            'old Vite build folder' => ['/build/manifest'],
        ];
    }

    #[DataProvider('nonApplicationPaths')]
    public function test_files_and_reserved_paths_are_never_answered_with_the_react_page(string $uri): void
    {
        $this->withBuild();

        $this->get($uri)->assertNotFound()->assertDontSee('<div id="root"></div>', false);
    }

    // --- Security headers ---------------------------------------------------------------

    public function test_every_response_carries_the_baseline_security_headers(): void
    {
        $this->withBuild();

        foreach ([$this->getJson('/api/v1/health'), $this->get('/login'), $this->getJson('/api/v1/nope')] as $response) {
            $response->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
                ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        }
    }

    public function test_hsts_is_sent_only_over_https_and_only_when_enabled(): void
    {
        $this->assertFalse(config('barangayassist.security.hsts'), 'off by default');
        $this->get('https://localhost/up')->assertHeaderMissing('Strict-Transport-Security');

        config(['barangayassist.security.hsts' => true]);
        $this->get('http://localhost/up')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/up')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_forwarded_headers_are_ignored_unless_proxies_are_configured(): void
    {
        $this->assertNull(config('trustedproxy.proxies'));

        $this->withBuild();
        $this->get('/login', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.9'])->assertOk();
        $this->assertFalse(request()->isSecure(), 'X-Forwarded-Proto from an untrusted client is ignored');
        $this->assertNotSame('203.0.113.9', request()->ip(), 'X-Forwarded-For from an untrusted client is ignored');
    }

    public function test_the_public_htaccess_blocks_hidden_files_and_routes_home_through_laravel(): void
    {
        $htaccess = File::get(base_path('public/.htaccess'));

        $this->assertStringContainsString('RewriteRule (^|/)\.(?!well-known(/|$)) - [F,L]', $htaccess);
        $this->assertStringContainsString('DirectoryIndex index.php', $htaccess);
        $this->assertStringContainsString('RewriteRule ^ index.php [L]', $htaccess, 'the Laravel front controller rule is kept');
    }

    // --- Queue cron -----------------------------------------------------------------------

    public function test_the_scheduler_runs_one_short_lived_queue_worker_at_a_time(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'queue:work'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        foreach (['database', '--stop-when-empty', '--max-time=50'] as $option) {
            $this->assertStringContainsString($option, $event->command);
        }
        $this->assertGreaterThan(
            (int) config('barangayassist.ai.timeout_seconds') + 15,
            (int) config('queue.connections.database.retry_after'),
            'a job is never handed to a second worker while it may still be running'
        );
    }

    // --- Production environment template ------------------------------------------------------

    public function test_the_production_template_is_complete_safe_and_has_no_secrets(): void
    {
        $template = File::get(dirname(base_path()).'/deploy/env.production.example');
        preg_match_all('/^([A-Z][A-Z0-9_]*)=(.*)$/m', $template, $m);
        $values = array_combine($m[1], $m[2]);

        foreach (['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_KEY' => '', 'DB_CONNECTION' => 'mysql', 'SESSION_DRIVER' => 'database',
            'SESSION_SECURE_COOKIE' => 'true', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database', 'AI_PROVIDER' => '', 'AI_API_KEY' => '',
            'AI_EXTERNAL_CALLS_ENABLED' => 'false', 'AI_TIMEOUT_SECONDS' => '20', 'AI_CONNECT_TIMEOUT_SECONDS' => '5', 'SECURITY_HSTS' => 'false', 'TRUSTED_PROXIES' => ''] as $key => $expected) {
            $this->assertSame($expected, $values[$key] ?? null, $key);
        }
        foreach (['APP_URL', 'SANCTUM_STATEFUL_DOMAINS', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $placeholder) {
            $this->assertMatchesRegularExpression('/<[^>]+>/', $values[$placeholder], "$placeholder is a placeholder");
        }

        // Every setting this application reads from .env is listed (UPLOADS_ROOT is deliberately left out).
        preg_match_all("/env\\('([A-Z0-9_]+)'/", File::get(config_path('barangayassist.php')), $used);
        $missing = array_diff(array_unique($used[1]), array_keys($values), ['UPLOADS_ROOT', 'UPLOAD_MAX_KB', 'UPLOAD_MAX_DIMENSION']);
        $this->assertSame([], array_values($missing), 'settings missing from the production template');
        $this->assertArrayNotHasKey('UPLOADS_ROOT', $values, 'an empty UPLOADS_ROOT would break uploads');
        $this->assertArrayNotHasKey('DEMO_PASSWORD', $values, 'demo passwords are never stored in .env');
    }
}
