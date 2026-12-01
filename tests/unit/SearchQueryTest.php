<?php

use PHPUnit\Framework\TestCase;
use minichan\plugins\search\SearchQuery;

require_once __ROOT__ . '/plugins/search/search_query.php';

class SearchQueryTest extends TestCase
{
	public function test_splits_terms_on_whitespace(): void
	{
		$query = SearchQuery::parse("  foo \t bar\nbaz  ");

		$this->assertSame("foo \t bar\nbaz", $query->text);
		$this->assertSame(['foo', 'bar', 'baz'], $query->terms);
	}

	public function test_splits_terms_on_ideographic_space(): void
	{
		$this->assertSame(['日本語', '検索'], SearchQuery::parse("日本語\u{3000}検索")->terms);
	}

	public function test_quoted_phrase_is_one_term(): void
	{
		$this->assertSame(['foo', 'bar baz', 'qux'], SearchQuery::parse('foo "bar   baz" qux')->terms);
	}

	public function test_unclosed_quote_is_ignored(): void
	{
		$this->assertSame(['foo', 'bar'], SearchQuery::parse('"foo bar')->terms);
	}

	public function test_short_terms_are_ignored(): void
	{
		$this->assertSame(['bb', 'äö'], SearchQuery::parse('a bb ä äö ""')->terms);
	}

	public function test_duplicate_terms_are_ignored_case_insensitively(): void
	{
		$this->assertSame(['Foo', 'ÄÖ'], SearchQuery::parse('Foo foo FOO ÄÖ äö "foo"')->terms);
	}

	public function test_terms_are_limited(): void
	{
		$query = SearchQuery::parse('t1 t2 t3 t4 t5 t6 t7 t8 t9 t10');

		$this->assertCount(SearchQuery::MAX_TERMS, $query->terms);
		$this->assertSame('t8', $query->terms[SearchQuery::MAX_TERMS - 1]);
	}

	public function test_input_is_cut_to_max_len_characters(): void
	{
		$query = SearchQuery::parse(str_repeat('ä', SearchQuery::MAX_LEN + 50));

		$this->assertSame(SearchQuery::MAX_LEN, mb_strlen($query->text));
		$this->assertSame([str_repeat('ä', SearchQuery::MAX_LEN)], $query->terms);
	}

	public function test_invalid_input_is_empty(): void
	{
		foreach ([null, ['foo'], 123, "\xff\xfe foo"] as $input) {
			$query = SearchQuery::parse($input);

			$this->assertSame('', $query->text);
			$this->assertTrue($query->is_empty());
		}
	}

	public function test_is_empty(): void
	{
		$this->assertTrue(SearchQuery::parse('')->is_empty());
		$this->assertTrue(SearchQuery::parse('a')->is_empty());
		$this->assertFalse(SearchQuery::parse('ab')->is_empty());
	}
}
