<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\ArgumentException;

/**
 * A group the user moves to another place among the groups of a field ({@see MovableGroupsDataSource}).
 */
final class GroupMove
{
	/**
	 * @param string $fieldId the groupable field the rows are grouped by
	 * @param string $key the key of the moved group ({@see Group::$key}), '' for the rows without a value
	 * @param string|null $targetKey the key of the group the moved one goes next to, null for the first place;
	 *   '' is the group of the rows without a value
	 */
	public function __construct(
		public readonly string $fieldId,
		public readonly string $key,
		public readonly ?string $targetKey = null,
		public readonly RowMovePosition $position = RowMovePosition::After,
	)
	{
	}

	/**
	 * Builds a move from client input: the field is a groupable one of the schema, and a group may not go
	 * next to itself. Only a missing or null neighbour means the first place: '' is the key of a group.
	 *
	 * @throws ArgumentException
	 */
	public static function fromArray(array $data, FieldLookup $fields): self
	{
		$columnId = $data['columnId'] ?? null;
		$field = is_string($columnId) ? $fields->getField($columnId) : null;
		if ($field === null || !$field->groupable)
		{
			throw new ArgumentException('Grouping by this column is not supported', 'columnId');
		}

		$key = $data['key'] ?? null;
		if (!self::isKey($key))
		{
			throw new ArgumentException('The group to move is not given', 'key');
		}

		$targetKey = $data['targetKey'] ?? null;
		if ($targetKey !== null && !self::isKey($targetKey))
		{
			throw new ArgumentException('Invalid group key', 'targetKey');
		}

		$key = (string)$key;
		$targetKey = $targetKey === null ? null : (string)$targetKey;
		if ($targetKey === $key)
		{
			throw new ArgumentException('A group cannot move next to itself', 'targetKey');
		}

		$position = $data['position'] ?? null;
		$position = match (true)
		{
			$position === null => RowMovePosition::After,
			is_string($position) => RowMovePosition::tryFrom($position),
			default => null,
		};
		if ($position === null)
		{
			throw new ArgumentException('Unknown move position', 'position');
		}

		return new self($field->id, $key, $targetKey, $position);
	}

	private static function isKey(mixed $key): bool
	{
		return is_string($key) || is_int($key);
	}
}
