<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\ArgumentException;

/**
 * A row the user moves to another place of the list ({@see MovableDataSource}).
 */
final class RowMove
{
	/** The most rows of a block a request may move at once. */
	public const MAX_IDS = 500;

	/** @var list<int|string> the rows moved together, in the order of the list; the moved row is one of them */
	public readonly array $ids;

	/**
	 * @param int|string|null $targetId the row of the same list the moved one goes next to; null for the start
	 *   of the list of its group or its parent
	 * @param string|null $groupFieldId the groupable field the rows are grouped by, null without a grouping
	 * @param string|null $groupKey the key of the group the row goes to ({@see Group::$key}), '' for the rows without
	 *   a value
	 * @param bool $tree the rows are a tree
	 * @param int|string|null $parentId the parent the row goes under in a tree, null for its top
	 * @param list<int|string> $ids the block of the selected rows moved with the row, in the order of the list;
	 *   none for the row alone
	 */
	public function __construct(
		public readonly int|string $id,
		public readonly int|string|null $targetId = null,
		public readonly RowMovePosition $position = RowMovePosition::After,
		public readonly ?string $groupFieldId = null,
		public readonly ?string $groupKey = null,
		public readonly bool $tree = false,
		public readonly int|string|null $parentId = null,
		array $ids = [],
	)
	{
		$this->ids = empty($ids) ? [$id] : array_values($ids);
	}

	/**
	 * Builds a move from client input: the group is accepted only for a groupable field of the schema,
	 * the parent only in a tree, and a row of the block may not go next to or under a row of the block.
	 *
	 * @throws ArgumentException
	 */
	public static function fromArray(array $data, FieldLookup $fields): self
	{
		$id = $data['id'] ?? null;
		if (!self::isId($id))
		{
			throw new ArgumentException('The row to move is not given', 'id');
		}

		$id = RowId::normalize($id);
		$ids = self::parseIds($data['ids'] ?? null, $id);
		$targetId = self::parseOptionalId($data['targetId'] ?? null, 'targetId');
		if ($targetId !== null && in_array($targetId, $ids, true))
		{
			throw new ArgumentException('A row cannot move next to itself', 'targetId');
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

		[$groupFieldId, $groupKey] = self::parseGroup($data['group'] ?? null, $fields);

		$tree = ValueNormalizer::parseFlag($data['tree'] ?? null) ?? false;
		$parentId = $tree ? self::parseOptionalId($data['parentId'] ?? null, 'parentId') : null;
		if ($parentId !== null && in_array($parentId, $ids, true))
		{
			throw new ArgumentException('A row cannot move under itself', 'parentId');
		}

		return new self($id, $targetId, $position, $groupFieldId, $groupKey, $tree, $parentId, $ids);
	}

	/**
	 * @return list<int|string> the block without repeats, the moved row alone for none
	 * @throws ArgumentException
	 */
	private static function parseIds(mixed $ids, int|string $id): array
	{
		if ($ids === null || $ids === [])
		{
			return [$id];
		}

		if (!is_array($ids) || count($ids) > self::MAX_IDS)
		{
			throw new ArgumentException('The block must be a list of at most ' . self::MAX_IDS . ' rows', 'ids');
		}

		$block = [];
		foreach ($ids as $blockId)
		{
			if (!self::isId($blockId))
			{
				throw new ArgumentException('Invalid row id', 'ids');
			}

			$blockId = RowId::normalize($blockId);
			if (!in_array($blockId, $block, true))
			{
				$block[] = $blockId;
			}
		}

		if (!in_array($id, $block, true))
		{
			throw new ArgumentException('The block does not contain the moved row', 'ids');
		}

		return $block;
	}

	/**
	 * @return array{0: string|null, 1: string|null} the id of the field and the key of the group
	 * @throws ArgumentException
	 */
	private static function parseGroup(mixed $group, FieldLookup $fields): array
	{
		if ($group === null)
		{
			return [null, null];
		}

		$columnId = is_array($group) ? ($group['columnId'] ?? null) : null;
		$field = is_string($columnId) ? $fields->getField($columnId) : null;
		if ($field === null || !$field->groupable)
		{
			throw new ArgumentException('Grouping by this column is not supported', 'group');
		}

		$key = $group['key'] ?? null;
		if (!is_string($key) && !is_int($key))
		{
			throw new ArgumentException('The group to move to is not given', 'group');
		}

		return [$field->id, (string)$key];
	}

	/**
	 * @throws ArgumentException
	 */
	private static function parseOptionalId(mixed $id, string $parameter): int|string|null
	{
		if ($id === null || $id === '')
		{
			return null;
		}

		if (!self::isId($id))
		{
			throw new ArgumentException('Invalid row id', $parameter);
		}

		return RowId::normalize($id);
	}

	private static function isId(mixed $id): bool
	{
		return is_int($id) || (is_string($id) && $id !== '');
	}
}
