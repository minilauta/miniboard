<?php

use PHPUnit\Framework\TestCase;
use minichan\core\Translator;
use minichan\plugins\SodanePlugin;
use minichan\plugins\sodane\SodaneRepository;

require_once __ROOT__ . '/core/translator.php';
require_once __ROOT__ . '/plugins/sodane/plugin.php';

/**
 * The voter hash and the button label of the sodane plugin.
 */
class SodaneTest extends TestCase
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
	}

	public function test_voter_is_a_binary_hash(): void
	{
		$voter = SodaneRepository::voter('192.0.2.1', 'b', 1, 'salt');

		$this->assertSame(32, strlen($voter));
		$this->assertSame($voter, SodaneRepository::voter('192.0.2.1', 'b', 1, 'salt'));
		$this->assertStringNotContainsString('192.0.2.1', $voter);
	}

	public function test_voter_differs_by_ip_post_and_thread_salt(): void
	{
		$voter = SodaneRepository::voter('192.0.2.1', 'b', 1, 'salt');

		$this->assertNotSame($voter, SodaneRepository::voter('192.0.2.2', 'b', 1, 'salt'));
		$this->assertNotSame($voter, SodaneRepository::voter('192.0.2.1', 'b', 2, 'salt'));
		$this->assertNotSame($voter, SodaneRepository::voter('192.0.2.1', 'a', 1, 'salt'));
		$this->assertNotSame($voter, SodaneRepository::voter('192.0.2.1', 'b', 1, 'other'));
	}

	public function test_voter_of_a_post_without_a_salt(): void
	{
		// e.g. imported posts
		$this->assertSame(32, strlen(SodaneRepository::voter('192.0.2.1', 'b', 1, null)));
	}

	public function test_label_shows_the_vote_count(): void
	{
		$this->assertSame('+', SodanePlugin::label(0));
		$this->assertSame('Yeah x1', SodanePlugin::label(1));
		$this->assertSame('Yeah x12', SodanePlugin::label(12));
	}
}
