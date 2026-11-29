<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Internal\Interface\DepartmentDirectoryInterface;

/**
 * Finds the departments a selection of employees takes in whole, so editing shows them as departments.
 */
class QuotaSelectionCoverage
{
	public function __construct(
		private readonly DepartmentDirectoryInterface $departmentDirectory,
	)
	{
	}

	/**
	 * @param int[] $userIds
	 * @return array{departments: list<array{id: int, includeNested: bool, name: string, userIds: int[]}>}
	 */
	public function describe(array $userIds): array
	{
		$selection = [];
		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$selection[$userId] = true;
			}
		}

		if ($selection === [] || !$this->departmentDirectory->isAvailable())
		{
			return ['departments' => []];
		}

		$names = [];
		foreach ($this->departmentDirectory->findDepartmentsByUserIds(array_keys($selection)) as $departments)
		{
			foreach ($departments as $department)
			{
				$names[(int)$department['id']] = (string)$department['name'];
			}
		}
		ksort($names);

		$covered = [];
		$absorbedIds = [];
		foreach ($names as $id => $name)
		{
			$memberIds = $this->findCoveredMemberIds($id, false, $selection);
			if ($memberIds === null)
			{
				continue;
			}

			$includeNested = false;
			$subtreeIds = $this->departmentDirectory->findSubtreeIds($id);
			if (count($subtreeIds) > 1)
			{
				$nestedMemberIds = $this->findCoveredMemberIds($id, true, $selection);
				if ($nestedMemberIds !== null)
				{
					$includeNested = true;
					$memberIds = $nestedMemberIds;
					foreach ($subtreeIds as $subtreeId)
					{
						if ((int)$subtreeId !== $id)
						{
							$absorbedIds[(int)$subtreeId] = true;
						}
					}
				}
			}

			$covered[$id] = [
				'id' => $id,
				'includeNested' => $includeNested,
				'name' => $name,
				'userIds' => $memberIds,
			];
		}

		return ['departments' => array_values(array_diff_key($covered, $absorbedIds))];
	}

	/**
	 * Reads one member more than the selection holds, so a larger department is turned down at once.
	 *
	 * @param array<int, true> $selection
	 * @return int[]|null Sorted member ids; null when the department has a member outside the selection or none.
	 */
	private function findCoveredMemberIds(int $departmentId, bool $includeNested, array $selection): ?array
	{
		$query = $this->departmentDirectory->buildMemberIdQuery([
			['id' => $departmentId, 'includeNested' => $includeNested],
		]);
		if ($query === null)
		{
			return null;
		}

		$rows = $query
			->setOrder(['ID' => 'ASC'])
			->setLimit(count($selection) + 1)
			->fetchAll()
		;

		$memberIds = [];
		foreach ($rows as $row)
		{
			$memberId = (int)$row['ID'];
			if (!isset($selection[$memberId]))
			{
				return null;
			}
			$memberIds[$memberId] = $memberId;
		}

		return $memberIds === [] ? null : array_values($memberIds);
	}
}
