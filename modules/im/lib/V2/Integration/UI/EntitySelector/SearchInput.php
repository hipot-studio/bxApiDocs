<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

use Bitrix\Im\V2\Result;

class SearchInput
{
	private const MAX_ENTITY_ID_LENGTH = 50;
	private const MAX_QUERY_LENGTH = 300;
	private const MAX_QUERY_WORDS = 100;
	private const MAX_QUERY_WORDS_LENGTH = 300;
	private const MAX_RECENT_ITEMS = 100;
	private const MAX_LITERALS = 50;
	private const MAX_LITERAL_LENGTH = 50;
	private const MAX_OPTION_STRING_LENGTH = 50;
	private const MAX_ID_LIST = 1000;
	private const MAX_UNKNOWN_ARRAY = 1000;
	private const MAX_RECENT_ITEM_ID_LENGTH = 50;
	private const MAX_RECENT_ITEM_ID = 2147483647;

	/**
	 * @return Result<array{id: ?string, rawOptions: ?array, fillRecentItems: mixed}|null>
	 */
	public function readEntity(mixed $dialog): Result
	{
		if ($dialog === null)
		{
			return $this->success(null);
		}

		if (!is_array($dialog))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		if (!array_key_exists('entities', $dialog) || $dialog['entities'] === null)
		{
			return $this->success([
				'id' => null,
				'rawOptions' => null,
				'fillRecentItems' => null,
			]);
		}

		$entities = $dialog['entities'];
		if (!is_array($entities))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		// A one-element list is key 0. A JSON object {"1": ...} arrives as key 1 and has no key 0.
		$hasSingleKey = count($entities) === 1
			&& (array_key_exists(0, $entities) || array_key_exists(1, $entities));
		if (!$hasSingleKey)
		{
			return $this->failure(SearchError::SEARCH_ENTITY_NOT_ALLOWED);
		}

		$item = array_key_exists(0, $entities) ? $entities[0] : $entities[1];
		if (!is_array($item))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		if (!array_key_exists('id', $item) || !is_string($item['id']) || $item['id'] === '')
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		if (mb_strlen($item['id']) > self::MAX_ENTITY_ID_LENGTH)
		{
			return $this->failure(SearchError::SEARCH_INPUT_TOO_LARGE);
		}

		$rawOptions = null;
		if (array_key_exists('options', $item) && $item['options'] !== null)
		{
			if (!is_array($item['options']))
			{
				return $this->failure(SearchError::SEARCH_INPUT_INVALID);
			}

			$rawOptions = $item['options'];
		}

		$fillRecentItems = null;
		if (array_key_exists('fillRecentItems', $item) && $item['fillRecentItems'] !== null)
		{
			$fillRecentItems = $item['fillRecentItems'];
		}

		return $this->success([
			'id' => $item['id'],
			'rawOptions' => $rawOptions,
			'fillRecentItems' => $fillRecentItems,
		]);
	}

	public function coerceOptions(AllowlistEntry $entry, mixed $options, mixed $fillRecentItems): Result
	{
		try
		{
			return $this->buildOptions($entry, $options, $fillRecentItems);
		}
		catch (\Throwable)
		{
			// The phrase stays static: exception text can repeat the caller's input.
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}
	}

	/**
	 * @return Result<array{query: ?string, words: ?list<string>}>
	 */
	public function readQuery(mixed $searchQuery): Result
	{
		if ($searchQuery === null)
		{
			return $this->success([
				'query' => null,
				'words' => null,
			]);
		}

		if (!is_array($searchQuery))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		$query = null;
		if (array_key_exists('query', $searchQuery) && $searchQuery['query'] !== null)
		{
			if (!is_string($searchQuery['query']))
			{
				return $this->failure(SearchError::SEARCH_INPUT_INVALID);
			}

			if (mb_strlen($searchQuery['query']) > self::MAX_QUERY_LENGTH)
			{
				return $this->failure(SearchError::SEARCH_INPUT_TOO_LARGE);
			}

			$query = $searchQuery['query'];
		}

		$words = $this->readQueryWords($searchQuery);
		if ($words instanceof Result)
		{
			return $words;
		}

		return $this->success([
			'query' => $query,
			'words' => $words,
		]);
	}

	/**
	 * @return Result<list<array{id: mixed, entityId: string}>|null>
	 */
	public function readRecentItems(mixed $recentItems): Result
	{
		if ($recentItems === null)
		{
			return $this->success(null);
		}

		if (!is_array($recentItems))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		if (count($recentItems) > self::MAX_RECENT_ITEMS)
		{
			return $this->failure(SearchError::SEARCH_INPUT_TOO_LARGE);
		}

		$items = [];
		foreach ($recentItems as $item)
		{
			if (
				!is_array($item)
				|| !array_key_exists('id', $item)
				|| !array_key_exists('entityId', $item)
				|| !is_string($item['entityId'])
			)
			{
				return $this->failure(SearchError::SEARCH_INPUT_INVALID);
			}

			$items[] = [
				'id' => $item['id'],
				'entityId' => $item['entityId'],
			];
		}

		return $this->success($items);
	}

	public function assertRecentItemId(mixed $id): Result
	{
		if (is_int($id))
		{
			if ($id < 1 || $id > self::MAX_RECENT_ITEM_ID)
			{
				return $this->failure(SearchError::SEARCH_INPUT_INVALID);
			}

			return $this->success($id);
		}

		if (!is_string($id) || mb_check_encoding($id, 'UTF-8') !== true)
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		$length = mb_strlen($id);
		if (
			$length < 1
			|| $length > self::MAX_RECENT_ITEM_ID_LENGTH
			|| $id === '0'
			|| str_starts_with($id, '-')
		)
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		if (preg_match('/\p{Cc}/u', $id) === 1)
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		if (preg_match('/\d+/', $id, $digits) === 1 && !$this->digitRunFits($digits[0]))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		return $this->success($id);
	}

	protected function parseDeclaredValue(string $kind, mixed $value): mixed
	{
		if ($kind === AllowlistEntry::KIND_BOOL)
		{
			$parsed = $this->boolToken($value);
			if ($parsed === null)
			{
				throw new \InvalidArgumentException('unexpected value');
			}

			return $parsed;
		}

		if ($kind === AllowlistEntry::KIND_POSITIVE_INT || $kind === AllowlistEntry::KIND_NON_NEGATIVE_INT)
		{
			return $this->intFromValue($value);
		}

		if ($kind === AllowlistEntry::KIND_STRING)
		{
			if (!is_string($value))
			{
				throw new \InvalidArgumentException('unexpected value');
			}

			return $value;
		}

		if ($kind === AllowlistEntry::KIND_LITERAL_LIST)
		{
			return $this->copyLiteralList($value);
		}

		if ($kind === AllowlistEntry::KIND_ID_LIST)
		{
			return $this->copyIdList($value);
		}

		throw new \InvalidArgumentException('unexpected value');
	}

	/**
	 * @return Result<array{options: array, fillRecentItems: ?bool}>
	 */
	private function buildOptions(AllowlistEntry $entry, mixed $options, mixed $fillRecentItems): Result
	{
		if ($options === null)
		{
			$options = [];
		}

		if (!is_array($options))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		$schema = $entry->schema();
		$normalized = [];
		foreach ($options as $name => $value)
		{
			$failed = $this->applyOption($entry, $schema, $name, $value, $normalized);
			if ($failed instanceof Result)
			{
				return $failed;
			}
		}

		$fill = null;
		if ($fillRecentItems !== null)
		{
			if (!$this->isBoolToken($fillRecentItems))
			{
				return $this->failure(SearchError::SEARCH_INPUT_INVALID);
			}

			$fill = $this->parseDeclaredValue(AllowlistEntry::KIND_BOOL, $fillRecentItems);
		}

		return $this->success([
			'options' => $normalized,
			'fillRecentItems' => $fill,
		]);
	}

	/**
	 * @param array<string, string> $schema
	 * @param array<mixed> $normalized
	 */
	private function applyOption(
		AllowlistEntry $entry,
		array $schema,
		mixed $name,
		mixed $value,
		array &$normalized,
	): ?Result
	{
		if (!is_string($name) || !array_key_exists($name, $schema))
		{
			if (is_array($value) && count($value) > self::MAX_UNKNOWN_ARRAY)
			{
				return $this->failure(SearchError::SEARCH_INPUT_TOO_LARGE);
			}

			$normalized[$name] = $value;

			return null;
		}

		if ($value === null || $value === '')
		{
			if ($name === SearchOptions::PARENT_ID_OPTION)
			{
				// SearchOptions keeps an explicit parentId null as the nesting frame.
				// '' is stored as null so it does not become the numeric root default.
				$normalized[$name] = null;
			}

			return null;
		}

		if (!$entry->accepts($name, $value))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		$kind = $schema[$name];
		if ($this->literalHasControlCharacter($name, $value))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		if ($this->optionExceedsLimit($kind, $value))
		{
			return $this->failure(SearchError::SEARCH_INPUT_TOO_LARGE);
		}

		$normalized[$name] = $this->parseDeclaredValue($kind, $value);

		return null;
	}

	private function literalHasControlCharacter(string $name, mixed $value): bool
	{
		$isChatTypeList = $name === SearchOptions::SEARCH_CHAT_TYPES_OPTION
			|| $name === SearchOptions::EXCLUDE_CHAT_TYPES_OPTION;
		if (!$isChatTypeList || !is_array($value))
		{
			return false;
		}

		foreach ($value as $item)
		{
			if (is_string($item) && preg_match('/\p{Cc}/u', $item) === 1)
			{
				return true;
			}
		}

		return false;
	}

	private function optionExceedsLimit(string $kind, mixed $value): bool
	{
		if ($kind === AllowlistEntry::KIND_STRING)
		{
			return is_string($value) && mb_strlen($value) > self::MAX_OPTION_STRING_LENGTH;
		}

		if ($kind === AllowlistEntry::KIND_LITERAL_LIST)
		{
			return $this->listExceedsLimit($value, self::MAX_LITERALS, self::MAX_LITERAL_LENGTH);
		}

		if ($kind === AllowlistEntry::KIND_ID_LIST)
		{
			return is_array($value) && count($value) > self::MAX_ID_LIST;
		}

		return false;
	}

	private function listExceedsLimit(mixed $value, int $maxCount, int $maxItemLength): bool
	{
		if (!is_array($value))
		{
			return false;
		}

		if (count($value) > $maxCount)
		{
			return true;
		}

		foreach ($value as $item)
		{
			if (is_string($item) && mb_strlen($item) > $maxItemLength)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<string>|null|Result
	 */
	private function readQueryWords(array $searchQuery): array|Result|null
	{
		if (!array_key_exists('queryWords', $searchQuery) || $searchQuery['queryWords'] === null)
		{
			return null;
		}

		$words = $searchQuery['queryWords'];
		if (!is_array($words) || !array_is_list($words))
		{
			return $this->failure(SearchError::SEARCH_INPUT_INVALID);
		}

		$total = 0;
		foreach ($words as $word)
		{
			if (!is_string($word))
			{
				return $this->failure(SearchError::SEARCH_INPUT_INVALID);
			}

			$total += mb_strlen($word);
		}

		if (count($words) > self::MAX_QUERY_WORDS || $total > self::MAX_QUERY_WORDS_LENGTH)
		{
			return $this->failure(SearchError::SEARCH_INPUT_TOO_LARGE);
		}

		return $words;
	}

	private function isBoolToken(mixed $value): bool
	{
		return $this->boolToken($value) !== null;
	}

	private function boolToken(mixed $value): ?bool
	{
		if ($value === true || $value === 1 || $value === '1' || $value === 'true')
		{
			return true;
		}

		if ($value === false || $value === 0 || $value === '0' || $value === 'false')
		{
			return false;
		}

		return null;
	}

	/**
	 * @return list<string>
	 */
	private function copyLiteralList(mixed $value): array
	{
		if (!is_array($value))
		{
			throw new \InvalidArgumentException('unexpected value');
		}

		$literals = [];
		foreach ($value as $item)
		{
			if (!is_string($item))
			{
				throw new \InvalidArgumentException('unexpected value');
			}

			$literals[] = $item;
		}

		return $literals;
	}

	/**
	 * @return list<int>
	 */
	private function copyIdList(mixed $value): array
	{
		if (!is_array($value))
		{
			throw new \InvalidArgumentException('unexpected value');
		}

		$ids = [];
		foreach ($value as $item)
		{
			if (is_int($item))
			{
				if ($item <= 0)
				{
					throw new \InvalidArgumentException('unexpected value');
				}

				$ids[] = $item;

				continue;
			}

			if (!is_string($item) || preg_match('/^[1-9]\d*$/', $item) !== 1)
			{
				throw new \InvalidArgumentException('unexpected value');
			}

			$ids[] = $this->intFromDecimal($item);
		}

		return $ids;
	}

	private function intFromValue(mixed $value): int
	{
		if (is_int($value))
		{
			return $value;
		}

		if (!is_string($value))
		{
			throw new \InvalidArgumentException('unexpected value');
		}

		return $this->intFromDecimal($value);
	}

	private function intFromDecimal(string $digits): int
	{
		$normalized = ltrim($digits, '0');
		if ($normalized === '')
		{
			return 0;
		}

		$max = (string)PHP_INT_MAX;
		$length = mb_strlen($normalized);
		$maxLength = mb_strlen($max);
		if ($length > $maxLength || ($length === $maxLength && strcmp($normalized, $max) > 0))
		{
			throw new \InvalidArgumentException('unexpected value');
		}

		return (int)$normalized;
	}

	/**
	 * The run is compared as a decimal string so a value past PHP_INT_MAX is not cast.
	 */
	private function digitRunFits(string $digits): bool
	{
		$normalized = ltrim($digits, '0');
		if ($normalized === '')
		{
			return true;
		}

		$max = (string)self::MAX_RECENT_ITEM_ID;
		$length = mb_strlen($normalized);
		$maxLength = mb_strlen($max);
		if ($length !== $maxLength)
		{
			return $length < $maxLength;
		}

		return strcmp($normalized, $max) <= 0;
	}

	private function success(mixed $value): Result
	{
		$result = new Result();
		$result->setResult($value);

		return $result;
	}

	private function failure(string $code): Result
	{
		$result = new Result();
		$result->addError(new SearchError($code));

		return $result;
	}
}
