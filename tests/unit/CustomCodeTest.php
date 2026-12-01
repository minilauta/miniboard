<?php

use PHPUnit\Framework\TestCase;
use minichan\core\ConfigSchema;
use minichan\core\ConfigStore;
use minichan\core\HtmlRenderer;

require_once __ROOT__ . '/common/version.php';
require_once __ROOT__ . '/core/config_store.php';
require_once __ROOT__ . '/core/renderer.php';

/**
 * The custom_css and custom_js config keys, added to the pages by the common styles and scripts templates.
 */
class CustomCodeTest extends TestCase
{
	private const STYLES = __ROOT__ . '/common/templates/styles.phtml';
	private const SCRIPTS = __ROOT__ . '/common/templates/scripts.phtml';

	protected function tearDown(): void
	{
		ConfigStore::set_instance(null);
	}

	/**
	 * Sets the config of the request from board_id => key => value, every board gets its board keys.
	 */
	private function store(array $values): ConfigStore
	{
		$rows = [];
		foreach ($values as $board_id => $keys) {
			if ($board_id !== ConfigSchema::GLOBAL) {
				$keys += ['name' => 'Board', 'desc' => '', 'type' => 'normal', 'position' => 0];
			}

			foreach ($keys as $key => $value) {
				$type = ConfigSchema::get($key)->type;
				$rows[] = ['board_id' => (string) $board_id, 'key' => $key, 'type' => $type->value, 'value' => $type->encode($value)];
			}
		}

		$store = new ConfigStore($rows);
		$this->assertSame([], $store->errors());
		ConfigStore::set_instance($store);
		return $store;
	}

	private function render(string $template, array $vars = []): string
	{
		return (new HtmlRenderer(['app' => null]))->render($template, $vars);
	}

	/**
	 * Returns the custom <style> or <script> element of a rendered template, null if there is none.
	 */
	private function element(string $html, string $tag): ?string
	{
		$id = $tag === 'style' ? 'custom-css' : 'custom-js';
		return preg_match("#<{$tag} id=\"{$id}\">\n(.*?)\n</{$tag}>#s", $html, $m) ? $m[1] : null;
	}

	public function test_nothing_is_added_by_default(): void
	{
		$this->store(['global' => ['site_name' => 'Site'], 'b' => []]);

		$this->assertNull($this->element($this->render(self::STYLES), 'style'));
		$this->assertNull($this->element($this->render(self::SCRIPTS), 'script'));
		$this->assertStringNotContainsString('custom-css', $this->render(self::STYLES));
		$this->assertStringNotContainsString('custom-js', $this->render(self::SCRIPTS));
	}

	public function test_site_wide_code_is_added_after_the_styles_and_scripts(): void
	{
		$this->store(['global' => ['custom_css' => 'body { color: red; }', 'custom_js' => 'window.x = 1;']]);

		$styles = $this->render(self::STYLES);
		$this->assertSame('body { color: red; }', $this->element($styles, 'style'));
		$this->assertGreaterThan(strrpos($styles, '<link '), strpos($styles, '<style id="custom-css">'));

		$scripts = $this->render(self::SCRIPTS);
		$this->assertSame('window.x = 1;', $this->element($scripts, 'script'));
		$this->assertGreaterThan(strrpos($scripts, '<script src='), strpos($scripts, '<script id="custom-js">'));
	}

	public function test_board_inherits_the_site_wide_code(): void
	{
		$store = $this->store(['global' => ['custom_css' => 'site_css', 'custom_js' => 'site_js'], 'b' => []]);

		$this->assertSame('site_css', $this->element($this->render(self::STYLES, ['board' => $store->board('b')]), 'style'));
		$this->assertSame('site_js', $this->element($this->render(self::SCRIPTS, ['board' => $store->board('b')]), 'script'));
	}

	public function test_board_code_replaces_the_site_wide_code(): void
	{
		$store = $this->store([
			'global' => ['custom_css' => 'site_css', 'custom_js' => 'site_js'],
			'b' => ['custom_css' => 'b_css', 'custom_js' => 'b_js'],
			'a' => [],
		]);

		$this->assertSame('b_css', $this->element($this->render(self::STYLES, ['board' => $store->board('b')]), 'style'));
		$this->assertSame('b_js', $this->element($this->render(self::SCRIPTS, ['board' => $store->board('b')]), 'script'));

		// other boards and the pages outside boards keep the site-wide code
		$this->assertSame('site_css', $this->element($this->render(self::STYLES, ['board' => $store->board('a')]), 'style'));
		$this->assertSame('site_css', $this->element($this->render(self::STYLES), 'style'));
		$this->assertSame('site_js', $this->element($this->render(self::SCRIPTS), 'script'));
	}

	public function test_board_without_site_wide_code(): void
	{
		$store = $this->store(['b' => ['custom_css' => 'b_css', 'custom_js' => 'b_js'], 'a' => []]);

		$this->assertSame('b_css', $this->element($this->render(self::STYLES, ['board' => $store->board('b')]), 'style'));
		$this->assertSame('b_js', $this->element($this->render(self::SCRIPTS, ['board' => $store->board('b')]), 'script'));
		$this->assertNull($this->element($this->render(self::STYLES, ['board' => $store->board('a')]), 'style'));
		$this->assertNull($this->element($this->render(self::SCRIPTS), 'script'));
	}

	public function test_empty_board_code_removes_the_site_wide_code(): void
	{
		$store = $this->store([
			'global' => ['custom_css' => 'site_css', 'custom_js' => 'site_js'],
			'b' => ['custom_css' => '', 'custom_js' => " \n "],
		]);

		$this->assertNull($this->element($this->render(self::STYLES, ['board' => $store->board('b')]), 'style'));
		$this->assertNull($this->element($this->render(self::SCRIPTS, ['board' => $store->board('b')]), 'script'));
	}

	public function test_code_is_not_added_when_disabled(): void
	{
		$store = $this->store([
			'global' => ['custom_css' => 'site_css', 'custom_js' => 'site_js'],
			'b' => ['custom_css' => 'b_css', 'custom_js' => 'b_js'],
		]);

		// e.g. /manage/, so that a broken value can always be fixed there
		$this->assertNull($this->element($this->render(self::STYLES, ['custom_code' => false]), 'style'));
		$this->assertNull($this->element($this->render(self::SCRIPTS, ['custom_code' => false, 'hcaptcha' => false]), 'script'));
		$this->assertNull($this->element($this->render(self::STYLES, ['custom_code' => false, 'board' => $store->board('b')]), 'style'));
	}

	public function test_code_is_not_escaped(): void
	{
		$css = ".a > .b::after { content: \"&amp; 'x'\"; }\n/* <b> */";
		$js = "if (a < b && c > d) { document.body.insertAdjacentHTML('beforeend', '<b class=\"x\">&amp;</b>'); }";
		$this->store(['global' => ['custom_css' => $css, 'custom_js' => $js]]);

		$this->assertSame($css, $this->element($this->render(self::STYLES), 'style'));
		$this->assertSame($js, $this->element($this->render(self::SCRIPTS), 'script'));
	}

	public function test_closing_tags_cannot_end_the_element(): void
	{
		$this->store(['global' => [
			'custom_css' => '.a::after { content: "</style><script>alert(1)</script>"; } .b::after { content: "</STYLE"; }',
			'custom_js' => 'const a = "</script><b>x</b>"; const b = `</SCRIPT >`; const c = /<\/script>/;',
		]]);

		$styles = $this->render(self::STYLES);
		$this->assertSame(
			'.a::after { content: "<\/style><script>alert(1)</script>"; } .b::after { content: "<\/STYLE"; }',
			$this->element($styles, 'style'),
		);
		$this->assertSame(1, preg_match_all('#</style#i', $styles));

		$scripts = $this->render(self::SCRIPTS);
		$this->assertSame(
			'const a = "<\/script><b>x</b>"; const b = `<\/SCRIPT >`; const c = /<\/script>/;',
			$this->element($scripts, 'script'),
		);
		$custom_js = substr($scripts, strpos($scripts, '<script id="custom-js">'));
		$this->assertSame(1, preg_match_all('#</script#i', $custom_js));
	}
}
