<?php

use PHPUnit\Framework\TestCase;
use minichan\core\ConfigSchema;
use minichan\core\ConfigStore;
use minichan\core\HtmlRenderer;
use minichan\core\Translator;

require_once __ROOT__ . '/common/version.php';
require_once __ROOT__ . '/common/funcs_common.php';
require_once __ROOT__ . '/core/config_store.php';
require_once __ROOT__ . '/core/renderer.php';
require_once __ROOT__ . '/core/translator.php';
require_once __ROOT__ . '/modules/board/funcs_board.php';

/**
 * Catalog sort orders, the post notices (deletion time, bump limit) and the thread retention of the board info.
 */
class BoardThreadsTest extends TestCase
{
	private const NOTICES = __ROOT__ . '/modules/board/templates/components/post_notices.phtml';
	private const BOARD_INFO = __ROOT__ . '/modules/board/templates/components/board_info.phtml';
	private const POST_FILE = __ROOT__ . '/modules/board/templates/components/post_file.phtml';

	private mixed $translator = null;

	protected function setUp(): void
	{
		unset($_COOKIE['miniboard/lang']);
		$this->translator = $GLOBALS['translator'] ?? null;
		$GLOBALS['translator'] = new Translator(__ROOT__ . '/lang', 'en');
	}

	protected function tearDown(): void
	{
		$GLOBALS['translator'] = $this->translator;
		ConfigStore::set_instance(null);
	}

	/**
	 * Sets the config of the request with one board 'b', returns the config of the board.
	 */
	private function board(array $keys = []): array
	{
		$keys += ['name' => 'Board', 'desc' => '', 'type' => 'normal', 'position' => 0];

		$rows = [];
		foreach ($keys as $key => $value) {
			$type = ConfigSchema::get($key)->type;
			$rows[] = ['board_id' => 'b', 'key' => $key, 'type' => $type->value, 'value' => $type->encode($value)];
		}

		$store = new ConfigStore($rows);
		$this->assertSame([], $store->errors());
		ConfigStore::set_instance($store);
		return $store->board('b');
	}

	private function render(string $template, array $vars): string
	{
		return (new HtmlRenderer(['app' => null]))->render($template, $vars);
	}

	private function thread(array $values = []): array
	{
		return ['board_id' => 'b', 'post_id' => 1, 'parent_id' => null, 'expires' => null, ...$values];
	}

	public function test_catalog_sort_key_defaults_to_bump_order(): void
	{
		$this->assertSame('bump', funcs_board_catalog_sort_key(null));
		$this->assertSame('bump', funcs_board_catalog_sort_key('nonexistent'));
		$this->assertSame('bump', funcs_board_catalog_sort_key(['new']));
		$this->assertSame('new', funcs_board_catalog_sort_key('new'));
		$this->assertSame(['bump', 'new', 'old', 'many', 'few', 'speed'], array_slice(array_keys(funcs_board_catalog_sorts()), 0, 6));
	}

	public function test_catalog_sort_can_be_registered_once(): void
	{
		funcs_board_register_catalog_sort('test_registered', 'catalog.sort.test', 't.post_id ASC');

		$this->assertSame('test_registered', funcs_board_catalog_sort_key('test_registered'));
		$this->assertSame(
			['label' => 'catalog.sort.test', 'order_by' => 't.post_id ASC', 'stickied_first' => false],
			funcs_board_catalog_sorts()['test_registered']
		);

		$this->expectException(InvalidArgumentException::class);
		funcs_board_register_catalog_sort('test_registered', 'catalog.sort.test', 't.post_id DESC');
	}

	public function test_catalog_sort_key_must_be_valid(): void
	{
		$this->expectException(InvalidArgumentException::class);
		funcs_board_register_catalog_sort('Not Valid', 'catalog.sort.test', 't.post_id ASC');
	}

	public function test_built_in_catalog_sort_cannot_be_replaced(): void
	{
		$this->expectException(InvalidArgumentException::class);
		funcs_board_register_catalog_sort('bump', 'catalog.sort.test', 't.post_id ASC');
	}

	public function test_duration_is_formatted_in_the_largest_even_unit(): void
	{
		$this->assertSame('24 h', funcs_board_format_duration(86400));
		$this->assertSame('2 days', funcs_board_format_duration(2 * 86400));
		$this->assertSame('36 h', funcs_board_format_duration(36 * 3600));
		$this->assertSame('1 h', funcs_board_format_duration(3600));
		$this->assertSame('90 min', funcs_board_format_duration(5400));
		$this->assertSame('1 min', funcs_board_format_duration(60));
		$this->assertSame('90 s', funcs_board_format_duration(90));
		$this->assertSame('5 s', funcs_board_format_duration(5));
	}

	public function test_no_notices_by_default(): void
	{
		$board = $this->board();

		$html = $this->render(self::NOTICES, ['board' => $board, 'post' => $this->thread(['replies_n' => 3])]);

		$this->assertStringNotContainsString('post-notice', $html);
	}

	public function test_thread_marked_for_deletion_shows_its_deletion_time(): void
	{
		$board = $this->board();
		$expires = time() + 3600;

		$html = $this->render(self::NOTICES, ['board' => $board, 'post' => $this->thread(['expires' => $expires])]);

		$this->assertStringContainsString('post-notice-expires', $html);
		$this->assertStringContainsString("data-expires=\"{$expires}\"", $html);
		$this->assertStringContainsString('will be deleted around ' . date(cfg('dateformat'), $expires), $html);
	}

	public function test_expired_thread_shows_that_it_expired(): void
	{
		$board = $this->board();

		$html = $this->render(self::NOTICES, ['board' => $board, 'post' => $this->thread(['expires' => time() - 1])]);

		$this->assertStringContainsString('This thread has expired', $html);
		$this->assertStringNotContainsString('will be deleted around', $html);
	}

	public function test_thread_at_the_bump_limit_shows_the_bump_limit(): void
	{
		$board = $this->board(['max_replies' => 10]);

		$below = $this->render(self::NOTICES, ['board' => $board, 'post' => $this->thread(['replies_n' => 9])]);
		$at = $this->render(self::NOTICES, ['board' => $board, 'post' => $this->thread(['replies_n' => 10])]);

		$this->assertStringNotContainsString('post-notice-bump-limit', $below);
		$this->assertStringContainsString('post-notice-bump-limit', $at);
		$this->assertStringContainsString('bump limit of 10 replies', $at);
	}

	public function test_bump_limit_is_read_from_the_board_of_the_thread(): void
	{
		// e.g. in /manage/ or on a main-type board, $board is not the board of the thread
		$this->board(['max_replies' => 10]);

		$html = $this->render(self::NOTICES, ['board' => null, 'post' => $this->thread(['replies_n' => 10])]);

		$this->assertStringContainsString('bump limit of 10 replies', $html);
	}

	public function test_no_bump_limit_notice_without_a_bump_limit(): void
	{
		$board = $this->board(['max_replies' => 0]);

		$html = $this->render(self::NOTICES, ['board' => $board, 'post' => $this->thread(['replies_n' => 5])]);

		$this->assertStringNotContainsString('post-notice-bump-limit', $html);
	}

	public function test_board_info_shows_the_thread_retention(): void
	{
		$board = $this->board(['max_threads' => 100, 'expire_after' => 86400, 'max_replies' => 250]);

		$html = $this->render(self::BOARD_INFO, ['board' => $board]);

		$this->assertStringContainsString('This board keeps 100 threads, older threads are marked for deletion and deleted after 24 h.', $html);
		$this->assertStringContainsString('Threads are no longer bumped after 250 replies.', $html);
		$this->assertStringContainsString('form-post-info-exts', $html);
	}

	public function test_board_info_without_a_deletion_delay(): void
	{
		$board = $this->board(['max_threads' => 100, 'expire_after' => 0]);

		$html = $this->render(self::BOARD_INFO, ['board' => $board]);

		$this->assertStringContainsString('This board keeps 100 threads, older threads are deleted.', $html);
		$this->assertStringNotContainsString('marked for deletion', $html);
	}

	public function test_board_info_without_a_thread_limit(): void
	{
		$board = $this->board(['max_threads' => 0]);

		$html = $this->render(self::BOARD_INFO, ['board' => $board]);

		$this->assertStringNotContainsString('This board keeps', $html);
	}

	public function test_board_info_of_a_text_board_has_no_file_info(): void
	{
		$board = $this->board(['text' => true, 'max_threads' => 100]);

		$html = $this->render(self::BOARD_INFO, ['board' => $board]);

		$this->assertStringNotContainsString('form-post-info-exts', $html);
		$this->assertStringContainsString('This board keeps 100 threads', $html);
	}

	public function test_file_info_has_the_original_file_name_for_quoting(): void
	{
		$this->board();
		$original = "it's <a> & \"b\".png";
		$post = [
			'board_id' => 'b', 'post_id' => 1, 'embed' => 0, 'file_mime' => 'image/png', 'file_meta' => null, 'audio_album' => null,
			'file_rendered' => '/src/1.png', 'thumb' => '/src/thumb_1.png.png', 'thumb_width' => 10, 'thumb_height' => 10,
			'file_size_formatted' => '1.00KB', 'image_width' => 10, 'image_height' => 10,
			// stored escaped, see funcs_board_create_post()
			'file_original' => funcs_common_clean_field($original),
		];

		$html = $this->render(self::POST_FILE, ['context' => 'normal', 'post' => $post]);

		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);
		$info = (new DOMXPath($dom))->query("//div[contains(@class, 'file-info')]")->item(0);
		$this->assertNotNull($info);
		$this->assertSame($original, $info->getAttribute('data-file_original'));
	}

	public function test_file_of_a_reply_can_always_be_deleted(): void
	{
		$reply = ['board_id' => 'b', 'post_id' => 2, 'parent_id' => 1];

		$this->assertTrue(funcs_board_can_delete_file_only($this->board(['nofileok' => false]), $reply));
		$this->assertTrue(funcs_board_can_delete_file_only($this->board(['nofileok' => true]), $reply));
	}

	public function test_file_of_a_thread_can_only_be_deleted_if_threads_do_not_require_a_file(): void
	{
		$thread = $this->thread();

		$this->assertFalse(funcs_board_can_delete_file_only($this->board(['nofileok' => false]), $thread));
		$this->assertTrue(funcs_board_can_delete_file_only($this->board(['nofileok' => true]), $thread));
	}
}
