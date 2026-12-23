<?php

namespace minichan\plugins;

use minichan\core;
use minichan\plugins\sodane\SodaneRepository;

require_once __ROOT__ . '/core/plugin.php';
require_once __ROOT__ . '/common/config.php';
require_once __ROOT__ . '/common/exception.php';
require_once __ROOT__ . '/common/database.php';
require_once __ROOT__ . '/common/funcs_common.php';
require_once __ROOT__ . '/common/version.php';
require_once __ROOT__ . '/modules/board/funcs_board.php';
require_once __DIR__ . '/sodane_repository.php';

/**
 * そうだね ("sodane", "that's right") votes, like on Futaba Channel: every post has a button that anyone can press once
 * per post, it shows "+" and then the number of votes ("Agree x3").
 *
 * - POST /:board_id/:post_id/sodane votes on a post, returns the vote count of the post as JSON
 * - adds the 'sodane' catalog sort order (most voted threads first)
 */
class SodanePlugin implements core\Plugin
{
	/**
	 * Vote counts of the posts of the threads rendered so far, keyed by "<board ID>/<thread ID>" and post ID.
	 * @var array<string, array<int, int>>
	 */
	private array $counts = [];

	private ?SodaneRepository $repository = null;

	public function init(core\App &$app): void
	{
		funcs_board_register_catalog_sort('sodane', 'catalog.sort.sodane', SodaneRepository::ORDER_BY);
	}

	public function register_routes(core\Router &$router): void
	{
		$router->add_route(HTTP_POST, '/:board_id/:post_id/sodane', function ($vars) {
			header('Content-Type:application/json');

			try {
				$count = $this->vote($vars);
				echo json_encode(['count' => $count, 'label' => self::label($count)]);
			} catch (\AppException $ex) {
				http_response_code($ex->getCode());
				echo json_encode(['error_message' => $ex->getMessage()]);
			} catch (\Exception $ex) {
				error_log('sodane: vote failed: ' . $ex->getMessage());
				http_response_code(SC_INTERNAL_ERROR);
				echo json_encode(['error_message' => 'sodane: vote failed']);
			}
		});
	}

	public function register_hooks(core\App &$app): void
	{
		$mb_version = MB_VERSION;
		$app->add_hook('common.scripts', function () use ($mb_version) {
			echo "<script src='/dist/plugins/sodane/index.js?mb_version={$mb_version}'></script>";
		});

		// the button of a post, next to its post number
		$app->add_hook('board.post.info', function (array $post) {
			echo self::button($post['board_id'], (int) $post['post_id'], $this->count($post));
		});
	}

	public function get_name(): string
	{
		return 'sodane';
	}

	public function get_dependencies(): array
	{
		return ['board'];
	}

	/**
	 * Returns the label of the button of a post with $count votes.
	 */
	public static function label(int $count): string
	{
		return $count > 0 ? __('sodane.count', ['count' => $count]) : '+';
	}

	/**
	 * Returns the button of a post.
	 *
	 * NOTE: in a span.post-id like the post number, so the styles render it like the post number links ("No.")
	 */
	private static function button(string $board_id, int $post_id, int $count): string
	{
		$title = htmlspecialchars(__('sodane.title'), ENT_QUOTES, 'UTF-8');
		$label = htmlspecialchars(self::label($count), ENT_QUOTES, 'UTF-8');
		$board_id = htmlspecialchars($board_id, ENT_QUOTES, 'UTF-8');

		return "<span class='post-id post-sodane'><a href='#' class='sodane' data-board_id='{$board_id}' data-id='{$post_id}' title='{$title}'>{$label}</a></span>";
	}

	private function repository(): SodaneRepository
	{
		return $this->repository ??= new SodaneRepository(get_db_handle());
	}

	/**
	 * Returns the vote count of a post, the counts are read once per thread.
	 */
	private function count(array $post): int
	{
		$thread_id = (int) ($post['parent_id'] ?? $post['post_id']);
		$key = "{$post['board_id']}/{$thread_id}";
		if (!isset($this->counts[$key])) {
			$this->counts[$key] = $this->repository()->count_thread_votes($post['board_id'], $thread_id);
		}

		return $this->counts[$key][(int) $post['post_id']] ?? 0;
	}

	/**
	 * Votes on a post, returns the vote count of the post. Voting again on the same post does nothing.
	 */
	private function vote(array $vars): int
	{
		// validate CSRF token
		funcs_common_validate_csrf($_POST);

		// get board config
		$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

		// check board access
		if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
			throw new \AppException('sodane', 'vote', 'access denied', SC_UNAUTHORIZED);
		}

		// get post
		$post = ctype_digit($vars['post_id']) ? select_post($board_cfg['id'], (int) $vars['post_id']) : null;
		if ($post == null) {
			throw new \AppException('sodane', 'vote', "post with ID /{$board_cfg['id']}/{$vars['post_id']} not found", SC_NOT_FOUND);
		}

		// banned IP addresses cannot vote
		$ip = funcs_common_get_client_remote_address(cfg('cloudflare'), $_SERVER);
		if (!funcs_common_is_logged_in() && select_ban($ip)) {
			throw new \AppException('sodane', 'vote', 'this ip address has been banned', SC_FORBIDDEN);
		}

		$voter = SodaneRepository::voter($ip, $post['board_id'], $post['post_id'], $post['salt']);
		$this->repository()->insert_vote($post['board_id'], $post['post_id'], $voter, time());

		return $this->repository()->count_votes($post['board_id'], $post['post_id']);
	}
}

return new SodanePlugin();
