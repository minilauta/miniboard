<?php

use PHPUnit\Framework\TestCase;
use minichan\core\App;
use minichan\core\ConfigSchema;
use minichan\core\ConfigStore;
use minichan\core\Translator;
use minichan\plugins\R9kPlugin;
use minichan\plugins\r9k\R9kRepository;

require_once __ROOT__ . '/core/app.php';
require_once __ROOT__ . '/core/config_store.php';
require_once __ROOT__ . '/core/translator.php';
require_once __ROOT__ . '/plugins/r9k/plugin.php';

/**
 * The r9k plugin: text normalization, mutes and its hooks, the repository runs against SQLite.
 */
class R9kTest extends TestCase
{
	private const IP = '192.0.2.1';

	private mixed $translator = null;
	private \PDO $pdo;
	private R9kPlugin $plugin;

	protected function setUp(): void
	{
		unset($_COOKIE['miniboard/lang']);
		$this->translator = $GLOBALS['translator'] ?? null;
		$GLOBALS['translator'] = new Translator(__ROOT__ . '/lang', 'en');
		ConfigStore::set_instance(null);

		// NOTE: the tables of migrations/0032__r9k.yaml
		$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
		$this->pdo->exec('CREATE TABLE r9k (board_id TEXT NOT NULL, hash BLOB NOT NULL, timestamp INTEGER NOT NULL, PRIMARY KEY (board_id, hash))');
		$this->pdo->exec('CREATE TABLE r9k_mutes (id INTEGER PRIMARY KEY AUTOINCREMENT, ip BLOB NOT NULL, timestamp INTEGER NOT NULL, expires INTEGER NOT NULL)');

		$this->plugin = new R9kPlugin(new R9kRepository($this->pdo));
	}

	protected function tearDown(): void
	{
		$GLOBALS['translator'] = $this->translator;
		ConfigStore::set_instance(null);
	}

	private function check(string $message, int $now, string $board_id = 'r9k', string $ip = self::IP, int $mute_max = 86400, int $mute_window = 21600, int $lifetime = 0): void
	{
		$this->plugin->check($board_id, $message, $ip, $now, $mute_max, $mute_window, $lifetime);
	}

	/**
	 * Returns the message of the exception the check throws, null if the post is accepted.
	 */
	private function rejection(string $message, int $now, string $board_id = 'r9k', string $ip = self::IP, int $mute_max = 86400, int $mute_window = 21600, int $lifetime = 0): ?string
	{
		try {
			$this->check($message, $now, $board_id, $ip, $mute_max, $mute_window, $lifetime);
		} catch (\AppException $ex) {
			$this->assertSame(SC_FORBIDDEN, $ex->getCode());
			return $ex->getMessage();
		}
		return null;
	}

	public function test_normalize_ignores_case_punctuation_whitespace_and_repeats(): void
	{
		$this->assertSame('heloworld', R9kPlugin::normalize('Hello, World!'));
		$this->assertSame('heloworld', R9kPlugin::normalize("  hello\n\tWORLD!!!  "));
		$this->assertSame('heloworld', R9kPlugin::normalize('heeeeloooo wooorld'));
		$this->assertSame('lol123', R9kPlugin::normalize('lol 123'));
	}

	public function test_normalize_removes_formatting_and_post_references(): void
	{
		$this->assertSame('heloworld', R9kPlugin::normalize('[b]hello[/b] [spoiler]world[/spoiler]'));
		$this->assertSame('heloworld', R9kPlugin::normalize(">>123\n>>>/b/456 >>>/a/ hello world"));
		$this->assertSame('', R9kPlugin::normalize('>>123'));
	}

	public function test_normalize_keeps_letters_of_every_script(): void
	{
		$this->assertSame('äöå', R9kPlugin::normalize('ÄÖÅ'));
		$this->assertSame('ありがとう', R9kPlugin::normalize('ありがとう。'));
		$this->assertSame('привет', R9kPlugin::normalize('Привет!'));
	}

	public function test_normalize_folds_full_width_and_half_width_characters(): void
	{
		$this->assertSame(R9kPlugin::normalize('hello 123'), R9kPlugin::normalize('ｈｅｌｌｏ　１２３'));
		$this->assertSame(R9kPlugin::normalize('ガギ'), R9kPlugin::normalize('ｶﾞｷﾞ'));
	}

	public function test_normalize_of_text_without_letters_or_digits_is_empty(): void
	{
		$this->assertSame('', R9kPlugin::normalize(''));
		$this->assertSame('', R9kPlugin::normalize(" !?.,\n:) "));
		$this->assertSame('', R9kPlugin::normalize("\u{200B}\u{0301}"));
	}

	public function test_normalize_of_invalid_utf8(): void
	{
		$this->assertSame('ab', R9kPlugin::normalize("a\xFFb"));
	}

	public function test_hash_is_binary(): void
	{
		$this->assertSame(32, strlen(R9kPlugin::hash('heloworld')));
		$this->assertNotSame(R9kPlugin::hash('a'), R9kPlugin::hash('b'));
	}

	public function test_mute_duration_doubles_up_to_the_maximum(): void
	{
		$this->assertSame([2, 4, 8, 16], array_map(fn(int $n) => R9kPlugin::mute_duration($n, 86400), [1, 2, 3, 4]));
		$this->assertSame(86400, R9kPlugin::mute_duration(17, 86400));
		$this->assertSame(86400, R9kPlugin::mute_duration(1000, 86400));
		$this->assertSame(1, R9kPlugin::mute_duration(1, 1));
	}

	public function test_enabled(): void
	{
		$this->assertTrue(R9kPlugin::enabled(['plugin_r9k_enabled' => true]));
		$this->assertFalse(R9kPlugin::enabled(['plugin_r9k_enabled' => false]));
		$this->assertFalse(R9kPlugin::enabled([]));
	}

	public function test_ip_is_binary(): void
	{
		$this->assertSame(4, strlen(R9kRepository::ip('192.0.2.1')));
		$this->assertSame(16, strlen(R9kRepository::ip('2001:db8::1')));
		$this->assertSame(16, strlen(R9kRepository::ip('not an ip')));
	}

	public function test_original_text_is_accepted_once(): void
	{
		$this->check('hello world', 1000);
		$this->plugin->record('r9k', 'hello world', 1000);

		$this->assertStringContainsString('you have been muted for 2 seconds', $this->rejection('Hello, World!', 1010));
	}

	public function test_texts_are_per_board(): void
	{
		$this->plugin->record('r9k', 'hello world', 1000);

		$this->assertNull($this->rejection('hello world', 1010, 'b'));
	}

	public function test_text_is_recorded_once(): void
	{
		$repository = new R9kRepository($this->pdo);

		$this->assertTrue($repository->upsert('r9k', R9kPlugin::hash('a'), 1000));
		$this->assertFalse($repository->upsert('r9k', R9kPlugin::hash('a'), 1001));
		$this->plugin->record('r9k', 'a!', 1002); // e.g. two posts of the same text at once, both were checked before either was recorded

		$this->assertSame([[1002]], $this->pdo->query('SELECT timestamp FROM r9k')->fetchAll(\PDO::FETCH_NUM));
	}

	public function test_texts_are_remembered_for_the_lifetime(): void
	{
		$this->plugin->record('r9k', 'hello world', 1000, 100);

		$this->assertStringContainsString('already been posted', $this->rejection('hello world', 1099, lifetime: 100));
		$this->assertNull($this->rejection('hello world', 1100, 'r9k', '192.0.2.2', lifetime: 100));
		$this->assertStringContainsString('already been posted', $this->rejection('hello world', 1100, 'r9k', '192.0.2.3', lifetime: 0)); // forever
	}

	public function test_expired_text_posted_again_is_remembered_for_another_lifetime(): void
	{
		// not deleted yet, e.g. the lifetime was 0 when the text was posted
		$this->plugin->record('r9k', 'hello world', 1000);
		$this->assertNull($this->rejection('hello world', 1200, lifetime: 100));
		$this->plugin->record('r9k', 'hello world', 1200);

		$this->assertStringContainsString('already been posted', $this->rejection('hello world', 1250, lifetime: 100));
		$this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM r9k')->fetchColumn());
	}

	public function test_texts_older_than_the_lifetime_are_deleted(): void
	{
		$this->plugin->record('r9k', 'first', 1000);
		$this->plugin->record('r9k', 'second', 1050);
		$this->plugin->record('r9k', 'third', 1051);
		$this->plugin->record('b', 'other board', 1000);

		$this->plugin->record('r9k', 'fourth', 1150, 100);

		$rows = $this->pdo->query('SELECT board_id, timestamp FROM r9k ORDER BY board_id, timestamp')->fetchAll(\PDO::FETCH_NUM);
		$this->assertSame([['b', 1000], ['r9k', 1051], ['r9k', 1150]], $rows);
	}

	public function test_post_without_text_is_rejected_without_a_mute(): void
	{
		$this->assertStringContainsString('only accepts posts with original text', $this->rejection('>>123 :)', 1000));
		$this->plugin->record('r9k', '', 1000);

		$this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM r9k')->fetchColumn());
		$this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM r9k_mutes')->fetchColumn());
	}

	public function test_muted_ip_cannot_post_until_the_mute_expires(): void
	{
		$this->plugin->record('r9k', 'hello world', 1000);
		$this->rejection('hello world', 1000);

		$this->assertStringContainsString('You are muted, please wait 1 seconds', $this->rejection('something new', 1001));
		$this->assertStringContainsString('You are muted', $this->rejection('something new', 1001, 'b')); // on every board
		$this->assertNull($this->rejection('something new', 1001, 'r9k', '192.0.2.2'));
		$this->assertNull($this->rejection('something new', 1002));
	}

	public function test_mutes_double_within_the_window(): void
	{
		$this->plugin->record('r9k', 'hello world', 1000);

		$this->assertStringContainsString('muted for 2 seconds', $this->rejection('hello world', 1000));
		$this->assertStringContainsString('muted for 4 seconds', $this->rejection('hello world', 1002));
		$this->assertStringContainsString('muted for 8 seconds', $this->rejection('hello world', 1006));

		// the mutes leave the window, the next mute is the first one again
		$this->assertStringContainsString('muted for 2 seconds', $this->rejection('hello world', 1006 + 100, mute_window: 100));
	}

	public function test_mute_is_capped_and_kept_until_it_expires(): void
	{
		$this->plugin->record('r9k', 'hello world', 1000);

		$this->assertStringContainsString('muted for 2 seconds', $this->rejection('hello world', 1000, mute_max: 5));
		$this->assertStringContainsString('muted for 4 seconds', $this->rejection('hello world', 1002, mute_max: 5));
		$this->assertStringContainsString('muted for 5 seconds', $this->rejection('hello world', 1006, mute_max: 5));

		// every mute is past the window, the last one has not expired and is kept
		$this->assertSame(2, (new R9kRepository($this->pdo))->delete_mutes_until(1007, 1008));
		$this->assertStringContainsString('please wait 3 seconds', $this->rejection('something new', 1008, mute_max: 5));
	}

	public function test_expired_mutes_past_the_window_are_deleted(): void
	{
		$repository = new R9kRepository($this->pdo);
		$repository->insert_mute(self::IP, 1000, 1002);
		$repository->insert_mute(self::IP, 1000, 2000);
		$repository->insert_mute(self::IP, 1500, 1502);

		$this->assertSame(1, $repository->delete_mutes_until(1100, 1600));
		$this->assertSame(2000, $repository->select_mute_expires(self::IP));
		$this->assertSame(1, $repository->count_mutes_after(self::IP, 1100));
		$this->assertNull($repository->select_mute_expires('192.0.2.2'));
	}

	public function test_without_mutes_unoriginal_posts_are_only_rejected(): void
	{
		$this->plugin->record('r9k', 'hello world', 1000);
		(new R9kRepository($this->pdo))->insert_mute(self::IP, 1000, 5000);

		$this->assertStringContainsString('post something original', $this->rejection('hello world', 1000, mute_max: 0));
		$this->assertNull($this->rejection('something new', 1000, mute_max: 0));
		$this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM r9k_mutes')->fetchColumn());
	}

	public function test_hooks_check_and_record_posts_of_enabled_boards(): void
	{
		$app = new App([], []);
		$this->plugin->register_hooks($app);
		$board = ['id' => 'r9k', 'plugin_r9k_enabled' => true];
		$post = ['board_id' => 'r9k', 'post_id' => 1, 'role' => null, 'timestamp' => time()];

		$app->run_hooks('board.post.validate', $board, ['message' => 'hello world'], self::IP, false);
		$app->run_hooks('board.post.created', $board, $post, ['message' => 'hello world']);

		// a capcode post is not checked
		$app->run_hooks('board.post.validate', $board, ['message' => 'hello world'], self::IP, true);

		$this->expectException(\AppException::class);
		$this->expectExceptionMessage('This text has already been posted on this board');
		$app->run_hooks('board.post.validate', $board, ['message' => 'hello world'], self::IP, false);
	}

	public function test_hooks_neither_check_nor_record_capcode_posts(): void
	{
		$app = new App([], []);
		$this->plugin->register_hooks($app);
		$board = ['id' => 'r9k', 'plugin_r9k_enabled' => true];
		$post = ['board_id' => 'r9k', 'post_id' => 1, 'role' => MB_ROLE_MODERATOR, 'timestamp' => time()];

		$app->run_hooks('board.post.validate', $board, ['message' => 'read the rules'], self::IP, true);
		$app->run_hooks('board.post.created', $board, $post, ['message' => 'read the rules']);
		$this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM r9k')->fetchColumn());

		// the text of a capcode post is still original to everyone else
		$app->run_hooks('board.post.validate', $board, ['message' => 'Read the rules!'], '192.0.2.2', false);
		$this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM r9k_mutes')->fetchColumn());
	}

	public function test_hooks_use_the_lifetime_of_the_board(): void
	{
		$app = new App([], []);
		$this->plugin->register_hooks($app);
		$board = ['id' => 'r9k', 'plugin_r9k_enabled' => true, 'plugin_r9k_lifetime' => 5];
		$post = ['board_id' => 'r9k', 'post_id' => 1, 'role' => null, 'timestamp' => time() - 10];

		$app->run_hooks('board.post.created', $board, $post, ['message' => 'hello world']);
		$app->run_hooks('board.post.validate', $board, ['message' => 'hello world'], self::IP, false);

		$this->expectException(\AppException::class);
		$app->run_hooks('board.post.validate', ['plugin_r9k_lifetime' => 0] + $board, ['message' => 'hello world'], self::IP, false);
	}

	public function test_hooks_ignore_boards_without_r9k(): void
	{
		$app = new App([], []);
		$this->plugin->register_hooks($app);
		$board = ['id' => 'b', 'plugin_r9k_enabled' => false];
		$post = ['board_id' => 'b', 'post_id' => 1, 'role' => null, 'timestamp' => time()];

		$app->run_hooks('board.post.validate', $board, ['message' => ''], self::IP, false);
		$app->run_hooks('board.post.created', $board, $post, ['message' => 'hello world']);

		$this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM r9k')->fetchColumn());
	}

	public function test_board_info_shows_the_rule_of_enabled_boards(): void
	{
		$app = new App([], []);
		$this->plugin->register_hooks($app);

		ob_start();
		$app->run_hooks('board.info', ['id' => 'b', 'plugin_r9k_enabled' => false]);
		$this->assertSame('', ob_get_clean());

		ob_start();
		$app->run_hooks('board.info', ['id' => 'r9k', 'plugin_r9k_enabled' => true]);
		$this->assertSame('<li>' . __('r9k.info_mute') . '</li>', ob_get_clean());

		// the lifetime is not shown
		ob_start();
		$app->run_hooks('board.info', ['id' => 'r9k', 'plugin_r9k_enabled' => true, 'plugin_r9k_lifetime' => 604800]);
		$this->assertSame('<li>' . __('r9k.info_mute') . '</li>', ob_get_clean());

		ConfigStore::set_instance(new ConfigStore([['board_id' => 'global', 'key' => 'plugin_r9k_mute_max', 'type' => 'int', 'value' => '0']]));
		ob_start();
		$app->run_hooks('board.info', ['id' => 'r9k', 'plugin_r9k_enabled' => true]);
		$this->assertSame('<li>' . __('r9k.info') . '</li>', ob_get_clean());
	}

	public function test_enabled_site_wide_or_per_board(): void
	{
		$board = fn(string $id) => [
			['board_id' => $id, 'key' => 'name', 'type' => 'string', 'value' => $id],
			['board_id' => $id, 'key' => 'desc', 'type' => 'string', 'value' => ''],
			['board_id' => $id, 'key' => 'type', 'type' => 'string', 'value' => 'normal'],
			['board_id' => $id, 'key' => 'position', 'type' => 'int', 'value' => '0'],
		];

		$per_board = new ConfigStore([...$board('a'), ...$board('r9k'), ['board_id' => 'r9k', 'key' => 'plugin_r9k_enabled', 'type' => 'bool', 'value' => '1']]);
		$this->assertFalse(R9kPlugin::enabled($per_board->board('a')));
		$this->assertTrue(R9kPlugin::enabled($per_board->board('r9k')));

		$site_wide = new ConfigStore([...$board('a'), ...$board('b'), ['board_id' => 'global', 'key' => 'plugin_r9k_enabled', 'type' => 'bool', 'value' => '1'], ['board_id' => 'b', 'key' => 'plugin_r9k_enabled', 'type' => 'bool', 'value' => '0']]);
		$this->assertTrue(R9kPlugin::enabled($site_wide->board('a')));
		$this->assertFalse(R9kPlugin::enabled($site_wide->board('b')));
	}

	public function test_lifetime_is_site_wide_or_per_board(): void
	{
		$this->assertNull(ConfigSchema::validate_write('global', 'plugin_r9k_lifetime', 0));
		$this->assertNull(ConfigSchema::validate_write('r9k', 'plugin_r9k_lifetime', 86400));
		$this->assertNotNull(ConfigSchema::validate_write('r9k', 'plugin_r9k_lifetime', -1));
		$this->assertSame(0, R9kPlugin::lifetime([]));
		$this->assertSame(60, R9kPlugin::lifetime(['plugin_r9k_lifetime' => 60]));
	}

	public function test_mute_settings_are_site_wide(): void
	{
		$this->assertNull(ConfigSchema::validate_write('global', 'plugin_r9k_mute_max', 0));
		$this->assertNull(ConfigSchema::validate_write('global', 'plugin_r9k_mute_window', 3600));
		$this->assertNotNull(ConfigSchema::validate_write('r9k', 'plugin_r9k_mute_max', 60));
		$this->assertNotNull(ConfigSchema::validate_write('global', 'plugin_r9k_mute_window', -1));
	}

	public function test_plugin_can_be_enabled(): void
	{
		$this->assertNull(ConfigSchema::validate_write('global', 'plugins', ['r9k']));
		$this->assertNull(ConfigSchema::validate_board_id('r9k'));
	}

	public function test_every_language_has_the_r9k_texts(): void
	{
		$en = array_filter(require __ROOT__ . '/lang/en.php', fn(string $key) => str_starts_with($key, 'r9k.'), ARRAY_FILTER_USE_KEY);
		$this->assertCount(6, $en);

		foreach (glob(__ROOT__ . '/lang/*.php') as $file) {
			$lang = require $file;
			foreach ($en as $key => $text) {
				$this->assertArrayHasKey($key, $lang, basename($file));
				$this->assertSame(str_contains($text, ':seconds'), str_contains($lang[$key], ':seconds'), basename($file) . " {$key}");
			}
		}
	}
}
