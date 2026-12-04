<?php

use PHPUnit\Framework\TestCase;

require_once __ROOT__ . '/common/version.php';
require_once __ROOT__ . '/common/funcs_common.php';
require_once __ROOT__ . '/modules/board/funcs_board.php';

/**
 * Shift_JIS art blocks ([aa]) of messages, and the Shift_JIS symbols spared by the emoji filter.
 *
 * NOTE: no message has a post reference (>>1 outside an [aa] block), those are looked up in the database.
 */
class BoardMessageTest extends TestCase
{
	private function render(string $message, int $truncate = 15): array
	{
		return funcs_board_render_message('b', 1, $message, $truncate);
	}

	public function test_aa_block_is_shown_as_typed(): void
	{
		$rendered = $this->render("[aa]\n　 ∧＿∧\n（　´∀｀）  <>&\n[/aa]");

		// the line breaks right after [aa] and right before [/aa] are not part of the art, the rest is kept as is
		$this->assertSame("<pre class=\"aa\" lang=\"ja\">　 ∧＿∧\n（　´∀｀）  &lt;&gt;&amp;</pre>", $rendered['rendered']);
		$this->assertNull($rendered['truncated']);
	}

	public function test_aa_block_line_breaks_are_newlines(): void
	{
		$rendered = $this->render("[aa]\r\n　 ∧＿∧\r\n（　´∀｀）\r\n[/aa]");

		$this->assertSame("<pre class=\"aa\" lang=\"ja\">　 ∧＿∧\n（　´∀｀）</pre>", $rendered['rendered']);
	}

	public function test_aa_block_is_not_formatted(): void
	{
		$rendered = $this->render("[aa]>quote\n>>1 [b]b[/b] [kao]x[/kao] http://example.com/[/aa]");

		$this->assertSame("<pre class=\"aa\" lang=\"ja\">&gt;quote\n&gt;&gt;1 [b]b[/b] [kao]x[/kao] http://example.com/</pre>", $rendered['rendered']);
	}

	public function test_aa_block_long_lines_are_not_broken(): void
	{
		// 300 bytes without an ASCII space, long words of other text are broken after 256 bytes
		$line = str_repeat('￣', 100);

		$this->assertSame("<pre class=\"aa\" lang=\"ja\">{$line}</pre>", $this->render("[aa]{$line}[/aa]")['rendered']);
		$this->assertStringContainsString('<br>', $this->render(str_repeat('a', 300))['rendered']);
	}

	public function test_text_around_aa_blocks_is_formatted(): void
	{
		$rendered = $this->render(">quote\n[aa]art[/aa]\n[b]bold[/b] [AA]a[/AA] and [aa]b[/aa]");

		$this->assertSame(
			"<span class=\"quote\">&gt;quote</span><br>\n<pre class=\"aa\" lang=\"ja\">art</pre><br>\n<b>bold</b> "
			. "<pre class=\"aa\" lang=\"ja\">a</pre> and <pre class=\"aa\" lang=\"ja\">b</pre>",
			$rendered['rendered']
		);
	}

	public function test_aa_block_in_spoiler_is_hidden(): void
	{
		$this->assertSame('<span class="spoiler"><pre class="aa" lang="ja">x</pre></span>', $this->render('[spoiler][aa]x[/aa][/spoiler]')['rendered']);
	}

	public function test_aa_block_in_code_is_shown_as_typed(): void
	{
		$this->assertSame('<pre>[aa] art [/aa]</pre>', $this->render('[code][aa] art [/aa][/code]')['rendered']);
		$this->assertSame('<pre class="aa" lang="ja">[code]x[/code]</pre>', $this->render('[aa][code]x[/code][/aa]')['rendered']);
	}

	public function test_unclosed_aa_tag_is_text(): void
	{
		$this->assertSame('[aa]art', $this->render('[aa]art')['rendered']);
	}

	public function test_aa_placeholder_cannot_be_typed(): void
	{
		$this->assertSame('&lt;aa:0&gt;<pre class="aa" lang="ja">x</pre>', $this->render('<aa:0>[aa]x[/aa]')['rendered']);
	}

	public function test_link_ends_before_aa_block(): void
	{
		$this->assertSame(
			'<a href="http://example.com" target="_blank">http://example.com</a><pre class="aa" lang="ja">x</pre>',
			$this->render('http://example.com[aa]x[/aa]')['rendered']
		);
	}

	public function test_truncated_aa_block_is_closed(): void
	{
		$lines = array_map(fn(int $i) => "line {$i}", range(1, 20));

		$rendered = $this->render('[aa]' . implode("\n", $lines) . '[/aa]', 15);

		$this->assertSame('<pre class="aa" lang="ja">' . implode("\n", array_slice($lines, 0, 15)) . '</pre>', $rendered['truncated']);
	}

	public function test_emoji_filter_spares_shift_jis_symbols(): void
	{
		$this->assertSame('★☆♀♂♪♭♯', funcs_common_clean_unicode('★☆♀♂♪♭♯'));
		$this->assertSame('', funcs_common_clean_unicode('☀♥♫✂😀'));
	}
}
