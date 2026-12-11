<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

final class DiskValueParser
{
	private static array $requestCache = [];

	public static function parseCached(string $value): DiskValueParseResult
	{
		if (!isset(self::$requestCache[$value]))
		{
			if (count(self::$requestCache) >= 512)
			{
				self::$requestCache = [];
			}
			self::$requestCache[$value] = (new self())->parse($value);
		}

		return self::$requestCache[$value];
	}

	public function parse(string $value): DiskValueParseResult
	{
		$nodes = [];
		$uniqueFileIds = [];
		$seenFileIds = [];
		$invalidFragments = [];
		$valueLength = strlen($value);
		$cursor = 0;

		while (($offset = strpos($value, '[', $cursor)) !== false)
		{
			$cursor = $offset + 1;
			$attributesOffset = $this->getDiskTagAttributesOffset($value, $offset, $valueLength);
			if ($attributesOffset === null)
			{
				continue;
			}

			$endOffset = strpos($value, ']', $attributesOffset);
			if ($endOffset === false)
			{
				$invalidFragments[] = $this->invalidFragment($offset, $valueLength, 'unclosed-tag');

				break;
			}

			$cursor = $endOffset + 1;
			$parsed = $this->parseAttributes($value, $attributesOffset, $endOffset);
			if (isset($parsed['reason']))
			{
				$invalidFragments[] = $this->invalidFragment($offset, $cursor, $parsed['reason']);

				continue;
			}

			$node = new DiskValueNode(
				$parsed['id'],
				$parsed['width'],
				$parsed['height'],
				$offset,
				$cursor - $offset,
				$parsed['idOffset'],
				$parsed['idLength'],
			);
			$nodes[] = $node;

			if (!isset($seenFileIds[$node->fileId]))
			{
				$seenFileIds[$node->fileId] = true;
				$uniqueFileIds[] = $node->fileId;
			}
		}

		return new DiskValueParseResult($value, $nodes, $uniqueFileIds, $invalidFragments);
	}

	private function getDiskTagAttributesOffset(string $value, int $offset, int $valueLength): ?int
	{
		if ($offset + 5 > $valueLength || substr_compare($value, 'disk', $offset + 1, 4, true) !== 0)
		{
			return null;
		}

		$cursor = $offset + 5;
		if ($cursor >= $valueLength || !$this->isWhitespace($value[$cursor]))
		{
			return null;
		}
		$this->skipWhitespace($value, $cursor, $valueLength);
		if ($cursor + 4 <= $valueLength && substr_compare($value, 'file', $cursor, 4, true) === 0)
		{
			$cursor += 4;
		}
		if ($cursor < $valueLength && $value[$cursor] !== ']' && !$this->isWhitespace($value[$cursor]))
		{
			return $cursor;
		}

		return $cursor;
	}

	private function parseAttributes(string $value, int $offset, int $endOffset): array
	{
		$attributes = [];
		$positions = [];
		$cursor = $offset;

		while (true)
		{
			$this->skipWhitespace($value, $cursor, $endOffset);
			if ($cursor === $endOffset)
			{
				break;
			}

			$nameStart = $cursor;
			while ($cursor < $endOffset && $this->isAsciiLetter($value[$cursor]))
			{
				$cursor++;
			}
			$name = strtolower(substr($value, $nameStart, $cursor - $nameStart));
			if (!in_array($name, ['id', 'width', 'height'], true))
			{
				return ['reason' => $name === '' ? 'malformed-attribute' : 'unsupported-attribute'];
			}
			if (array_key_exists($name, $attributes))
			{
				return ['reason' => 'duplicate-attribute'];
			}

			$this->skipWhitespace($value, $cursor, $endOffset);
			if ($cursor === $endOffset || $value[$cursor] !== '=')
			{
				return ['reason' => 'missing-equals'];
			}
			$cursor++;
			$this->skipWhitespace($value, $cursor, $endOffset);

			$valueStart = $cursor;
			$isNew = $name === 'id' && strtolower($value[$cursor] ?? '') === 'n';
			if ($isNew)
			{
				$cursor++;
			}
			$numberStart = $cursor;
			while ($cursor < $endOffset && $value[$cursor] >= '0' && $value[$cursor] <= '9')
			{
				$cursor++;
			}
			if ($numberStart === $cursor || ($cursor < $endOffset && !$this->isWhitespace($value[$cursor])))
			{
				return ['reason' => 'invalid-attribute-value'];
			}

			$number = $this->parsePositiveInteger($value, $numberStart, $cursor);
			if ($number === null)
			{
				return ['reason' => 'invalid-attribute-value'];
			}

			$attributes[$name] = $name === 'id' ? ($isNew ? 'n' : '') . $number : $number;
			$positions[$name] = [$valueStart, $cursor - $valueStart];
		}

		if (!isset($attributes['id']))
		{
			return ['reason' => 'missing-id'];
		}

		return [
			'id' => $attributes['id'],
			'width' => $attributes['width'] ?? null,
			'height' => $attributes['height'] ?? null,
			'idOffset' => $positions['id'][0],
			'idLength' => $positions['id'][1],
		];
	}

	private function parsePositiveInteger(string $value, int $offset, int $endOffset): ?int
	{
		$number = 0;
		for ($cursor = $offset; $cursor < $endOffset; $cursor++)
		{
			$digit = ord($value[$cursor]) - 48;
			if ($number > intdiv(PHP_INT_MAX - $digit, 10))
			{
				return null;
			}
			$number = $number * 10 + $digit;
		}

		return $number > 0 ? $number : null;
	}

	private function skipWhitespace(string $value, int &$cursor, int $endOffset): void
	{
		while ($cursor < $endOffset && $this->isWhitespace($value[$cursor]))
		{
			$cursor++;
		}
	}

	private function isWhitespace(string $character): bool
	{
		return $character === ' ' || $character === "\t" || $character === "\r" || $character === "\n";
	}

	private function isAsciiLetter(string $character): bool
	{
		return ($character >= 'a' && $character <= 'z') || ($character >= 'A' && $character <= 'Z');
	}

	private function invalidFragment(int $offset, int $endOffset, string $reason): array
	{
		return [
			'offset' => $offset,
			'length' => $endOffset - $offset,
			'reason' => $reason,
		];
	}
}
