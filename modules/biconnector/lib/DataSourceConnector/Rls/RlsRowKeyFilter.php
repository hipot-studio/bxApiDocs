<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

/**
 * Keeps the rows of an answer of an external application whose key of the link is among the keys of the parent.
 *
 * The answer is a JSON array: the header naming the columns, then the rows as arrays in the order of the header.
 * A row passes when its key is an integer of the set; a null, empty or non-integer key drops the row.
 *
 * The array is read one element at a time and never decoded whole: the answer of a link comes unbounded, and a whole
 * decoded copy of it takes several times its size. Reading stops once the limit of rows is kept, so the rest of the
 * answer is not checked.
 */
final class RlsRowKeyFilter
{
	private const ENCODE_FLAGS = JSON_UNESCAPED_UNICODE
		| JSON_INVALID_UTF8_IGNORE
		| JSON_PRESERVE_ZERO_FRACTION
		| JSON_THROW_ON_ERROR
	;

	/**
	 * Broken UTF-8 is not cut out on reading: a key with its bytes dropped may become a key of the set, so the answer
	 * is refused instead.
	 */
	private const DECODE_FLAGS = JSON_THROW_ON_ERROR;

	/** One level of the depth of the decoder is taken by the array of the answer. */
	private const ELEMENT_DEPTH = 511;

	private const SPACE = " \t\n\r";

	/** The characters that open or close a string, an array or an object, or separate the elements of the answer. */
	private const STRUCTURE = '[]{}",';

	/**
	 * An element up to the comma or the bracket that ends it: anything but structure, strings with their escapes and
	 * nested arrays or objects. Brackets are only counted, not matched: the decoder of the element refuses a
	 * mismatched one.
	 */
	private const ELEMENT_PATTERN = '/\G(?:[^\[\]{}",]++|"(?:[^"\\\\]++|\\\\.)*+"'
		. '|(?<nested>[\[{](?:[^\[\]{}"]++|"(?:[^"\\\\]++|\\\\.)*+"|(?&nested))*+[\]}]))*+/s'
	;

	/**
	 * @param string $body Answer of the application as it came, untrusted.
	 * @param list<string> $keyColumns Names the header may give the column of the key of the link under: the name of
	 *     the field in BI and its code in the source. A header holding none of them or more than one is refused.
	 * @param array<string, true> $keys Keys of the parent rows.
	 * @param int|null $limit Rows kept at most, counted after the filter; null when there is no limit.
	 * @param bool $dropKeyColumn Whether the column of the key was not asked for and is cut out of the answer.
	 *
	 * @return string The answer in the frame the portal prints rows in.
	 *
	 * @throws RlsApplyException When the answer is not an array with a header holding the column of the key.
	 */
	public static function filter(
		string $body,
		array $keyColumns,
		array $keys,
		?int $limit,
		bool $dropKeyColumn,
	): string
	{
		$length = strlen($body);
		$position = strspn($body, self::SPACE);
		if ($position >= $length || $body[$position] !== '[')
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}

		$header = self::readElement($body, $position + 1, $length, $position);
		$keyIndex = is_array($header) && array_is_list($header) ? self::findKeyIndex($header, $keyColumns) : null;
		if ($keyIndex === null)
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}

		if ($dropKeyColumn)
		{
			array_splice($header, $keyIndex, 1);
		}

		$output = "[\n" . json_encode($header, self::ENCODE_FLAGS) . "\n";
		$kept = 0;
		while ($limit === null || $kept < $limit)
		{
			if (self::isLastElement($body, $position, $length))
			{
				break;
			}

			$row = self::readElement($body, $position + 1, $length, $position);
			if (!is_array($row) || !array_is_list($row))
			{
				continue;
			}

			$key = self::formatKey($row[$keyIndex] ?? null);
			if ($key === null || !isset($keys[$key]))
			{
				continue;
			}

			if ($dropKeyColumn)
			{
				array_splice($row, $keyIndex, 1);
			}

			$output .= ',' . json_encode($row, self::ENCODE_FLAGS) . "\n";
			$kept++;
		}

		return $output . ']';
	}

	/**
	 * The index of the only column of the header named by one of the names of the key; null when there is none or
	 * more than one, since the key cannot be told then.
	 */
	private static function findKeyIndex(array $header, array $keyColumns): ?int
	{
		$found = [];
		foreach ($header as $index => $column)
		{
			if (in_array($column, $keyColumns, true))
			{
				$found[] = $index;
			}
		}

		return count($found) === 1 ? $found[0] : null;
	}

	/**
	 * Decodes the element of the answer that starts at $start.
	 *
	 * @param int $end Set to the position of the comma or the bracket that ends the element.
	 *
	 * @throws RlsApplyException
	 */
	private static function readElement(string $body, int $start, int $length, ?int &$end): mixed
	{
		$end = self::findElementEnd($body, $start, $length);

		try
		{
			return json_decode(substr($body, $start, $end - $start), true, self::ELEMENT_DEPTH, self::DECODE_FLAGS);
		}
		catch (\JsonException)
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}
	}

	/**
	 * Whether the separator at $position closes the answer; nothing but space may follow the closing bracket.
	 *
	 * @throws RlsApplyException
	 */
	private static function isLastElement(string $body, int $position, int $length): bool
	{
		if ($body[$position] === ',')
		{
			return false;
		}

		if ($body[$position] === ']' && strspn($body, self::SPACE, $position + 1) === $length - $position - 1)
		{
			return true;
		}

		throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
	}

	/**
	 * The position of the comma or the closing bracket that ends the element starting at $position.
	 *
	 * @throws RlsApplyException When the answer ends inside the element.
	 */
	private static function findElementEnd(string $body, int $position, int $length): int
	{
		if (preg_match(self::ELEMENT_PATTERN, $body, $matches, 0, $position) === 1)
		{
			$end = $position + strlen($matches[0]);
			if ($end < $length && ($body[$end] === ',' || $body[$end] === ']'))
			{
				return $end;
			}
		}

		// The pattern ran into a limit of PCRE or stopped short of a separator: the scan decides, refusing a broken
		// element.
		return self::scanElementEnd($body, $position, $length);
	}

	/**
	 * findElementEnd() character by character.
	 *
	 * @throws RlsApplyException When the answer ends inside the element.
	 */
	private static function scanElementEnd(string $body, int $position, int $length): int
	{
		$depth = 0;
		while ($position < $length)
		{
			$position += strcspn($body, self::STRUCTURE, $position);
			if ($position >= $length)
			{
				break;
			}

			$char = $body[$position];
			if ($char === '"')
			{
				$position = self::findStringEnd($body, $position + 1, $length);

				continue;
			}

			if ($char === '[' || $char === '{')
			{
				$depth++;
			}
			elseif ($char === ']' || $char === '}')
			{
				if ($depth === 0)
				{
					return $position;
				}

				$depth--;
			}
			elseif ($depth === 0)
			{
				return $position;
			}

			$position++;
		}

		throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
	}

	/**
	 * The position right after the quote that closes the string whose content starts at $position.
	 *
	 * @throws RlsApplyException When the answer ends inside the string.
	 */
	private static function findStringEnd(string $body, int $position, int $length): int
	{
		while ($position < $length)
		{
			$position += strcspn($body, '"\\', $position);
			if ($position >= $length)
			{
				break;
			}

			if ($body[$position] === '"')
			{
				return $position + 1;
			}

			// An escape takes the character after the backslash, a quote included.
			$position += 2;
		}

		throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
	}

	private static function formatKey(mixed $value): ?string
	{
		if (is_int($value))
		{
			return (string)$value;
		}

		if (is_string($value) && preg_match('/^-?\d+$/D', $value))
		{
			return $value;
		}

		return null;
	}
}
