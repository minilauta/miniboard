<?php

namespace minichan\middlewares;

use Closure;
use minichan\core;

require_once __ROOT__ . '/core/router.php';
require_once __ROOT__ . '/core/rate_limiter.php';
require_once __ROOT__ . '/core/translator.php';
require_once __ROOT__ . '/common/exception.php';
require_once __ROOT__ . '/common/funcs_common.php';

class RateLimitMiddleware
{
	public const ANY = '*';
	public const METHODS = [HTTP_POST, HTTP_PUT, HTTP_PATCH, HTTP_DELETE];

	private ?core\RateLimiter $limiter = null;

	public function __construct(
		private array $rules,
		private bool $cloudflare,
		private Closure $limiter_factory,
	) {}

	public function __invoke(array $params, core\Route $route): bool
	{
		if (!in_array($route->method, self::METHODS, true) || funcs_common_is_logged_in()) {
			return true;
		}

		try {
			$wait = $this->check($route->method, $route->uri, funcs_common_get_client_remote_address($this->cloudflare, $_SERVER));
		} catch (\Exception $ex) {
			error_log('rate_limit_mw: rate limiting failed: ' . $ex->getMessage());
			return true;
		}

		if ($wait === 0) {
			return true;
		}

		header("Retry-After: {$wait}");
		header('Content-Type:application/json');
		http_response_code(SC_TOO_MANY_REQUESTS);
		echo json_encode(['error_message' => __('ratelimit.throttled', ['seconds' => $wait])]);
		return false;
	}

	/**
	 * Counts a request of a client against the rules of its route, returns 0 if the request is within every limit.
	 */
	public function check(string $method, string $route, string $client): int
	{
		$wait = 0;
		foreach (self::match_rules($this->rules, $method, $route) as $rule => $limit) {
			$this->limiter ??= ($this->limiter_factory)();
			$wait = max($wait, $this->limiter->hit($rule, $client, $limit['limit'], $limit['window']));
		}

		return $wait;
	}

	public static function match_rules(array $rules, string $method, string $route): array
	{
		if (!in_array($method, self::METHODS, true)) {
			return [];
		}

		return array_intersect_key($rules, array_flip([self::ANY, "{$method} {$route}"]));
	}
}
