<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Internal\Integration\HumanResources\OfficeDepartmentReader;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\StructureViewAccess;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Item;

class EmployeeTabService
{
	private OfficeDepartmentReader $departmentReader;
	private ?DepartmentTitleComparator $comparator;
	private OfficeEmployeeRepository $repository;
	private EmployeeService $employeeService;
	private ?StructureViewAccess $structureAccess;

	public function __construct(
		?OfficeDepartmentReader $departmentReader = null,
		?DepartmentTitleComparator $comparator = null,
		?OfficeEmployeeRepository $repository = null,
		?EmployeeService $employeeService = null,
		?StructureViewAccess $structureAccess = null,
	)
	{
		$this->departmentReader = $departmentReader ?? new OfficeDepartmentReader();
		$this->comparator = $comparator;
		$this->repository = $repository ?? new OfficeEmployeeRepository();
		$this->employeeService = $employeeService ?? new EmployeeService();
		$this->structureAccess = $structureAccess;
	}

	public function buildTabs(int $officeId, int $viewerId): ?Item\OfficeEmployeeTabs
	{
		if (!$this->canViewStructure($viewerId))
		{
			return null;
		}

		$layout = $this->layOut($officeId, $viewerId);
		if ($layout === null || $layout === [])
		{
			return null;
		}

		$items = [];
		foreach ($layout as $departmentId => $tab)
		{
			$items[] = new Item\OfficeEmployeeTab(departmentId: $departmentId, title: $tab['title']);
		}

		$firstDepartmentId = $items[0]->departmentId;
		$page = $this->slicePage($officeId, $layout[$firstDepartmentId]['userIds'], 0);

		return new Item\OfficeEmployeeTabs(
			items: $items,
			firstPage: new Item\OfficeEmployeeTabPage(
				departmentId: $firstDepartmentId,
				employees: $page['employees'],
				nextAfterUserId: $page['nextAfterUserId'],
				hasMore: $page['hasMore'],
			),
		);
	}

	/**
	 * @return array{employees: Item\Collection\OfficeEmployeeCollection, nextAfterUserId: int, hasMore: bool}
	 */
	public function getTabPage(int $officeId, int $departmentId, int $afterUserId = 0, int $viewerId = 0): array
	{
		if (!$this->canViewStructure($viewerId))
		{
			return $this->emptyPage($afterUserId);
		}

		$userIds = $this->getDepartmentUserIds($officeId, $departmentId);
		if ($userIds === [])
		{
			return $this->emptyPage($afterUserId);
		}

		return $this->slicePage($officeId, $userIds, $afterUserId);
	}

	private function canViewStructure(int $viewerId): bool
	{
		if ($this->structureAccess === null)
		{
			return true;
		}

		try
		{
			return $this->structureAccess->canView($viewerId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * @return int[]
	 */
	private function getDepartmentUserIds(int $officeId, int $departmentId): array
	{
		if ($departmentId <= 0)
		{
			return [];
		}

		$staff = $this->repository->getWorkingUserIds($officeId);
		if ($staff === [])
		{
			return [];
		}

		try
		{
			$rootId = $this->departmentReader->getRootDepartmentId();
			if ($rootId === null)
			{
				return [];
			}

			if ($departmentId === $rootId)
			{
				$membership = $this->departmentReader->getDepartmentIdsByUserIds($staff);
				$userIds = $this->groupByDepartment($staff, $membership, $rootId)[$rootId] ?? [];
			}
			else
			{
				$membership = $this->departmentReader
					->withinDepartments([$departmentId])
					->getDepartmentIdsByUserIds($staff)
				;
				$userIds = $this->pickDepartmentMembers($staff, $membership, $departmentId);
			}
		}
		catch (\Throwable)
		{
			return [];
		}

		sort($userIds);

		return $userIds;
	}

	/**
	 * @param int[] $staff
	 * @param array<int, int[]> $membership
	 * @return int[]
	 */
	private function pickDepartmentMembers(array $staff, array $membership, int $departmentId): array
	{
		$userIds = [];
		foreach ($staff as $userId)
		{
			if (in_array($departmentId, $membership[$userId] ?? [], true))
			{
				$userIds[$userId] = $userId;
			}
		}

		return array_values($userIds);
	}

	/**
	 * @return array<int, array{title: string, userIds: int[]}>|null
	 */
	private function layOut(int $officeId, int $viewerId): ?array
	{
		$staff = $this->repository->getWorkingUserIds($officeId);
		if ($staff === [])
		{
			return null;
		}

		try
		{
			$askedUserIds = $viewerId > 0 ? array_values(array_unique([...$staff, $viewerId])) : $staff;
			$membership = $this->departmentReader->getDepartmentIdsByUserIds($askedUserIds);
			$rootId = $this->departmentReader->getRootDepartmentId();
			if ($rootId === null)
			{
				return null;
			}

			$userIdsByDepartment = $this->groupByDepartment($staff, $membership, $rootId);
			$titles = $this->departmentReader->getDepartmentTitles(array_keys($userIdsByDepartment));
		}
		catch (\Throwable)
		{
			return null;
		}

		$viewerDepartmentIds = array_flip($viewerId > 0 ? $membership[$viewerId] ?? [] : []);

		$layout = [];
		foreach ($userIdsByDepartment as $departmentId => $userIds)
		{
			if (!isset($titles[$departmentId]))
			{
				continue;
			}

			sort($userIds);
			$layout[$departmentId] = [
				'title' => $titles[$departmentId],
				'userIds' => $userIds,
				'isMine' => isset($viewerDepartmentIds[$departmentId]),
			];
		}

		uksort($layout, function (int $left, int $right) use ($layout): int {
			return ($layout[$right]['isMine'] <=> $layout[$left]['isMine'])
				?: $this->getComparator()->compare($layout[$left]['title'], $layout[$right]['title'])
				?: $left <=> $right
			;
		});

		return array_map(
			static fn (array $tab): array => ['title' => $tab['title'], 'userIds' => $tab['userIds']],
			$layout,
		);
	}

	private function getComparator(): DepartmentTitleComparator
	{
		return $this->comparator ??= DepartmentTitleComparatorFactory::create();
	}

	/**
	 * @param int[] $staff
	 * @param array<int, int[]> $membership
	 * @return array<int, int[]>
	 */
	private function groupByDepartment(array $staff, array $membership, int $rootId): array
	{
		$userIdsByDepartment = [];
		foreach ($staff as $userId)
		{
			$departmentIds = $membership[$userId] ?? [];
			if ($departmentIds === [])
			{
				$departmentIds = [$rootId];
			}

			foreach ($departmentIds as $departmentId)
			{
				$userIdsByDepartment[(int)$departmentId][$userId] = $userId;
			}
		}

		return array_map('array_values', $userIdsByDepartment);
	}

	/**
	 * @param int[] $userIds
	 * @return array{employees: Item\Collection\OfficeEmployeeCollection, nextAfterUserId: int, hasMore: bool}
	 */
	private function slicePage(int $officeId, array $userIds, int $afterUserId): array
	{
		$rest = array_values(array_filter($userIds, static fn (int $userId): bool => $userId > $afterUserId));
		$pageUserIds = array_slice($rest, 0, EmployeeService::PAGE_SIZE);
		if ($pageUserIds === [])
		{
			return $this->emptyPage($afterUserId);
		}

		return [
			'employees' => $this->employeeService->buildPage($officeId, $pageUserIds),
			'nextAfterUserId' => $pageUserIds[array_key_last($pageUserIds)],
			'hasMore' => count($rest) > EmployeeService::PAGE_SIZE,
		];
	}

	/**
	 * @return array{employees: Item\Collection\OfficeEmployeeCollection, nextAfterUserId: int, hasMore: bool}
	 */
	private function emptyPage(int $afterUserId): array
	{
		return [
			'employees' => new Item\Collection\OfficeEmployeeCollection([]),
			'nextAfterUserId' => $afterUserId,
			'hasMore' => false,
		];
	}
}
