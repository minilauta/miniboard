<?php

namespace minichan\core;

use Closure;
use Exception;

define('HTTP_GET', 'GET');
define('HTTP_POST', 'POST');
define('HTTP_PUT', 'PUT');
define('HTTP_PATCH', 'PATCH');
define('HTTP_DELETE', 'DELETE');
define('HTTP_METHODS', [HTTP_GET, HTTP_POST, HTTP_PUT, HTTP_PATCH, HTTP_DELETE]);

class Route
{
	public string $method;
	public string $uri;
	public $handler;

	public function __construct(string $method, string $uri, Closure $handler)
	{
		$this->method = $method;
		$this->uri = $uri;
		$this->handler = $handler;
	}
}

class Router
{
	/**
	 * Summary of middlewares
	 * @var callable
	 */
	private array $middlewares;
	/**
	 * Routes without params, keyed by method and normalized URI
	 * @var array<string, array<string, Route>>
	 */
	public array $static_routes;
	/**
	 * Routes with params, keyed by method and URI regex
	 * @var array<string, array<string, Route>>
	 */
	public array $param_routes;

	public function __construct()
	{
		$this->middlewares = [];
		$this->static_routes = [];
		$this->param_routes = [];
	}

	public function add_middleware(Closure $handler): void
	{
		$this->middlewares[] = $handler;
	}

	public function add_route(string $method, string $uri, Closure $handler): void
	{
		if (!in_array($method, HTTP_METHODS)) {
			throw new Exception('invalid http method');
		}

		$route = new Route($method, $uri, $handler);

		if (!str_contains($uri, '/:')) {
			$this->static_routes[$method][self::normalize_uri($uri)] = $route;
			return;
		}

		$uri_pattern = preg_replace('/\/:([^\/]+)/', '/(?P<$1>[^/]+)', $uri);
		$this->param_routes[$method][$uri_pattern] = $route;
	}

	public function match_route(string $method, string $uri): void
	{
		$uri = self::normalize_uri($uri);

		$route = $this->static_routes[$method][$uri] ?? null;
		if ($route !== null) {
			$this->dispatch($route, []);
			return;
		}

		foreach ($this->param_routes[$method] ?? [] as $uri_pattern => $route) {
			$matches = [];
			if (preg_match("#^{$uri_pattern}$#", $uri, $matches)) {
				$this->dispatch($route, array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY));
				return;
			}
		}

		throw new Exception('not found', 404);
	}

	private function dispatch(Route $route, array $params): void
	{
		foreach ($this->middlewares as $middleware) {
			if (call_user_func($middleware, $params, $route) === false) {
				return;
			}
		}

		call_user_func($route->handler, $params);
	}

	private static function normalize_uri(string $uri): string
	{
		$uri = strlen($uri) > 1 ? rtrim($uri, '/') : $uri;
		return strtolower($uri);
	}
}
