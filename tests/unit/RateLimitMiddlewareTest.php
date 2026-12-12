<?php

use PHPUnit\Framework\TestCase;
use minichan\core\Counter;
use minichan\core\RateLimiter;
use minichan\core\Route;
use minichan\core\Translator;
use minichan\middlewares\RateLimitMiddleware;

require_once __ROOT__ . '/middlewares/rate_limit_mw.php';

class RateLimitMiddlewareTest extends TestCase
{
	private const RULES = [
		'*' => ['limit' => 3, 'window' => 60],
		'POST /manage/login' => ['limit' => 1, 'window' => 300],
	];

	private Counter $counter;
	private int $limiters_created = 0;
	private mixed $session = null;
	private mixed $remote_addr = null;
	private mixed $translator = null;

	protected function setUp(): void
	{
		$this->session = $_SESSION ?? null;
		$this->remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		$this->translator = $GLOBALS['translator'] ?? null;

		$_SESSION = [];
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$GLOBALS['translator'] = new Translator(__ROOT__ . '/lang', 'en');

		$this->counter = new class implements Counter {
			private array $counts = [];

			public function increment(string $key, int $ttl): int
			{
				return $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
			}
		};
	}

	protected function tearDown(): void
	{
		$_SESSION = $this->session;
		$_SERVER['REMOTE_ADDR'] = $this->remote_addr;
		$GLOBALS['translator'] = $this->translator;
	}

	private function middleware(array $rules = self::RULES, ?Closure $limiter_factory = null): RateLimitMiddleware
	{
		return new RateLimitMiddleware($rules, false, $limiter_factory ?? function () {
			$this->limiters_created++;
			return new RateLimiter($this->counter, fn() => 1200);
		});
	}

	private static function route(string $method, string $uri): Route
	{
		return new Route($method, $uri, function () {});
	}

	public function test_get_requests_have_no_rules(): void
	{
		$this->assertSame([], RateLimitMiddleware::match_rules(self::RULES, HTTP_GET, '/manage/login'));
	}

	public function test_modifying_requests_have_the_any_rule(): void
	{
		foreach ([HTTP_POST, HTTP_PUT, HTTP_PATCH, HTTP_DELETE] as $method) {
			$this->assertSame(['*' => self::RULES['*']], RateLimitMiddleware::match_rules(self::RULES, $method, '/:board_id/:post_id/hide'), $method);
		}
	}

	public function test_requests_have_the_rule_of_their_route(): void
	{
		$this->assertSame(self::RULES, RateLimitMiddleware::match_rules(self::RULES, HTTP_POST, '/manage/login'));
		$this->assertSame(['*' => self::RULES['*']], RateLimitMiddleware::match_rules(self::RULES, HTTP_PUT, '/manage/login'));
	}

	public function test_requests_without_matching_rules(): void
	{
		$rules = ['POST /manage/login' => self::RULES['POST /manage/login']];

		$this->assertSame([], RateLimitMiddleware::match_rules($rules, HTTP_POST, '/:board_id'));
		$this->assertSame([], RateLimitMiddleware::match_rules([], HTTP_POST, '/manage/login'));
	}

	public function test_check_counts_against_every_rule(): void
	{
		$middleware = $this->middleware();

		// the rule of the route is exceeded first
		$this->assertSame(0, $middleware->check(HTTP_POST, '/manage/login', '127.0.0.1'));
		$this->assertSame(300, $middleware->check(HTTP_POST, '/manage/login', '127.0.0.1'));

		// the third request of the any rule is allowed, the fourth is not
		$this->assertSame(0, $middleware->check(HTTP_POST, '/:board_id', '127.0.0.1'));
		$this->assertSame(60, $middleware->check(HTTP_POST, '/:board_id', '127.0.0.1'));
	}

	public function test_check_returns_the_longest_wait(): void
	{
		$middleware = $this->middleware(['*' => ['limit' => 1, 'window' => 60], 'POST /manage/login' => ['limit' => 1, 'window' => 300]]);
		$middleware->check(HTTP_POST, '/manage/login', '127.0.0.1');

		$this->assertSame(300, $middleware->check(HTTP_POST, '/manage/login', '127.0.0.1'));
	}

	public function test_check_creates_the_limiter_once_and_only_when_needed(): void
	{
		$middleware = $this->middleware();
		$middleware->check(HTTP_GET, '/manage/login', '127.0.0.1');
		$this->assertSame(0, $this->limiters_created);

		$middleware->check(HTTP_POST, '/manage/login', '127.0.0.1');
		$middleware->check(HTTP_POST, '/:board_id', '127.0.0.1');
		$this->assertSame(1, $this->limiters_created);
	}

	public function test_request_within_limits_continues(): void
	{
		$middleware = $this->middleware();

		$this->assertTrue($middleware([], self::route(HTTP_POST, '/manage/login')));
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_request_over_limit_is_stopped_with_an_error(): void
	{
		$middleware = $this->middleware();
		$route = self::route(HTTP_POST, '/manage/login');
		$middleware([], $route);

		$this->expectOutputString(json_encode(['error_message' => 'Too many requests, please wait 300 seconds before trying again']));
		$this->assertFalse($middleware([], $route));
	}

	public function test_clients_are_identified_by_ip_address(): void
	{
		$middleware = $this->middleware();
		$route = self::route(HTTP_POST, '/manage/login');
		$middleware([], $route);

		$_SERVER['REMOTE_ADDR'] = '127.0.0.2';
		$this->assertTrue($middleware([], $route));
	}

	public function test_get_requests_are_not_rate_limited(): void
	{
		$middleware = $this->middleware(['*' => ['limit' => 1, 'window' => 60]]);

		for ($i = 0; $i < 3; $i++) {
			$this->assertTrue($middleware([], self::route(HTTP_GET, '/b')));
		}
		$this->assertSame(0, $this->limiters_created);
	}

	public function test_logged_in_users_are_not_rate_limited(): void
	{
		$_SESSION = ['mb_username' => 'mod', 'mb_role' => MB_ROLE_MODERATOR];
		$middleware = $this->middleware();

		for ($i = 0; $i < 3; $i++) {
			$this->assertTrue($middleware([], self::route(HTTP_POST, '/manage/login')));
		}
		$this->assertSame(0, $this->limiters_created);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_disabled_users_are_rate_limited(): void
	{
		$_SESSION = ['mb_username' => 'mod', 'mb_role' => MB_ROLE_DISABLED];
		$middleware = $this->middleware();
		$route = self::route(HTTP_POST, '/manage/login');
		$middleware([], $route);

		$this->expectOutputRegex('/error_message/');
		$this->assertFalse($middleware([], $route));
	}

	public function test_fails_open_if_the_counters_fail(): void
	{
		$log = tempnam(sys_get_temp_dir(), 'miniboard_test_log');
		$error_log = ini_set('error_log', $log);

		try {
			$middleware = $this->middleware(limiter_factory: fn() => throw new RuntimeException('connection refused'));

			$this->assertTrue($middleware([], self::route(HTTP_POST, '/manage/login')));
			$this->assertStringContainsString('rate_limit_mw: rate limiting failed: connection refused', file_get_contents($log));
		} finally {
			ini_set('error_log', $error_log);
			unlink($log);
		}
	}
}
