<?php

use PHPUnit\Framework\TestCase;
use minichan\core\RedisCache;

require_once __ROOT__ . '/core/cache.php';

class RedisCacheTest extends TestCase
{
	private MockRedis $redis;

	protected function setUp(): void
	{
		$this->redis = new MockRedis();
	}

	public function test_set_and_get(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$cache->set('key', 'value', 60);

		$this->assertSame('value', $cache->get('key'));
	}

	public function test_get_nonexistent_key_returns_null(): void
	{
		$cache = new RedisCache('test', $this->redis);

		$this->assertNull($cache->get('nonexistent'));
	}

	public function test_set_overwrites_existing_value(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$cache->set('key', 'first', 60);
		$cache->set('key', 'second', 60);

		$this->assertSame('second', $cache->get('key'));
	}

	public function test_values_are_stored_as_prefixed_json(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$cache->set('key', ['ids' => [1, 2], 'name' => 'ä/b', 'ratio' => 1.0, 'ok' => true], 60);

		$this->assertSame('{"ids":[1,2],"name":"ä/b","ratio":1.0,"ok":true}', $this->redis->get('minichan.RedisCache[test].key'));
		$this->assertSame(['ids' => [1, 2], 'name' => 'ä/b', 'ratio' => 1.0, 'ok' => true], $cache->get('key'));
	}

	public function test_scalar_values_keep_their_type(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$cache->set('int', 42, 60);
		$cache->set('false', false, 60);
		$cache->set('empty', [], 60);

		$this->assertSame(42, $cache->get('int'));
		$this->assertFalse($cache->get('false'));
		$this->assertSame([], $cache->get('empty'));
	}

	public function test_unencodable_value_throws(): void
	{
		$cache = new RedisCache('test', $this->redis);

		$this->expectException(JsonException::class);
		$cache->set('key', "\xB1\x31", 60);
	}

	public function test_value_expires_after_ttl(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$cache->set('key', 'value', 10);

		$this->redis->now += 9;
		$this->assertSame('value', $cache->get('key'));

		$this->redis->now += 1;
		$this->assertNull($cache->get('key'));
	}

	public function test_zero_ttl_is_clamped_to_one_second(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$cache->set('key', 'value', 0);

		$this->assertSame('value', $cache->get('key'));
		$this->assertSame(1, $this->redis->ttl('minichan.RedisCache[test].key'));
	}

	public function test_different_ids_are_isolated(): void
	{
		$cache1 = new RedisCache('test', $this->redis);
		$cache2 = new RedisCache('other', $this->redis);
		$cache1->set('key', 'from_cache1', 60);
		$cache2->set('key', 'from_cache2', 60);

		$this->assertSame('from_cache1', $cache1->get('key'));
		$this->assertSame('from_cache2', $cache2->get('key'));
	}

	public function test_flush_deletes_all_keys_of_the_cache(): void
	{
		$cache = new RedisCache('test', $this->redis);
		for ($i = 0; $i < 10; $i++) {
			$cache->set("key{$i}", $i, 60);
		}

		$cache->flush();

		$this->assertSame([], $this->redis->keys());
	}

	public function test_flush_keeps_other_keys(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$other = new RedisCache('other', $this->redis);
		$cache->set('key', 'value', 60);
		$other->set('key', 'value', 60);
		$this->redis->set('PHPREDIS_SESSION:abc', 'session');

		$cache->flush();

		$this->assertNull($cache->get('key'));
		$this->assertSame('value', $other->get('key'));
		$this->assertSame('session', $this->redis->get('PHPREDIS_SESSION:abc'));
	}

	public function test_flush_escapes_glob_characters_of_id(): void
	{
		$cache = new RedisCache('a*', $this->redis);
		$other = new RedisCache('a*b', $this->redis);
		$cache->set('key', 'value', 60);
		$other->set('key', 'value', 60);

		$cache->flush();

		$this->assertNull($cache->get('key'));
		$this->assertSame('value', $other->get('key'));
	}

	public function test_increment_starts_at_one_and_counts_up(): void
	{
		$cache = new RedisCache('test', $this->redis);

		$this->assertSame(1, $cache->increment('counter', 60));
		$this->assertSame(2, $cache->increment('counter', 60));
		$this->assertSame(3, $cache->increment('counter', 60));
		$this->assertSame(1, $cache->increment('other', 60));
	}

	public function test_increment_sets_ttl_on_creation_only(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$cache->increment('counter', 60);

		$this->redis->now += 30;
		$cache->increment('counter', 60);
		$this->assertSame(30, $this->redis->ttl('minichan.RedisCache[test].counter'));

		$this->redis->now += 30;
		$this->assertSame(1, $cache->increment('counter', 60));
	}

	public function test_increment_is_a_transaction(): void
	{
		$cache = new RedisCache('test', $this->redis);
		$cache->increment('counter', 60);

		$this->assertSame([['incr', 'expire']], $this->redis->transactions);
	}

	public function test_increment_throws_if_transaction_fails(): void
	{
		$redis = new class extends MockRedis {
			public function exec(): array|false
			{
				parent::exec();
				return false;
			}
		};
		$cache = new RedisCache('test', $redis);

		$this->expectException(RuntimeException::class);
		$cache->increment('counter', 60);
	}
}

/**
 * In-memory mock of the phpredis \Redis client, implements the commands RedisCache uses with the semantics of Redis.
 * Keys expire when the clock ($now) reaches their expiry time.
 */
class MockRedis
{
	public int $now = 1_000_000;

	/** @var list<list<string>> commands of each executed transaction */
	public array $transactions = [];

	/** @var array<string, array{value: string, expires: ?int}> */
	private array $data = [];

	/** @var ?list<array{string, Closure}> commands queued by multi(), null outside of a transaction */
	private ?array $queue = null;

	/** @var array<int, string> last key returned by each SCAN cursor */
	private array $cursors = [];

	/**
	 * @param int $scan_page_size keys a SCAN call visits, COUNT is only a hint to Redis too
	 */
	public function __construct(private int $scan_page_size = 3) {}

	public function set(string $key, mixed $value, mixed $options = null): self|bool
	{
		return $this->run('set', function () use ($key, $value, $options) {
			$ttl = is_array($options) ? ($options['EX'] ?? null) : $options;
			$this->data[$key] = ['value' => (string) $value, 'expires' => $ttl !== null ? $this->now + $ttl : null];
			return true;
		});
	}

	public function get(string $key): self|string|false
	{
		return $this->run('get', fn() => $this->entry($key)['value'] ?? false);
	}

	public function incr(string $key): self|int
	{
		return $this->run('incr', function () use ($key) {
			$entry = $this->entry($key) ?? ['value' => '0', 'expires' => null];
			$entry['value'] = (string) ((int) $entry['value'] + 1);
			$this->data[$key] = $entry;
			return (int) $entry['value'];
		});
	}

	public function expire(string $key, int $timeout, ?string $mode = null): self|bool
	{
		return $this->run('expire', function () use ($key, $timeout, $mode) {
			$entry = $this->entry($key);
			if ($entry === null || ($mode === 'NX' && $entry['expires'] !== null)) {
				return false;
			}

			$this->data[$key]['expires'] = $this->now + $timeout;
			return true;
		});
	}

	/**
	 * Visits the keys in order, a cursor continues after the last key it returned, so deleting the returned keys
	 * between calls does not skip keys (like in Redis).
	 */
	public function scan(?int &$iterator, ?string $pattern = null, int $count = 0): array|false
	{
		if ($iterator === 0) {
			return false;
		}

		$after = $iterator === null ? null : $this->cursors[$iterator];
		$keys = array_values(array_filter($this->keys(), fn(string $key) => $after === null || strcmp($key, $after) > 0));
		$page = array_slice($keys, 0, $this->scan_page_size);

		$iterator = 0;
		if (count($keys) > count($page)) {
			$iterator = count($this->cursors) + 1;
			$this->cursors[$iterator] = end($page);
		}

		return array_values(array_filter($page, fn(string $key) => $pattern === null || fnmatch($pattern, $key)));
	}

	public function unlink(array|string $key, string ...$other_keys): self|int
	{
		return $this->run('unlink', function () use ($key, $other_keys) {
			$deleted = array_intersect([...(array) $key, ...$other_keys], $this->keys());
			foreach ($deleted as $deleted_key) {
				unset($this->data[$deleted_key]);
			}
			return count($deleted);
		});
	}

	public function multi(): self
	{
		$this->queue = [];
		return $this;
	}

	public function exec(): array|false
	{
		if ($this->queue === null) {
			return false;
		}

		$queue = $this->queue;
		$this->queue = null;
		$this->transactions[] = array_column($queue, 0);

		return array_map(fn(array $command) => $command[1](), $queue);
	}

	/**
	 * Returns the seconds until a key expires, -1 if it does not expire and -2 if it does not exist (like TTL).
	 */
	public function ttl(string $key): int
	{
		$entry = $this->entry($key);
		if ($entry === null) {
			return -2;
		}

		return $entry['expires'] === null ? -1 : $entry['expires'] - $this->now;
	}

	/**
	 * Returns the keys that have not expired, sorted.
	 */
	public function keys(): array
	{
		$keys = array_values(array_filter(array_keys($this->data), fn(string $key) => $this->entry($key) !== null));
		sort($keys);
		return $keys;
	}

	/**
	 * Runs a command, or queues it if a transaction is open (phpredis returns the client then, exec() the results).
	 */
	private function run(string $name, Closure $command): mixed
	{
		if ($this->queue === null) {
			return $command();
		}

		$this->queue[] = [$name, $command];
		return $this;
	}

	private function entry(string $key): ?array
	{
		$entry = $this->data[$key] ?? null;
		if ($entry !== null && $entry['expires'] !== null && $entry['expires'] <= $this->now) {
			unset($this->data[$key]);
			return null;
		}

		return $entry;
	}
}
