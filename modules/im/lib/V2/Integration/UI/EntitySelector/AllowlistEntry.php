<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

class AllowlistEntry
{
	public const KIND_BOOL = 'bool';
	public const KIND_POSITIVE_INT = 'positiveInt';
	public const KIND_NON_NEGATIVE_INT = 'nonNegativeInt';
	public const KIND_STRING = 'string';
	public const KIND_LITERAL_LIST = 'literalList';
	public const KIND_ID_LIST = 'idList';

	/**
	 * @param list<string> $entityFieldNames
	 * @param list<string> $dialogFieldNames
	 */
	public function __construct(
		private readonly string $entityId,
		private readonly string $providerClass,
		private readonly array $entityFieldNames,
		private readonly array $dialogFieldNames,
		private readonly string $context,
	)
	{
	}

	public function entityId(): string
	{
		return $this->entityId;
	}

	public function providerClass(): string
	{
		return $this->providerClass;
	}

	/**
	 * @return list<string>
	 */
	public function entityFieldNames(): array
	{
		return $this->entityFieldNames;
	}

	/**
	 * @return list<string>
	 */
	public function dialogFieldNames(): array
	{
		return $this->dialogFieldNames;
	}

	public function context(): string
	{
		return $this->context;
	}

	/**
	 * @return array<string, string>
	 */
	public function schema(): array
	{
		return [
			SearchOptions::SEARCH_FOLDER_ID_OPTION => self::KIND_NON_NEGATIVE_INT,
			SearchOptions::SEARCH_RECENT_SECTION_OPTION => self::KIND_STRING,
			SearchOptions::SEARCH_FOLDER_ELIGIBLE_OPTION => self::KIND_BOOL,
			SearchOptions::INCLUDE_ONLY_OPTION => self::KIND_LITERAL_LIST,
			SearchOptions::EXCLUDE_OPTION => self::KIND_LITERAL_LIST,
			SearchOptions::SEARCH_CHAT_TYPES_OPTION => self::KIND_LITERAL_LIST,
			SearchOptions::EXCLUDE_CHAT_TYPES_OPTION => self::KIND_LITERAL_LIST,
			SearchOptions::SEARCH_ALL_CHATS_OPTION => self::KIND_BOOL,
			SearchOptions::FILL_DIALOG_BY_RECENT_OPTION => self::KIND_BOOL,
			SearchOptions::PARENT_ID_OPTION => self::KIND_NON_NEGATIVE_INT,
			SearchOptions::WITH_CHAT_BY_USERS_OPTION => self::KIND_BOOL,
			SearchOptions::ONLY_WITH_MANAGE_MESSAGES_RIGHT_OPTION => self::KIND_BOOL,
			SearchOptions::ONLY_WITH_MANAGE_USERS_ADD_RIGHT_OPTION => self::KIND_BOOL,
			SearchOptions::ONLY_WITH_OWNER_RIGHT_OPTION => self::KIND_BOOL,
			SearchOptions::ONLY_WITH_NULL_ENTITY_TYPE_OPTION => self::KIND_BOOL,
			SearchOptions::EXCLUDE_IDS_OPTION => self::KIND_ID_LIST,
			SearchOptions::CONTEXT_CHAT_ID => self::KIND_POSITIVE_INT,
			SearchOptions::EXCLUDE_GUESTS_OPTION => self::KIND_BOOL,
			SearchOptions::EXCLUDE_CURRENT_USER_OPTION => self::KIND_BOOL,
			SearchOptions::MENTION_SEARCH_OPTION => self::KIND_BOOL,
		];
	}

	public function accepts(string $option, mixed $value): bool
	{
		$schema = $this->schema();
		if (!array_key_exists($option, $schema))
		{
			return false;
		}

		return $this->valueIsKind($value, $schema[$option]);
	}

	private function valueIsKind(mixed $value, string $kind): bool
	{
		if ($kind === self::KIND_BOOL)
		{
			return $this->isBoolValue($value);
		}

		if ($kind === self::KIND_POSITIVE_INT)
		{
			return $this->isPositiveIntValue($value);
		}

		if ($kind === self::KIND_NON_NEGATIVE_INT)
		{
			return $this->isNonNegativeIntValue($value);
		}

		if ($kind === self::KIND_STRING)
		{
			return is_string($value);
		}

		if ($kind === self::KIND_LITERAL_LIST)
		{
			return $this->isLiteralList($value);
		}

		if ($kind === self::KIND_ID_LIST)
		{
			return $this->isIdList($value);
		}

		return false;
	}

	private function isBoolValue(mixed $value): bool
	{
		if (is_bool($value))
		{
			return true;
		}

		if (is_int($value))
		{
			return $value === 0 || $value === 1;
		}

		return $value === 'true'
			|| $value === 'false'
			|| $value === '1'
			|| $value === '0';
	}

	private function isPositiveIntValue(mixed $value): bool
	{
		if (is_int($value))
		{
			return $value > 0;
		}

		if (!is_string($value))
		{
			return false;
		}

		return preg_match('/^[1-9]\d*$/', $value) === 1;
	}

	private function isNonNegativeIntValue(mixed $value): bool
	{
		if (is_int($value))
		{
			return $value >= 0;
		}

		if (!is_string($value))
		{
			return false;
		}

		return preg_match('/^\d+$/', $value) === 1;
	}

	private function isLiteralList(mixed $value): bool
	{
		if (!is_array($value))
		{
			return false;
		}

		foreach ($value as $item)
		{
			if (!is_string($item))
			{
				return false;
			}
		}

		return true;
	}

	private function isIdList(mixed $value): bool
	{
		if (!is_array($value))
		{
			return false;
		}

		foreach ($value as $item)
		{
			if (!$this->isPositiveIntValue($item))
			{
				return false;
			}
		}

		return true;
	}
}
