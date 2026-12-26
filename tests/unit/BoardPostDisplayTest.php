<?php

use PHPUnit\Framework\TestCase;
use minichan\core\ConfigSchema;
use minichan\core\ConfigStore;
use minichan\core\Translator;

require_once __ROOT__ . '/common/version.php';
require_once __ROOT__ . '/common/funcs_common.php';
require_once __ROOT__ . '/core/config_store.php';
require_once __ROOT__ . '/core/translator.php';
require_once __ROOT__ . '/modules/board/funcs_board.php';

/**
 * The default name, subject and message of boards (stored in new posts).
 */
class BoardPostDisplayTest extends TestCase
{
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
	 * Sets the config of the request, board ID => keys, returns the config of the boards.
	 */
	private function boards(array $boards): array
	{
		$rows = [];
		foreach ($boards as $board_id => $keys) {
			$keys += ['name' => 'Board', 'desc' => '', 'type' => 'normal', 'position' => 0];
			foreach ($keys as $key => $value) {
				$type = ConfigSchema::get($key)->type;
				$rows[] = ['board_id' => $board_id, 'key' => $key, 'type' => $type->value, 'value' => $type->encode($value)];
			}
		}

		$store = new ConfigStore($rows);
		$this->assertSame([], $store->errors());
		ConfigStore::set_instance($store);
		return $store->boards();
	}

	/**
	 * Returns the input of a post form, see funcs_board_create_post().
	 */
	private function input(array $values = []): array
	{
		return ['name' => '', 'email' => '', 'subject' => '', 'message' => '', 'password' => '', ...$values];
	}

	/**
	 * Returns the file of a post without a file, see funcs_board_create_post().
	 */
	private function no_file(): array
	{
		return [
			'file' => '', 'file_rendered' => '', 'file_hex' => '', 'file_original' => '', 'file_size' => 0, 'file_size_formatted' => '',
			'file_mime' => null, 'file_meta' => null, 'image_width' => 0, 'image_height' => 0, 'thumb' => '', 'thumb_width' => 0,
			'thumb_height' => 0, 'audio_album' => null, 'embed' => 0,
		];
	}

	public function test_default_name_replaces_an_empty_name_without_a_tripcode(): void
	{
		$board = $this->boards(['b' => ['anonymous' => 'Nameless']])['b'];

		$this->assertSame('Nameless', funcs_board_default_name($board, ''));
		$this->assertSame('Nameless', funcs_board_default_name($board, '  '));
		$this->assertSame('Nameless', funcs_board_default_name($board, null));
		$this->assertSame('Nameless', funcs_board_default_name($board, '', ''));
		$this->assertSame('Name', funcs_board_default_name($board, 'Name'));
		$this->assertSame('Name', funcs_board_default_name($board, 'Name', 'trip'));

		// a post with only a tripcode has no name, like on futaba
		$this->assertSame('', funcs_board_default_name($board, '', 'trip'));

		// no default name
		$board = $this->boards(['b' => ['anonymous' => '']])['b'];
		$this->assertSame('', funcs_board_default_name($board, ''));
	}

	public function test_new_post_with_a_blank_name_gets_the_default_name(): void
	{
		$board = $this->boards(['b' => ['anonymous' => 'Nameless']])['b'];

		$post = funcs_board_create_post('203.0.113.1', null, $board, 1, null, null, $this->no_file(), $this->input(['name' => '  ', 'message' => 'hello']));

		$this->assertSame('Nameless', $post['name']);
		$this->assertNull($post['tripcode']);
	}

	public function test_new_post_with_only_a_tripcode_has_no_name(): void
	{
		$board = $this->boards(['b' => ['anonymous' => 'Nameless']])['b'];

		$post = funcs_board_create_post('203.0.113.1', null, $board, 1, null, null, $this->no_file(), $this->input(['name' => '#pass', 'message' => 'hello']));

		$this->assertSame('', $post['name']);
		$this->assertNotEmpty($post['tripcode']);
		$this->assertStringNotContainsString('Nameless', $post['nameblock']);
	}

	public function test_new_post_keeps_its_name(): void
	{
		$board = $this->boards(['b' => ['anonymous' => 'Nameless']])['b'];

		$post = funcs_board_create_post('203.0.113.1', null, $board, 1, null, null, $this->no_file(), $this->input(['name' => 'A <b>name</b>#pass', 'message' => 'hello']));

		$this->assertSame('A &lt;b&gt;name&lt;/b&gt;', $post['name']);
		$this->assertNotEmpty($post['tripcode']);
	}

	public function test_default_subject_and_message_replace_empty_ones(): void
	{
		$board = $this->boards(['b' => ['default_subject' => 'Untitled', 'default_message' => 'No text']])['b'];

		$this->assertSame('Untitled', funcs_board_default_subject($board, ''));
		$this->assertSame('Untitled', funcs_board_default_subject($board, '  '));
		$this->assertSame('Untitled', funcs_board_default_subject($board, null));
		$this->assertSame('Subject', funcs_board_default_subject($board, 'Subject'));

		$this->assertSame('No text', funcs_board_default_message($board, ''));
		$this->assertSame('No text', funcs_board_default_message($board, "\n \n"));
		$this->assertSame('hello', funcs_board_default_message($board, 'hello'));
	}

	public function test_no_defaults_by_default(): void
	{
		$board = $this->boards(['b' => []])['b'];

		$this->assertSame('', funcs_board_default_subject($board, ''));
		$this->assertSame('', funcs_board_default_subject($board, null));
		$this->assertSame("\n", funcs_board_default_message($board, "\n"));
	}

	public function test_new_post_stores_the_default_name_subject_and_message(): void
	{
		$board = $this->boards(['b' => ['anonymous' => 'としあき', 'default_subject' => '<無念> & co', 'default_message' => "ｷﾀ━━━(ﾟ∀ﾟ)━━━!!\n>quote"]])['b'];

		$post = funcs_board_create_post('203.0.113.1', null, $board, 1, null, null, $this->no_file(), $this->input());

		$this->assertSame('としあき', $post['name']);
		$this->assertSame('&lt;無念&gt; &amp; co', $post['subject']);
		$this->assertSame("ｷﾀ━━━(ﾟ∀ﾟ)━━━!!\n>quote", $post['message']);
		$this->assertSame("ｷﾀ━━━(ﾟ∀ﾟ)━━━!!<br>\n<span class=\"quote\">&gt;quote</span>", $post['message_rendered']);
	}

	public function test_new_post_keeps_its_subject_and_message(): void
	{
		$board = $this->boards(['b' => ['default_subject' => 'Untitled', 'default_message' => 'No text']])['b'];

		$post = funcs_board_create_post('203.0.113.1', null, $board, 1, null, null, $this->no_file(), $this->input(['subject' => 'Subject', 'message' => 'hello']));

		$this->assertSame('Subject', $post['subject']);
		$this->assertSame('hello', $post['message']);
		$this->assertSame('hello', $post['message_rendered']);
	}

	public function test_new_post_without_defaults_has_no_subject_or_message(): void
	{
		$board = $this->boards(['b' => []])['b'];

		$post = funcs_board_create_post('203.0.113.1', null, $board, 1, null, null, $this->no_file(), $this->input());

		$this->assertSame('', $post['subject']);
		$this->assertSame('', $post['message']);
		$this->assertSame('', $post['message_rendered']);
	}

	public function test_vpn_and_tor_flags_are_shown_on_a_board_without_flags(): void
	{
		$board = $this->boards(['b' => ['flags' => false]])['b'];

		foreach (['vpn', 't1'] as $code) {
			$country = funcs_board_post_country($board, $code);
			$post = funcs_board_create_post('203.0.113.1', $country, $board, 1, null, null, $this->no_file(), $this->input());

			$this->assertSame($code, $post['country']);
			$this->assertStringContainsString("flag-{$code}", $post['nameblock']);
		}
	}

	public function test_country_is_not_stored_on_a_board_without_flags(): void
	{
		$board = $this->boards(['b' => ['flags' => false]])['b'];

		$this->assertNull(funcs_board_post_country($board, 'fi'));
		$this->assertNull(funcs_board_post_country($board, null));
	}

	public function test_every_country_is_stored_on_a_board_with_flags(): void
	{
		$board = $this->boards(['b' => ['flags' => true]])['b'];

		foreach (['fi', 'vpn', 't1', null] as $code) {
			$this->assertSame($code, funcs_board_post_country($board, $code));
		}
	}

	public function test_default_subject_must_fit_the_subject_column(): void
	{
		$this->assertNull(ConfigSchema::validate_write('b', 'default_subject', str_repeat('無', 75)));
		$this->assertNotNull(ConfigSchema::validate_write('b', 'default_subject', str_repeat('無', 76)));
		// stored escaped, '&' is '&amp;'
		$this->assertNull(ConfigSchema::validate_write('b', 'default_subject', str_repeat('&', 15)));
		$this->assertNotNull(ConfigSchema::validate_write('b', 'default_subject', str_repeat('&', 16)));
		$this->assertNotNull(ConfigSchema::validate_write('b', 'default_message', str_repeat('x', 1025)));
	}
}
