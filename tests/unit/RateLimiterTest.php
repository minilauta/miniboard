<?php

use PHPUnit\Framework\TestCase;
use minichan\core\Counter;
use minichan\core\RateLimiter;

require_once __ROOT__ . '/core/rate_limiter.php';

/**
 * In-memory counters, without expiry.
 */
class MemoryCounter implements Counter
{
	/** @var array<string, int> */
	public array $counts = [];

	/** @var array<string, int> TTL of each counter */
	public array $ttls = [];

	public function increment(string $key, int $ttl): int
	{
		$this->ttls[$key] ??= $ttl;
		return $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
	}
}

class RateLimiterTest extends TestCase
{
	private MemoryCounter $counter;
	private int $now;
	private RateLimiter $limiter;

	protected function setUp(): void
	{
		$this->counter = new MemoryCounter();
		$this->now = 1200;
		$this->limiter = new RateLimiter($this->counter, fn() => $this->now);
	}

	public function test_allows_requests_up_to_the_limit(): void
	{
		for ($i = 0; $i < 3; $i++) {
			$this->assertSame(0, $this->limiter->hit('rule', '127.0.0.1', 3, 60));
		}

		$this->assertSame(60, $this->limiter->hit('rule', '127.0.0.1', 3, 60));
		$this->assertSame(60, $this->limiter->hit('rule', '127.0.0.1', 3, 60));
	}

	public function test_wait_is_the_time_until_the_window_resets(): void
	{
		$this->now = 1230;
		$this->limiter->hit('rule', '127.0.0.1', 1, 60);

		$this->assertSame(30, $this->limiter->hit('rule', '127.0.0.1', 1, 60));

		$this->now = 1259;
		$this->assertSame(1, $this->limiter->hit('rule', '127.0.0.1', 1, 60));
	}

	public function test_next_window_resets_the_count(): void
	{
		$this->limiter->hit('rule', '127.0.0.1', 1, 60);
		$this->assertGreaterThan(0, $this->limiter->hit('rule', '127.0.0.1', 1, 60));

		$this->now = 1260;
		$this->assertSame(0, $this->limiter->hit('rule', '127.0.0.1', 1, 60));
	}

	public function test_clients_are_counted_separately(): void
	{
		$this->limiter->hit('rule', '127.0.0.1', 1, 60);

		$this->assertSame(0, $this->limiter->hit('rule', '127.0.0.2', 1, 60));
		$this->assertGreaterThan(0, $this->limiter->hit('rule', '127.0.0.1', 1, 60));
	}

	public function test_rules_are_counted_separately(): void
	{
		$this->limiter->hit('rule', '127.0.0.1', 1, 60);

		$this->assertSame(0, $this->limiter->hit('other', '127.0.0.1', 1, 60));
		$this->assertGreaterThan(0, $this->limiter->hit('rule', '127.0.0.1', 1, 60));
	}

	public function test_counter_expires_with_the_window_and_hashes_the_client(): void
	{
		$this->limiter->hit('rule', '127.0.0.1', 1, 60);

		$this->assertSame(['rule.1200.' . sha1('127.0.0.1') => 60], $this->counter->ttls);
	}

	public function test_uses_time_by_default(): void
	{
		$limiter = new RateLimiter($this->counter);
		$limiter->hit('rule', '127.0.0.1', 1, 1);

		$key = array_key_first($this->counter->counts);
		$window_start = (int) explode('.', $key)[1];
		$this->assertEqualsWithDelta(time(), $window_start, 1);
	}
}
