<?php

use PHPUnit\Framework\TestCase;

require_once __ROOT__ . '/modules/board/funcs_board.php';

/**
 * The age of the session of a banned poster, see 'session_age_min'.
 */
class BoardSessionAgeTest extends TestCase
{
	private ?array $session = null;

	protected function setUp(): void
	{
		$this->session = $_SESSION ?? null;
	}

	protected function tearDown(): void
	{
		if ($this->session === null) {
			unset($_SESSION);
		} else {
			$_SESSION = $this->session;
		}
	}

	public function test_reset_makes_the_session_new_and_keeps_the_rest_of_it(): void
	{
		$now = time();
		$_SESSION = ['created' => $now - 86400, 'timestamp' => $now - 3600, 'mb_csrf_token' => 'token'];

		funcs_board_reset_session_age();

		$this->assertGreaterThanOrEqual($now, $_SESSION['created']);
		$this->assertSame($now - 3600, $_SESSION['timestamp']);
		$this->assertSame('token', $_SESSION['mb_csrf_token']);
	}
}
