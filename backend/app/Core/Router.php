<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Small method + path router. Paths may contain {name} segments.
 * Each route maps to [ControllerClass::class, 'method'] plus optional
 * middleware callables that run before the controller.
 */
final class Router
{
    /** @var array<int, array{method: string, pattern: string, keys: string[], handler: array{0: class-string, 1: string}, middleware: callable[]}> */
    private array $routes = [];

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param callable[] $middleware each receives the Request
     */
    public function add(string $method, string $path, array $handler, array $middleware = []): void
    {
        $keys = [];
        $pattern = preg_replace_callback('/\{(\w+)\}/', static function (array $m) use (&$keys): string {
            $keys[] = $m[1];
            return '([^/]+)';
        }, rtrim($path, '/') ?: '/');

        $this->routes[] = [
            'method'     => strtoupper($method),
            'pattern'    => '#^' . $pattern . '$#',
            'keys'       => $keys,
            'handler'    => $handler,
            'middleware' => $middleware,
        ];
    }

    public function get(string $path, array $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    public function post(string $path, array $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    public function put(string $path, array $handler, array $middleware = []): void
    {
        $this->add('PUT', $path, $handler, $middleware);
    }

    public function patch(string $path, array $handler, array $middleware = []): void
    {
        $this->add('PATCH', $path, $handler, $middleware);
    }

    public function delete(string $path, array $handler, array $middleware = []): void
    {
        $this->add('DELETE', $path, $handler, $middleware);
    }

    public function dispatch(Request $request): never
    {
        $pathMatched = false;

        foreach ($this->routes as $route) {
            if (!preg_match($route['pattern'], $request->path, $matches)) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }

            $params = array_combine($route['keys'], array_slice($matches, 1)) ?: [];
            $request = $request->withParams(array_map('urldecode', $params));

            foreach ($route['middleware'] as $middleware) {
                $middleware($request);
            }

            [$class, $method] = $route['handler'];
            (new $class())->$method($request);

            // Controllers always end by sending a Response; reaching here is a bug.
            throw new \LogicException("Handler {$class}::{$method} did not send a response.");
        }

        if ($pathMatched) {
            throw new HttpException(405, 'This method is not allowed for the requested resource.');
        }
        throw HttpException::notFound('The requested endpoint does not exist.');
    }
}
