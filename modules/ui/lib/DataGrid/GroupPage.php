<?php

namespace Bitrix\UI\DataGrid;

/**
 * A page of the groups of the rows, in the order of their values.
 */
final class GroupPage
{
	/**
	 * @param Group[] $groups
	 * @param int|null $totalCount the rows of all the groups
	 * @param bool|null $hasMore there are groups after these
	 */
	public function __construct(
		public readonly array $groups,
		public readonly ?int $totalCount = null,
		public readonly ?bool $hasMore = null,
	)
	{
	}

	/**
	 * The page of the groups of a query out of one more group than the page holds: the last one tells there are
	 * more of them.
	 *
	 * @param Group[] $groups
	 */
	public static function fromGroups(array $groups, Query $query, ?int $totalCount = null): self
	{
		$groups = array_values($groups);

		return new self(array_slice($groups, 0, $query->pageSize), $totalCount, count($groups) > $query->pageSize);
	}

	public function toArray(): array
	{
		$result = [
			'groups' => array_map(static fn(Group $group) => $group->toArray(), $this->groups),
		];

		if ($this->totalCount !== null)
		{
			$result['totalCount'] = $this->totalCount;
		}

		if ($this->hasMore !== null)
		{
			$result['hasMore'] = $this->hasMore;
		}

		return $result;
	}
}
