<?php

namespace minichan\plugins;

use minichan\core;
use minichan\plugins\r9k\R9kRepository;

require_once __ROOT__ . '/core/plugin.php';
require_once __ROOT__ . '/core/config_store.php';
require_once __ROOT__ . '/core/translator.php';
require_once __ROOT__ . '/common/exception.php';
require_once __ROOT__ . '/common/database/db_handle.php';
require_once __DIR__ . '/r9k_repository.php';

/**
 * ROBOT9000 (/r9k/): every post must have original text, text that has already been posted on the board is rejected.
 */
class R9kPlugin implements core\Plugin
{
	public function __construct(private ?R9kRepository $repository = null) {}

	public function init(core\App &$app): void {}

	public function register_routes(core\Router &$router): void {}

	public function register_hooks(core\App &$app): void
	{
		// the rule of the board, under the post form
		$app->add_hook('board.info', function (array $board) {
			if (self::enabled($board)) {
				echo '<li>' . __(cfg('plugin_r9k_mute_max') > 0 ? 'r9k.info_mute' : 'r9k.info') . '</li>';
			}
		});

		$app->add_hook('board.post.validate', function (array $board_cfg, array $fields, string $ip, bool $is_capcode) {
			if (self::enabled($board_cfg) && !$is_capcode) {
				$this->check($board_cfg['id'], $fields['message'], $ip, time(), cfg('plugin_r9k_mute_max'), cfg('plugin_r9k_mute_window'), self::lifetime($board_cfg));
			}
		});

		// NOTE: recorded once the post exists, a post rejected later (e.g. for its file) does not use up its text
		// NOTE: a capcode post (it has a role) is not recorded
		$app->add_hook('board.post.created', function (array $board_cfg, array $post, array $fields) {
			if (self::enabled($board_cfg) && ($post['role'] ?? null) === null) {
				try {
					$this->record($board_cfg['id'], $fields['message'], $post['timestamp'], self::lifetime($board_cfg));
				} catch (\PDOException $e) {
					error_log('r9k: record failed: ' . $e->getMessage());
				}
			}
		});
	}

	public function get_name(): string
	{
		return 'r9k';
	}

	public function get_dependencies(): array
	{
		return ['board'];
	}

	public static function enabled(array $board_cfg): bool
	{
		return ($board_cfg['plugin_r9k_enabled'] ?? false) === true;
	}

	public static function lifetime(array $board_cfg): int
	{
		return (int) ($board_cfg['plugin_r9k_lifetime'] ?? 0);
	}

	/**
	 * Returns the normalized form of a text, the part of it that makes a post original: formatting tags ([b], [/b], ...)
	 * and post references (>>1, >>>/b/1, >>>/b/) are removed, full-width letters and digits become ASCII and half-width
	 * katakana full-width, the text is lowercased, everything but letters and digits is removed and repeated characters
	 * are kept once. e.g. "[b]Hello,[/b] >>1 WORLD!!!" is "heloworld".
	 */
	public static function normalize(string $text): string
	{
		$text = mb_scrub($text, 'UTF-8');
		$text = preg_replace(['/\[\/?[a-z]{1,16}\]/i', '/>>>\/[a-z0-9]{1,10}\/[0-9]*|>>[0-9]+/'], '', $text);
		$text = mb_convert_kana($text, 'asKV', 'UTF-8');
		$text = mb_strtolower($text, 'UTF-8');
		$text = preg_replace('/[^\p{L}\p{N}]+/u', '', $text);
		return preg_replace('/(.)\1+/u', '$1', $text);
	}

	public static function hash(string $normalized): string
	{
		return hash('sha256', $normalized, true);
	}

	/**
	 * Returns the seconds of the nth mute of an IP address within the mute window: 2, 4, 8, ... seconds, at most $max.
	 */
	public static function mute_duration(int $n, int $max): int
	{
		return min($max, 1 << min(max($n, 1), 62));
	}

	/**
	 * Checks a post on an r9k board, rejects it if it's a repeat post or if its IP address is muted.
	 *
	 * @param int $mute_max maximum seconds of a mute, 0 = no mutes
	 * @param int $mute_window seconds a mute counts towards the next mute
	 * @param int $lifetime seconds a text is remembered on the board, 0 = forever
	 * @throws \AppException (403) if the post is rejected
	 */
	public function check(string $board_id, string $message, string $ip, int $now, int $mute_max, int $mute_window, int $lifetime = 0): void
	{
		if ($mute_max > 0) {
			$expires = $this->repository()->select_mute_expires($ip);
			if ($expires !== null && $expires > $now) {
				throw new \AppException('r9k', 'check', __('r9k.muted', ['seconds' => $expires - $now]), SC_FORBIDDEN);
			}
		}

		$text = self::normalize($message);
		if ($text === '') {
			throw new \AppException('r9k', 'check', __('r9k.no_text'), SC_FORBIDDEN);
		}

		if (!$this->repository()->exists($board_id, self::hash($text), $lifetime > 0 ? $now - $lifetime : null)) {
			return;
		}

		if ($mute_max === 0) {
			throw new \AppException('r9k', 'check', __('r9k.unoriginal'), SC_FORBIDDEN);
		}

		$seconds = $this->mute($ip, $now, $mute_max, $mute_window);
		throw new \AppException('r9k', 'check', __('r9k.unoriginal_muted', ['seconds' => $seconds]), SC_FORBIDDEN);
	}

	public function record(string $board_id, string $message, int $now, int $lifetime = 0): void
	{
		if ($lifetime > 0) {
			$this->repository()->delete_until($board_id, $now - $lifetime);
		}

		$text = self::normalize($message);
		if ($text !== '') {
			$this->repository()->upsert($board_id, self::hash($text), $now);
		}
	}

	private function mute(string $ip, int $now, int $mute_max, int $mute_window): int
	{
		$repository = $this->repository();
		$repository->delete_mutes_until($now - $mute_window, $now);

		$seconds = self::mute_duration($repository->count_mutes_after($ip, $now - $mute_window) + 1, $mute_max);
		$repository->insert_mute($ip, $now, $now + $seconds);

		return $seconds;
	}

	private function repository(): R9kRepository
	{
		return $this->repository ??= new R9kRepository(get_db_handle());
	}
}

return new R9kPlugin();
