<?php

namespace Bitrix\UI\DataGrid;

/**
 * A row the user starts in the grid: the values of its fields, checked by their types, the group it is added to and
 * the row it is a child of in the tree.
 */
final class Draft
{
	/**
	 * @param array<string, mixed> $values the values by the ids of the fields, normalized ({@see ValueNormalizer})
	 * @param string|null $groupFieldId the groupable field of the group, whose value the row takes from its key
	 * @param string|null $groupKey the key of the group ({@see Group::$key}), '' for the rows without a value
	 */
	public function __construct(
		public readonly array $values,
		public readonly ?string $groupFieldId = null,
		public readonly ?string $groupKey = null,
		public readonly int|string|null $parentId = null,
	)
	{
	}
}
