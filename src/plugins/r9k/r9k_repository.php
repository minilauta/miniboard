<?php

namespace minichan\plugins\r9k;

final class R9kRepository
{
	/** SQLSTATE of an integrity constraint violation, e.g. a duplicate key */
	private const SQLSTATE_INTEGRITY = '23000';

	public function __construct(private \PDO $pdo) {}

	public static function ip(string $ip): string
	{
		$binary = @inet_pton($ip);
		return $binary !== false ? $binary : md5($ip, true); // NOTE: not an IP address, still 16 bytes
	}

	public function exists(string $board_id, string $hash, ?int $after = null): bool
	{
		$params = [
			'board_id' => $board_id,
			'hash' => $hash,
		];

		$sql = 'SELECT 1 FROM r9k WHERE board_id = :board_id AND hash = :hash';
		if ($after !== null) {
			$sql .= ' AND timestamp > :after';
			$params['after'] = $after;
		}

		$sth = $this->pdo->prepare($sql);
		$sth->execute($params);
		return $sth->fetchColumn() !== false;
	}

	public function upsert(string $board_id, string $hash, int $timestamp): bool
	{
		$params = [
			'board_id' => $board_id,
			'hash' => $hash,
			'timestamp' => $timestamp,
		];

		try {
			$this->pdo->prepare('INSERT INTO r9k (board_id, hash, timestamp) VALUES (:board_id, :hash, :timestamp)')->execute($params);
			return true;
		} catch (\PDOException $e) {
			if ($e->getCode() !== self::SQLSTATE_INTEGRITY) {
				throw $e;
			}
		}

		$this->pdo->prepare('UPDATE r9k SET timestamp = :timestamp WHERE board_id = :board_id AND hash = :hash')->execute($params);
		return false;
	}

	public function delete_until(string $board_id, int $until): int
	{
		$sth = $this->pdo->prepare('DELETE FROM r9k WHERE board_id = :board_id AND timestamp <= :until');
		$sth->execute([
			'board_id' => $board_id,
			'until' => $until,
		]);
		return $sth->rowCount();
	}

	public function select_mute_expires(string $ip): ?int
	{
		$sth = $this->pdo->prepare('SELECT MAX(expires) FROM r9k_mutes WHERE ip = :ip');
		$sth->execute(['ip' => self::ip($ip)]);
		$expires = $sth->fetchColumn();
		return $expires !== false && $expires !== null ? (int) $expires : null;
	}

	public function count_mutes_after(string $ip, int $after): int
	{
		$sth = $this->pdo->prepare('SELECT COUNT(*) FROM r9k_mutes WHERE ip = :ip AND timestamp > :after');
		$sth->execute([
			'ip' => self::ip($ip),
			'after' => $after,
		]);
		return (int) $sth->fetchColumn();
	}

	public function insert_mute(string $ip, int $timestamp, int $expires): void
	{
		$sth = $this->pdo->prepare('INSERT INTO r9k_mutes (ip, timestamp, expires) VALUES (:ip, :timestamp, :expires)');
		$sth->execute([
			'ip' => self::ip($ip),
			'timestamp' => $timestamp,
			'expires' => $expires,
		]);
	}

	public function delete_mutes_until(int $until, int $now): int
	{
		$sth = $this->pdo->prepare('DELETE FROM r9k_mutes WHERE timestamp <= :until AND expires <= :now');
		$sth->execute([
			'until' => $until,
			'now' => $now,
		]);
		return $sth->rowCount();
	}
}
