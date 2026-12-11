<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

/**
 * Union-find over one bucket, entirely in memory, with no database access of its own. Seeded with
 * the group ids the bucket's records already belong to, so records already sharing a group start
 * out as one component and the pair loop never rediscovers what is already stored.
 */
final class ComponentSet
{
	/** @var array<int, int> entity id => root entity id */
	private array $parent = [];
	/** @var array<int, int> root => number of members */
	private array $size = [];
	/** @var array<int, int[]> root => group identifiers the component already spans */
	private array $groupIds = [];
	/** @var array<int, true> roots changed in this bucket */
	private array $changed = [];

	/**
	 * @param int[] $entityIds
	 * @param array<int, int> $existingGroupIds entity id => group id
	 */
	public function __construct(array $entityIds, array $existingGroupIds)
	{
		foreach ($entityIds as $entityId)
		{
			$groupId = $existingGroupIds[$entityId] ?? null;

			$this->parent[$entityId] = $entityId;
			$this->size[$entityId] = 1;
			if ($groupId !== null)
			{
				$this->groupIds[$entityId] = [$groupId];
			}
		}

		// Records already sharing a group are already one component: seeding them here saves the
		// pair loop from rediscovering what is stored.
		$seen = [];
		foreach ($entityIds as $entityId)
		{
			$groupId = $existingGroupIds[$entityId] ?? null;
			if ($groupId === null)
			{
				continue;
			}

			if (isset($seen[$groupId]))
			{
				$this->link($this->find($seen[$groupId]), $this->find($entityId), false);
			}
			else
			{
				$seen[$groupId] = $entityId;
			}
		}
	}

	public function areTogether(int $left, int $right): bool
	{
		return $this->find($left) === $this->find($right);
	}

	public function union(int $left, int $right): void
	{
		$this->link($this->find($left), $this->find($right), true);
	}

	/** @return array<int, array{members: int[], groupIds: int[]}> */
	public function result(): array
	{
		$components = [];
		foreach ($this->parent as $entityId => $_)
		{
			$root = $this->find($entityId);
			if (!isset($this->changed[$root]))
			{
				continue;
			}

			$components[$root]['members'][] = $entityId;
			$components[$root]['groupIds'] = $this->groupIds[$root] ?? [];
		}

		return array_values($components);
	}

	private function find(int $entityId): int
	{
		while ($this->parent[$entityId] !== $entityId)
		{
			$this->parent[$entityId] = $this->parent[$this->parent[$entityId]];
			$entityId = $this->parent[$entityId];
		}

		return $entityId;
	}

	private function link(int $leftRoot, int $rightRoot, bool $isChange): void
	{
		if ($leftRoot === $rightRoot)
		{
			return;
		}

		[$target, $source] = $this->size[$leftRoot] >= $this->size[$rightRoot]
			? [$leftRoot, $rightRoot]
			: [$rightRoot, $leftRoot]
		;

		$this->parent[$source] = $target;
		$this->size[$target] += $this->size[$source];
		$sourceGroupIds = $this->groupIds[$source] ?? [];
		if ($sourceGroupIds !== [])
		{
			$this->groupIds[$target] = array_values(array_unique(array_merge(
				$this->groupIds[$target] ?? [],
				$sourceGroupIds,
			)));
		}
		if (isset($this->changed[$source]) || isset($this->changed[$target]) || $isChange)
		{
			$this->changed[$target] = true;
		}

		unset(
			$this->size[$source],
			$this->groupIds[$source],
			$this->changed[$source],
		);
	}
}

