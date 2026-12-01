<?php

use PHPUnit\Framework\TestCase;
use minichan\plugins\search\SearchQuery;
use minichan\plugins\search\SearchRepository;

require_once __ROOT__ . '/common/funcs_common.php';
require_once __ROOT__ . '/plugins/search/search_repository.php';

class SearchRepositoryTest extends TestCase
{
	public function test_like_escapes_wildcards(): void
	{
		$this->assertSame('%foo%', SearchRepository::like('foo'));
		$this->assertSame('%100!%!_off!!%', SearchRepository::like('100%_off!'));
		$this->assertSame('%back\\slash%', SearchRepository::like('back\\slash'));
	}

	public function test_build_where_boards_and_role(): void
	{
		[$where, $params] = SearchRepository::build_where([], ['a', 'b'], MB_ROLE_MODERATOR);

		$this->assertStringContainsString('p.board_id IN (:b0, :b1)', $where);
		$this->assertStringContainsString(':role_2 <= p.req_role', $where);
		$this->assertStringNotContainsString('LIKE', $where);
		$this->assertSame(['b0' => 'a', 'b1' => 'b', 'role_1' => MB_ROLE_MODERATOR, 'role_2' => MB_ROLE_MODERATOR], $params);
	}

	public function test_build_where_terms(): void
	{
		[$where, $params] = SearchRepository::build_where(['foo', 'bar'], ['b'], null);

		$this->assertStringContainsString("(p.subject LIKE :t0s ESCAPE '!' OR p.message LIKE :t0m ESCAPE '!')", $where);
		$this->assertStringContainsString("(p.subject LIKE :t1s ESCAPE '!' OR p.message LIKE :t1m ESCAPE '!')", $where);
		$this->assertSame('%foo%', $params['t0m']);
		$this->assertSame('%bar%', $params['t1s']);
		$this->assertNull($params['role_1']);
	}

	public function test_build_where_subject_term_is_escaped_like_stored_subjects(): void
	{
		$term = "<b>it's \"x\" & y</b>";
		[, $params] = SearchRepository::build_where([$term], ['b'], null);

		$this->assertSame(SearchRepository::like(funcs_common_clean_field($term)), $params['t0s']);
		$this->assertSame(SearchRepository::like($term), $params['t0m']);
	}

	public function test_nothing_is_queried_without_terms_or_boards(): void
	{
		$pdo = $this->createMock(\PDO::class);
		$pdo->expects($this->never())->method('prepare');
		$repository = new SearchRepository($pdo);

		$this->assertSame([], $repository->select_ids(SearchQuery::parse(''), ['b'], null, 10));
		$this->assertSame([], $repository->select_ids(SearchQuery::parse('foo'), [], null, 10));
		$this->assertSame([], $repository->select_posts([], ['b'], null));
		$this->assertSame([], $repository->select_posts([1, 2], [], null));
	}
}
