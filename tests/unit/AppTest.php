<?php

use PHPUnit\Framework\TestCase;
use minichan\core\App;

require_once __ROOT__ . '/core/app.php';

class AppTest extends TestCase
{
	public function test_run_hooks_passes_args(): void
	{
		$app = new App([], []);
		$captured = [];
		$app->add_hook('test.hook', function (...$args) use (&$captured) {
			$captured[] = $args;
		});
		$app->add_hook('test.hook', function ($first) use (&$captured) {
			$captured[] = [$first];
		});

		$app->run_hooks('test.hook', 'b', 123);

		$this->assertSame([['b', 123], ['b']], $captured);
	}

	public function test_run_hooks_without_hooks(): void
	{
		$app = new App([], []);

		$this->expectNotToPerformAssertions();
		$app->run_hooks('test.none', 'b');
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_plugin_with_missing_dependency_is_skipped(): void
	{
		$log = tempnam(sys_get_temp_dir(), 'miniboard_test_log');
		ini_set('error_log', $log);

		$app = new App([], ['search']);

		$this->assertSame([], $app->get_plugins());
		$this->assertSame([], $app->get_router()->static_routes);
		$this->assertSame([], $app->get_hooks());
		$this->assertStringContainsString("plugin 'search' is not loaded, it depends on board", file_get_contents($log));
		unlink($log);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_plugin_registers_routes_and_hooks(): void
	{
		$app = new App(['board'], ['search']);

		$this->assertSame(['search'], array_map(fn($plugin) => $plugin->get_name(), $app->get_plugins()));
		$this->assertArrayHasKey('/search', $app->get_router()->static_routes[HTTP_GET]);
		$this->assertArrayHasKey('board.menubar.desktop', $app->get_hooks());
		$this->assertArrayHasKey('board.menubar.mobile', $app->get_hooks());
	}
}
