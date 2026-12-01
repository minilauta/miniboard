<?php

namespace minichan\plugins\search;

require_once __DIR__ . '/search_query.php';

final class SearchRepository
{
	public const ER_STATEMENT_TIMEOUT = 1969;

	public function __construct(private \PDO $pdo, private float $timeout = 3.0) {}

	public function select_ids(SearchQuery $query, array $board_ids, ?int $user_role, int $limit): array
	{
		if ($query->is_empty() || count($board_ids) === 0) {
			return [];
		}

		[$where, $params] = self::build_where($query->terms, $board_ids, $user_role);
		$params['limit'] = $limit;
		$timeout = sprintf('%.3F', $this->timeout);
		$sth = $this->pdo->prepare("
			SET STATEMENT max_statement_time = {$timeout} FOR
			SELECT p.id
			FROM posts AS p
			WHERE {$where}
			ORDER BY p.timestamp DESC, p.id DESC
			LIMIT :limit
		");
		self::bind($sth, $params);
		$sth->execute();

		return array_map('intval', $sth->fetchAll(\PDO::FETCH_COLUMN));
	}

	public function select_posts(array $ids, array $board_ids, ?int $user_role): array
	{
		if (count($ids) === 0 || count($board_ids) === 0) {
			return [];
		}

		[$where, $params] = self::build_where([], $board_ids, $user_role);
		$id_in = [];
		foreach (array_values($ids) as $i => $id) {
			$id_in[] = ":id{$i}";
			$params["id{$i}"] = (int) $id;
		}

		$sth = $this->pdo->prepare('
			SELECT
				p.*,
				t.subject AS thread_subject
			FROM posts AS p
			LEFT JOIN posts AS t ON t.board_id = p.board_id AND t.post_id = p.parent_id
			WHERE p.id IN (' . implode(', ', $id_in) . ") AND {$where}
		");
		self::bind($sth, $params);
		$sth->execute();

		$posts = [];
		foreach ($sth->fetchAll(\PDO::FETCH_ASSOC) as $post) {
			$posts[(int) $post['id']] = $post;
		}

		$result = [];
		foreach ($ids as $id) {
			if (isset($posts[$id])) {
				$result[] = $posts[$id];
			}
		}

		return $result;
	}

	public static function build_where(array $terms, array $board_ids, ?int $user_role): array
	{
		$params = [];

		$board_in = [];
		foreach (array_values($board_ids) as $i => $board_id) {
			$board_in[] = ":b{$i}";
			$params["b{$i}"] = $board_id;
		}
		$where = ['p.board_id IN (' . implode(', ', $board_in) . ')'];

		$where[] = '(p.req_role IS NULL OR (:role_1 IS NOT NULL AND :role_2 <= p.req_role))';
		$params['role_1'] = $user_role;
		$params['role_2'] = $user_role;

		foreach (array_values($terms) as $i => $term) {
			$where[] = "(p.subject LIKE :t{$i}s ESCAPE '!' OR p.message LIKE :t{$i}m ESCAPE '!')";
			$params["t{$i}s"] = self::like(htmlspecialchars($term, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8'));
			$params["t{$i}m"] = self::like($term);
		}

		return [implode(' AND ', $where), $params];
	}

	public static function like(string $term): string
	{
		return '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
	}

	private static function bind(\PDOStatement $sth, array $params): void
	{
		foreach ($params as $name => $value) {
			$type = match (true) {
				$value === null => \PDO::PARAM_NULL,
				is_int($value) => \PDO::PARAM_INT,
				default => \PDO::PARAM_STR,
			};
			$sth->bindValue($name, $value, $type);
		}
	}
}
