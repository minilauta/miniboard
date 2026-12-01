<?php

namespace minichan\plugins\search;

final class SearchQuery
{
	public const MAX_LEN = 100;
	public const MIN_TERM_LEN = 2;
	public const MAX_TERMS = 8;

	private function __construct(
		public readonly string $text,
		public readonly array $terms,
	) {}

	public static function parse(mixed $input): self
	{
		if (!is_string($input) || !mb_check_encoding($input, 'UTF-8')) {
			return new self('', []);
		}

		$text = mb_substr(preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $input), 0, self::MAX_LEN);

		preg_match_all('/"([^"]*)"|([^\s\p{Z}"]+)/u', $text, $matches, PREG_SET_ORDER);

		$terms = [];
		foreach ($matches as $match) {
			$term = isset($match[2]) ? $match[2] : trim(preg_replace('/[\s\p{Z}]+/u', ' ', $match[1]));
			$key = mb_strtolower($term);
			if (mb_strlen($term) < self::MIN_TERM_LEN || isset($terms[$key])) {
				continue;
			}

			$terms[$key] = $term;
			if (count($terms) === self::MAX_TERMS) {
				break;
			}
		}

		return new self($text, array_values($terms));
	}

	public function is_empty(): bool
	{
		return count($this->terms) === 0;
	}
}
