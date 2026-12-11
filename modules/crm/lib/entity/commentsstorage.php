<?php

namespace Bitrix\Crm\Entity;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Text\Emoji;

/**
 * @internal
 */
final class CommentsStorage
{
	private const CLASSIC_TABLES = [
		'b_crm_lead',
		'b_crm_deal',
		'b_crm_contact',
		'b_crm_company',
		'b_crm_quote',
	];

	private function __construct()
	{
	}

	/**
	 * Checks whether a classic COMMENTS column requires emoji storage encoding.
	 *
	 * @param string $tableName
	 * @param string $columnName
	 * @param Connection|null $connection
	 * @return bool
	 */
	public static function isEncodingRequired(
		string $tableName,
		string $columnName = 'COMMENTS',
		?Connection $connection = null,
	): bool
	{
		$connection ??= Application::getConnection();

		return $connection->getType() === 'mysql'
			&& in_array(strtolower($tableName), self::CLASSIC_TABLES, true)
			&& strtoupper($columnName) === 'COMMENTS'
			&& !$connection->isUtf8mb4($tableName, $columnName);
	}

	/**
	 * Encodes a comment only when its classic storage column cannot store four-byte characters.
	 *
	 * @param string|null $value
	 * @param string $tableName
	 * @param Connection|null $connection
	 * @return string|null
	 */
	public static function encode(?string $value, string $tableName, ?Connection $connection = null): ?string
	{
		if ($value === null || !self::isEncodingRequired($tableName, 'COMMENTS', $connection))
		{
			return $value;
		}

		return Emoji::encode($value);
	}

	/**
	 * Decodes a stored comment only when its classic storage column uses emoji encoding.
	 *
	 * @param string|null $value
	 * @param string $tableName
	 * @param Connection|null $connection
	 * @return string|null
	 */
	public static function decode(?string $value, string $tableName, ?Connection $connection = null): ?string
	{
		if ($value === null || !self::isEncodingRequired($tableName, 'COMMENTS', $connection))
		{
			return $value;
		}

		return Emoji::decode($value);
	}

	/**
	 * Replaces four-byte characters with spaces when the target is a MySQL utf8mb3 column.
	 *
	 * @param string $value
	 * @param string $tableName
	 * @param string $columnName
	 * @param Connection|null $connection
	 * @return string
	 */
	public static function prepareSearchContent(
		string $value,
		string $tableName,
		string $columnName = 'SEARCH_CONTENT',
		?Connection $connection = null,
	): string
	{
		$connection ??= Application::getConnection();
		if ($connection->getType() !== 'mysql' || $connection->isUtf8mb4($tableName, $columnName))
		{
			return $value;
		}

		return Emoji::replace($value, static fn(array $match): string => ' ') ?? $value;
	}
}
