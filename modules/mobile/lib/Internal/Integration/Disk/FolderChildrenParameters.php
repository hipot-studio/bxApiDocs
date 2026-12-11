<?php

namespace Bitrix\Mobile\Internal\Integration\Disk;

use Bitrix\Disk\Internals\ObjectTable;

/**
 * Keeps in the client filter and order of mobile.disk.folder.getchildren only own fields of a disk object
 * with plain operations: they share one ORM query with the rights check of the server.
 */
final class FolderChildrenParameters
{
	private const FILTER_OPERATIONS = ['', '!', '<', '<=', '>', '>=', '><', '!><', '?', '=', '!=', '%', '!%'];
	private const FILTER_FIELDS = [
		'ID',
		'NAME',
		'CODE',
		'STORAGE_ID',
		'TYPE',
		'PARENT_ID',
		'DELETED_TYPE',
		'CREATE_TIME',
		'UPDATE_TIME',
		'DELETE_TIME',
	];
	private const ORDER_FIELDS = [
		'ID',
		'NAME',
		'CODE',
		'TYPE',
		'SIZE',
		'CREATE_TIME',
		'UPDATE_TIME',
		'SYNC_UPDATE_TIME',
	];
	private const ORDER_DIRECTIONS = ['ASC', 'DESC'];
	private const TYPES = [
		'FOLDER' => ObjectTable::TYPE_FOLDER,
		'FILE' => ObjectTable::TYPE_FILE,
	];

	/**
	 * @return array<string, mixed>
	 */
	public static function sanitizeFilter(mixed $filter): array
	{
		if (!is_array($filter))
		{
			return [];
		}

		$result = [];
		foreach ($filter as $key => $value)
		{
			if (!is_string($key))
			{
				continue;
			}

			$key = mb_strtoupper($key);
			// The key is an operation prefix (everything before the first letter: "!", ">=", "%"...) and a field name
			if (
				!preg_match('/^(?<operation>[^A-Z]*)(?<field>.*)$/s', $key, $matches)
				|| !in_array($matches['operation'], self::FILTER_OPERATIONS, true)
				|| !in_array($matches['field'], self::FILTER_FIELDS, true)
			)
			{
				continue;
			}

			if ($matches['field'] === 'TYPE')
			{
				$value = is_array($value) ? array_map(self::mapType(...), $value) : self::mapType($value);
			}

			$result[$key] = $value;
		}

		return $result;
	}

	/**
	 * @return array<string, string>
	 */
	public static function sanitizeOrder(mixed $order): array
	{
		if (!is_array($order))
		{
			return [];
		}

		$result = [];
		foreach ($order as $key => $value)
		{
			if (is_int($key))
			{
				$field = $value;
				$direction = 'ASC';
			}
			else
			{
				$field = $key;
				$direction = is_string($value) ? mb_strtoupper($value) : null;
			}

			if (!is_string($field))
			{
				continue;
			}

			$field = mb_strtoupper($field);
			if (
				!in_array($field, self::ORDER_FIELDS, true)
				|| !in_array($direction, self::ORDER_DIRECTIONS, true)
			)
			{
				continue;
			}

			$result[$field] = $direction;
		}

		return $result;
	}

	private static function mapType(mixed $value): mixed
	{
		if (!is_string($value))
		{
			return $value;
		}

		return self::TYPES[mb_strtoupper($value)] ?? $value;
	}
}
