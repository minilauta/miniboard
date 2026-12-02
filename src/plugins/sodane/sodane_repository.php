<?php

namespace minichan\plugins\sodane;

/**
 * Votes of the sodane plugin, one row per voter and post in the `sodane` table. The rows of a post are deleted with it
 * (foreign key).
 */
final class SodaneRepository
{
	/** ORDER BY of the 'sodane' catalog sort order: the votes of the thread (its first post), see select_catalog_threads() */
	public const ORDER_BY = '(SELECT COUNT(*) FROM sodane AS s WHERE s.board_id = t.board_id AND s.post_id = t.post_id) DESC';

	public function __construct(private \PDO $pdo) {}

	/**
	 * Returns the voter of a post: a keyed hash of the IP address of the voter, binary(32).
	 *
	 * NOTE: the key contains the post and the (secret) salt of its thread, so the votes of an IP address cannot be linked
	 * between posts and its IP address cannot be brute forced without the database.
	 */
	public static function voter(string $ip, string $board_id, int $post_id, ?string $salt): string
	{
		return hash_hmac('sha256', $ip, "{$board_id}/{$post_id}/" . ($salt ?? ''), true);
	}

	/**
	 * Adds a vote to a post, returns false if the voter had already voted on it (or the post does not exist).
	 */
	public function insert_vote(string $board_id, int $post_id, string $voter, int $timestamp): bool
	{
		$sth = $this->pdo->prepare('
			INSERT IGNORE INTO sodane (board_id, post_id, voter, timestamp)
			VALUES (:board_id, :post_id, :voter, :timestamp)
		');
		$sth->execute([
			'board_id' => $board_id,
			'post_id' => $post_id,
			'voter' => $voter,
			'timestamp' => $timestamp,
		]);
		return $sth->rowCount() > 0;
	}

	/**
	 * Returns the number of votes of a post.
	 */
	public function count_votes(string $board_id, int $post_id): int
	{
		$sth = $this->pdo->prepare('SELECT COUNT(*) FROM sodane WHERE board_id = :board_id AND post_id = :post_id');
		$sth->execute([
			'board_id' => $board_id,
			'post_id' => $post_id,
		]);
		return (int) $sth->fetchColumn();
	}

	/**
	 * Returns the number of votes of the posts of a thread (the thread and its replies) that have votes, keyed by post ID.
	 *
	 * @return array<int, int>
	 */
	public function count_thread_votes(string $board_id, int $thread_id): array
	{
		$sth = $this->pdo->prepare('
			SELECT s.post_id, COUNT(*) AS votes
			FROM sodane AS s
			INNER JOIN posts AS p ON p.board_id = s.board_id AND p.post_id = s.post_id
			WHERE s.board_id = :board_id AND (p.post_id = :thread_id_1 OR p.parent_id = :thread_id_2)
			GROUP BY s.post_id
		');
		$sth->execute([
			'board_id' => $board_id,
			'thread_id_1' => $thread_id,
			'thread_id_2' => $thread_id,
		]);

		$counts = [];
		foreach ($sth->fetchAll(\PDO::FETCH_ASSOC) as $row) {
			$counts[(int) $row['post_id']] = (int) $row['votes'];
		}
		return $counts;
	}
}
