<?php

namespace minichan\core;

use Closure;

require_once __DIR__ . '/cache.php';

/**
 * Fixed window rate limiter: a client can make $limit requests per window of $window seconds.
 */
class RateLimiter
{
	private Closure $clock;

	/**
	 * @param ?Closure $clock fn(): int, returns the current unix time, time() by default
	 */
	public function __construct(private Counter $counter, ?Closure $clock = null)
	{
		$this->clock = $clock ?? time(...);
	}

	public function hit(string $rule, string $client, int $limit, int $window): int
	{
		$now = ($this->clock)();
		$window_start = $now - $now % $window;

		// NOTE: the client (an IP address) is hashed
		$count = $this->counter->increment("{$rule}.{$window_start}." . sha1($client), $window);

		return $count > $limit ? $window_start + $window - $now : 0;
	}
}
