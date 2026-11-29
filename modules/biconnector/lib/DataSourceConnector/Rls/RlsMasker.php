<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

/**
 * Hides the condition on the rows of one hit in the SQL, the error texts of the database and the lines of a plan.
 */
final class RlsMasker
{
	public const MARK = '<row_rules>';

	private const VALUES_SCAN_ALIAS = '"*VALUES*"';
	private const NODE_COSTS_PATTERN = '/\(cost=\d+\.\d+\.\.\d+\.\d+ rows=\d+ width=\d+\)'
		. '(?: \(actual time=\d+\.\d+\.\.\d+\.\d+ rows=\d+ loops=\d+\))?$/';

	/** @var array<string, string> Fragment => mark. */
	private readonly array $replacements;

	/**
	 * @param list<string> $fragments SQL fragments of the condition.
	 */
	public function __construct(array $fragments)
	{
		$fragments = array_filter(
			$fragments,
			static fn(mixed $fragment): bool => is_string($fragment) && $fragment !== '',
		);

		$this->replacements = array_fill_keys(array_unique($fragments), self::MARK);
	}

	public function maskSql(string $sql): string
	{
		if ($this->replacements === [])
		{
			return $sql;
		}

		// strtr prefers the longest fragment and never rescans what it has replaced.
		return strtr($sql, $this->replacements);
	}

	public function maskErrorText(string $text): string
	{
		$text = $this->maskSql($text);

		$patterns = [
			// MySQL echo with its trailer, the snippet may hold quotes and line breaks of its own.
			"/near '.*?'(?= at line \\d+)/s" => 'near ' . self::MARK,
			// MySQL echo cut short or without the trailer.
			"/near '[^\\n]*/" => 'near ' . self::MARK,
			// PostgreSQL echo of the query and the caret under it.
			'/^[ \t]*(?:LINE \d+:|QUERY:)[^\n]*$/m' => self::MARK,
			'/^[ \t]*\^[ \t]*$/m' => self::MARK,
			// ClickHouse echo carries bare numbers.
			'/(failed at position [^\n]*?\):)[^\n]*/' => '$1 ' . self::MARK,
			// ClickHouse quotes an expression with the quoted literals inside it.
			"/(while executing )'[^\\n]*'/" => '$1' . self::MARK,
			// ClickHouse echoes the reformatted query, which no longer holds the fragments as they were sent
			// and may span several lines, so the rest of the text goes.
			'/(in scope ).*/s' => '$1' . self::MARK,
			'/(while processing query:).*/s' => '$1 ' . self::MARK,
			// ClickHouse echoes the reformatted expression with bare numbers.
			'/(while processing )(?!query:).*/is' => '$1' . self::MARK,
		];
		$text = preg_replace(array_keys($patterns), array_values($patterns), $text) ?? self::MARK;

		return $this->maskQuoted($text);
	}

	public function maskPlanLine(string $line): string
	{
		// Property lines go first: a client value may itself contain text that looks like node costs.
		if (preg_match('/^(\s*[A-Za-z][A-Za-z ]*:)\s/', $line, $matches))
		{
			return $matches[1] . ' ' . self::MARK;
		}

		if (preg_match(self::NODE_COSTS_PATTERN, $line))
		{
			$parts = explode(self::VALUES_SCAN_ALIAS, $line);

			return implode(self::VALUES_SCAN_ALIAS, array_map($this->maskQuoted(...), $parts));
		}

		if (preg_match('/[\'"]/', $line))
		{
			return substr($line, 0, strspn($line, " \t")) . self::MARK;
		}

		return $line;
	}

	/**
	 * Every quoted text, an unclosed one up to the end of its line.
	 */
	private function maskQuoted(string $text): string
	{
		return preg_replace('/\'[^\'\n]*\'?|"[^"\n]*"?/', self::MARK, $text) ?? self::MARK;
	}
}
