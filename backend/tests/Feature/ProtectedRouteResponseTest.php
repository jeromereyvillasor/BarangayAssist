<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/**
 * Every route behind auth:sanctum must answer a signed-out request with a JSON 401,
 * whatever the request asks for. Routes are discovered from the router, so routes
 * added in later phases are covered automatically.
 */
class ProtectedRouteResponseTest extends TestCase
{
    private const ACCEPT_HEADERS = [
        'JSON client' => 'application/json',
        'page navigation' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'image tag' => 'image/avif,image/webp,image/*,*/*;q=0.8',
        'any' => '*/*',
    ];

    /** @return array<int, array{method: string, uri: string}> */
    private function protectedRoutes(): array
    {
        return collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => in_array('auth:sanctum', $route->gatherMiddleware(), true))
            ->flatMap(fn (Route $route) => collect($route->methods())
                ->reject(fn (string $method) => $method === 'HEAD')
                ->map(fn (string $method) => [
                    'method' => $method,
                    // Any value works for route parameters: authentication runs first.
                    'uri' => '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri()),
                ]))
            ->values()
            ->all();
    }

    public function test_protected_routes_were_discovered(): void
    {
        $uris = array_column($this->protectedRoutes(), 'uri');

        $this->assertContains('/api/v1/auth/me', $uris);
        $this->assertContains('/api/v1/staff/concerns', $uris);
        $this->assertContains('/api/v1/staff/concerns/1/attachments/1', $uris);
    }

    public function test_every_protected_route_returns_json_401_for_any_signed_out_request(): void
    {
        foreach ($this->protectedRoutes() as $route) {
            foreach (self::ACCEPT_HEADERS as $label => $accept) {
                $response = $this->call($route['method'], $route['uri'], server: ['HTTP_ACCEPT' => $accept]);

                $context = "{$route['method']} {$route['uri']} ({$label})";
                $this->assertSame(401, $response->getStatusCode(), "{$context} should return 401.");
                $this->assertSame(
                    ['success' => false, 'message' => 'Authentication is required.'],
                    $response->json(),
                    "{$context} should return the JSON error envelope.",
                );
                $this->assertNull($response->headers->get('Location'), "{$context} must not redirect.");
            }
        }
    }

    public function test_a_request_without_an_accept_header_also_gets_json_401(): void
    {
        $response = $this->call('GET', '/api/v1/staff/concerns/1/attachments/1');

        $response->assertUnauthorized()->assertJsonPath('message', 'Authentication is required.');
    }
}
