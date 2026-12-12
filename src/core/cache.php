<?php

namespace minichan\core;

define('CACHE_FILE_FLUSH_INTERVAL', 3);

interface Cache
{
	public function set(string $key, mixed $val, int $ttl): void;
	public function get(string $key): mixed;
	public function flush(): void;
}

interface Counter
{
	public function increment(string $key, int $ttl): int;
}

class FileCache implements Cache
{
	private string $filename;
	private array $data;

	public function __construct(string $id)
	{
		$this->filename = sys_get_temp_dir() . '/minichan.FileCache[' . $id . '].tmp';

		if (file_exists($this->filename)) {
			$this->load_from_disk();

			if (time() - $this->data['time'] > CACHE_FILE_FLUSH_INTERVAL) {
				$this->flush();
			}
		} else {
			$this->flush();
		}
	}

	public function __destruct()
	{
		$this->save_to_disk();
	}

	public function set(string $key, mixed $val, int $ttl): void
	{
		$this->data['cache'][$key] = [
			'time' => time(),
			'ttl' => $ttl,
			'val' => $val,
		];
	}

	public function get(string $key): mixed
	{
		if (!isset($this->data['cache'][$key])) {
			return null;
		}

		$entry = &$this->data['cache'][$key];
		if (time() - $entry['time'] <= $entry['ttl']) {
			return $entry['val'];
		} else {
			unset($this->data['cache'][$key]);
		}

		return null;
	}

	public function flush(): void
	{
		$this->data = [
			'time' => time(),
			'cache' => [],
		];
	}

	private function load_from_disk(): void
	{
		$this->data = json_decode(file_get_contents($this->filename), true) ?? [
			'time' => time(),
			'cache' => [],
		];
	}

	private function save_to_disk(): bool
	{
		return file_put_contents($this->filename, json_encode($this->data), LOCK_EX) !== false;
	}
}

class ApcuCache implements Cache
{
	private string $prefix;

	public function __construct(string $id)
	{
		if (!self::is_available()) {
			throw new \RuntimeException('ApcuCache: APCu extension is not loaded or not enabled');
		}

		$this->prefix = 'minichan.ApcuCache[' . $id . '].';
	}

	public static function is_available(): bool
	{
		return function_exists('apcu_enabled') && apcu_enabled();
	}

	public function set(string $key, mixed $val, int $ttl): void
	{
		// APCu treats a TTL of 0 as "never expires", clamp it so a TTL is always an upper bound
		apcu_store($this->prefix . $key, $val, max(1, $ttl));
	}

	public function get(string $key): mixed
	{
		$val = apcu_fetch($this->prefix . $key, $success);

		return $success ? $val : null;
	}

	public function flush(): void
	{
		apcu_delete(new \APCUIterator('/^' . preg_quote($this->prefix, '/') . '/', APC_ITER_KEY));
	}
}

/**
 * NOTE: requires Redis 7.0+ (EXPIRE NX)
 */
class RedisCache implements Cache, Counter
{
	private const SCAN_COUNT = 1000;

	private string $prefix;

	public function __construct(string $id, private object $redis)
	{
		$this->prefix = 'minichan.RedisCache[' . $id . '].';
	}

	public static function connect(string $id, string $host, ?string $pass = null, int $port = 6379, float $timeout = 1.0): self
	{
		$redis = new \Redis();
		if (!$redis->pconnect($host, $port, $timeout)) {
			throw new \RuntimeException("RedisCache: failed to connect to {$host}:{$port}");
		}

		if ($pass !== null && !$redis->auth($pass)) {
			throw new \RuntimeException("RedisCache: failed to authenticate to {$host}:{$port}");
		}

		return new self($id, $redis);
	}

	public function set(string $key, mixed $val, int $ttl): void
	{
		$json = json_encode($val, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
		$this->redis->set($this->prefix . $key, $json, ['EX' => max(1, $ttl)]);
	}

	public function get(string $key): mixed
	{
		$json = $this->redis->get($this->prefix . $key);

		return is_string($json) ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
	}

	public function flush(): void
	{
		// NOTE: the sessions are in the same database, delete only the keys of this cache
		$pattern = addcslashes($this->prefix, '\\*?[]') . '*';
		$iterator = null;
		do {
			$keys = $this->redis->scan($iterator, $pattern, self::SCAN_COUNT);
			if (is_array($keys) && count($keys) > 0) {
				$this->redis->unlink($keys);
			}
		} while ($iterator > 0);
	}

	public function increment(string $key, int $ttl): int
	{
		$key = $this->prefix . $key;
		$result = $this->redis->multi()
			->incr($key)
			->expire($key, max(1, $ttl), 'NX')
			->exec();

		if (!is_array($result) || !is_int($result[0] ?? null)) {
			throw new \RuntimeException('RedisCache: failed to increment a counter');
		}

		return $result[0];
	}
}
