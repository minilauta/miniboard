<?php

namespace minichan\plugins;

use minichan\core;
use minichan\plugins\search\SearchQuery;
use minichan\plugins\search\SearchRepository;

require_once __ROOT__ . '/core/plugin.php';
require_once __ROOT__ . '/core/renderer.php';
require_once __ROOT__ . '/core/cache.php';
require_once __ROOT__ . '/core/db_connection.php';
require_once __ROOT__ . '/core/config_store.php';
require_once __ROOT__ . '/common/config.php';
require_once __ROOT__ . '/common/exception.php';
require_once __ROOT__ . '/common/funcs_common.php';
require_once __ROOT__ . '/common/version.php';
require_once __ROOT__ . '/modules/board/funcs_board.php';
require_once __DIR__ . '/search_query.php';
require_once __DIR__ . '/search_repository.php';

/**
 * Site-wide search of the posts of the boards: GET /search/?q=<terms>&board=<board ID, optional>&page=<page>
 */
class SearchPlugin implements core\Plugin
{
	private const CACHE_ID = 'search';
	private const CACHE_TTL = 60;
	private const STATEMENT_TIMEOUT = 3.0;

	private core\HtmlRenderer $renderer;

	public function __construct()
	{
		$this->renderer = new core\HtmlRenderer();
	}

	public function init(core\App &$app): void
	{
		$this->renderer->set_var('app', $app);
	}

	public function register_routes(core\Router &$router): void
	{
		$router->add_route(HTTP_GET, '/search', function () {
			$query_params = funcs_common_parse_query_str($_SERVER);
			$user_role = funcs_common_get_role();
			$boards = self::searchable_boards($user_role);

			// NOTE: the board ID is not part of the message, it is user input
			$board_id = is_string($query_params['board'] ?? null) ? $query_params['board'] : '';
			if ($board_id !== '' && !isset($boards[$board_id])) {
				throw new \AppException('search', 'route', 'board cannot be found', SC_NOT_FOUND);
			}

			$query = SearchQuery::parse($query_params['q'] ?? null);
			$page = funcs_common_parse_input_int($query_params, 'page', 0, 0, 1000);

			$result = self::result();
			if (!$query->is_empty()) {
				$result = $this->search($query, $board_id !== '' ? [$board_id] : array_keys($boards), $user_role, $page);
			} else if ($query->text !== '') {
				$result['notice'] = __('search.too_short', ['min' => SearchQuery::MIN_TERM_LEN]);
			}

			http_response_code($result['status']);
			echo $this->renderer->render(__DIR__ . '/templates/search.phtml', [
				'query' => $query,
				'boards' => $boards,
				'board_id' => $board_id,
				'page' => $page,
				'result' => $result,
			]);
		});
	}

	public function register_hooks(core\App &$app): void
	{
		$app->add_hook('board.menubar.desktop', function () {
			echo '[<a id="boardmenu-desktop-search" href="/search/">' . __('nav.search') . '</a>]';
		});
		$app->add_hook('board.menubar.mobile', function () {
			echo '<a id="boardmenu-mobile-search" href="/search/"><span class="icon" style="background-image:url(/icons/magnifying-glass.svg);--icon:url(/icons/magnifying-glass.svg)"></span></a>';
		});
	}

	public function get_name(): string
	{
		return 'search';
	}

	public function get_dependencies(): array
	{
		return ['board'];
	}

	private static function searchable_boards(?int $user_role): array
	{
		return array_filter(
			funcs_common_get_boards(),
			fn(array $board) => $board['type'] !== 'main' && funcs_board_check_access($board, $user_role),
		);
	}

	private static function result(array $values = []): array
	{
		return [
			'searched' => false,
			'posts' => [],
			'count' => 0,
			'capped' => false,
			'page_n' => 0,
			'notice' => null,
			'status' => SC_OK,
			...$values,
		];
	}

	private function search(SearchQuery $query, array $board_ids, ?int $user_role, int $page): array
	{
		$per_page = cfg('plugin_search_results_per_page');
		$max_results = cfg('plugin_search_max_results');

		$cache = core\ApcuCache::is_available()
			? new core\ApcuCache(self::CACHE_ID)
			: new core\FileCache(self::CACHE_ID);
		$connection = new core\DbConnection(MB_DB_HOST, MB_DB_NAME, MB_DB_USER, MB_DB_PASS);
		$repository = new SearchRepository($connection->get_pdo(), self::STATEMENT_TIMEOUT);

		$ids_key = 'ids.' . sha1(json_encode([$query->terms, $board_ids, $user_role, $max_results]));
		$ids = $cache->get($ids_key);
		if ($ids === null) {
			$wait = $this->throttle($cache);
			if ($wait > 0) {
				return self::result(['notice' => __('search.throttled', ['seconds' => $wait]), 'status' => SC_TOO_MANY_REQUESTS]);
			}

			try {
				$connection->transaction(function () use ($repository, $query, $board_ids, $user_role, $max_results, &$ids) {
					$ids = $repository->select_ids($query, $board_ids, $user_role, $max_results + 1);
				});
			} catch (\PDOException $e) {
				if (($e->errorInfo[1] ?? null) !== SearchRepository::ER_STATEMENT_TIMEOUT) {
					throw $e;
				}

				return self::result(['notice' => __('search.timeout'), 'status' => SC_SERVICE_UNAVAILABLE]);
			}

			$cache->set($ids_key, $ids, self::CACHE_TTL);
		}

		$capped = count($ids) > $max_results;
		$ids = array_slice($ids, 0, $max_results);

		$posts = [];
		$page_ids = array_slice($ids, $page * $per_page, $per_page);
		if (count($page_ids) > 0) {
			$connection->transaction(function () use ($repository, $page_ids, $board_ids, $user_role, &$posts) {
				$posts = $repository->select_posts($page_ids, $board_ids, $user_role);
			});
		}

		foreach ($posts as &$post) {
			$post['truncated'] = $post['message_truncated'] !== null;
			$post['message_rendered'] = $post['message_truncated'] ?? $post['message_rendered'];
		}
		unset($post);

		return self::result([
			'searched' => true,
			'posts' => $posts,
			'count' => count($ids),
			'capped' => $capped,
			'page_n' => (int) ceil(count($ids) / $per_page),
		]);
	}

	private function throttle(core\Cache $cache): int
	{
		$delay = cfg('plugin_search_delay');
		if ($delay === 0) {
			return 0;
		}

		$key = 'throttle.' . sha1(funcs_common_get_client_remote_address(cfg('cloudflare'), $_SERVER));
		$searched_at = $cache->get($key);
		if ($searched_at !== null) {
			return max(1, $delay - (time() - $searched_at));
		}

		$cache->set($key, time(), $delay);
		return 0;
	}
}

return new SearchPlugin();
