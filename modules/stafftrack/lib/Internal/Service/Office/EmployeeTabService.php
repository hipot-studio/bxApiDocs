<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\OfficeDepartmentReader;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\StructureViewAccess;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Item;

/**
 * Tabs of the departments of an office and pages of a tab. The staff of the office never comes to PHP
 * whole: the departments are an aggregate over the staff subquery, a department page is a keyset page
 * of the structure, and the root page is a keyset page of the staff with a membership condition.
 */
class EmployeeTabService
{
	private const USER_ID_FIELD = 'USER_ID';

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
		$layout = $this->layOutTabs($officeId, $viewerId);
		if ($layout === null)
		{
			return null;
		}

		return $layout->toTabs($this->buildEmployees($officeId, $layout->firstPageUserIds));
	}

	/**
	 * The tabs and the identifiers of the first page of the first tab, without building the employees.
	 * Null is the flat mode: no right to the structure, no structure, no tab or a failure of the structure.
	 */
	public function layOutTabs(int $officeId, int $viewerId): ?EmployeeTabsLayout
	{
		if (!$this->canViewStructure($viewerId))
		{
			return null;
		}

		try
		{
			$rootId = $this->departmentReader->getRootDepartmentId();
			if ($rootId === null)
			{
				return null;
			}

			$items = $this->buildItems($officeId, $viewerId, $rootId);
			if ($items === [])
			{
				return null;
			}

			$firstDepartmentId = $items[0]->departmentId;
			$page = $this->readTabPageUserIds($officeId, $firstDepartmentId, $rootId, 0);
		}
		catch (\Throwable)
		{
			return null;
		}

		return new EmployeeTabsLayout(
			items: $items,
			firstDepartmentId: $firstDepartmentId,
			firstPageUserIds: $page['userIds'],
			nextAfterUserId: $page['nextAfterUserId'],
			hasMore: $page['hasMore'],
		);
	}

	/**
	 * @return array{employees: Item\Collection\OfficeEmployeeCollection, nextAfterUserId: int, hasMore: bool}
	 */
	public function getTabPage(int $officeId, int $departmentId, int $afterUserId = 0, int $viewerId = 0): array
	{
		if (!$this->canViewStructure($viewerId) || $departmentId <= 0)
		{
			return $this->emptyPage($afterUserId);
		}

		try
		{
			$rootId = $this->departmentReader->getRootDepartmentId();
			if ($rootId === null)
			{
				return $this->emptyPage($afterUserId);
			}

			$page = $this->readTabPageUserIds($officeId, $departmentId, $rootId, $afterUserId);
		}
		catch (\Throwable)
		{
			return $this->emptyPage($afterUserId);
		}

		if ($page['userIds'] === [])
		{
			return $this->emptyPage($afterUserId);
		}

		return [
			'employees' => $this->buildEmployees($officeId, $page['userIds']),
			'nextAfterUserId' => $page['nextAfterUserId'],
			'hasMore' => $page['hasMore'],
		];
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
	 * @return Item\OfficeEmployeeTab[] the viewer's departments first, then by title, then by id
	 */
	private function buildItems(int $officeId, int $viewerId, int $rootId): array
	{
		$departmentIds = $this->departmentReader->getDepartmentIdsWithMembers(
			$this->repository->getWorkingUserIdsQuery($officeId),
		);
		if (!in_array($rootId, $departmentIds, true) && $this->hasStaffWithoutDepartment($officeId))
		{
			$departmentIds[] = $rootId;
		}

		if ($departmentIds === [])
		{
			return [];
		}

		$titles = $this->departmentReader->getDepartmentTitles($departmentIds);
		$viewerDepartmentIds = $viewerId > 0
			? array_flip($this->departmentReader->getDepartmentIdsByUserIds([$viewerId])[$viewerId] ?? [])
			: []
		;

		$tabs = [];
		foreach ($departmentIds as $departmentId)
		{
			if (isset($titles[$departmentId]))
			{
				$tabs[$departmentId] = [
					'title' => $titles[$departmentId],
					'isMine' => isset($viewerDepartmentIds[$departmentId]),
				];
			}
		}

		uksort($tabs, function (int $left, int $right) use ($tabs): int {
			return ($tabs[$right]['isMine'] <=> $tabs[$left]['isMine'])
				?: $this->getComparator()->compare($tabs[$left]['title'], $tabs[$right]['title'])
				?: $left <=> $right
			;
		});

		$items = [];
		foreach ($tabs as $departmentId => $tab)
		{
			$items[] = new Item\OfficeEmployeeTab(departmentId: $departmentId, title: $tab['title']);
		}

		return $items;
	}

	private function hasStaffWithoutDepartment(int $officeId): bool
	{
		$page = $this->repository->getWorkingUserIdsPageWhere(
			$officeId,
			fn (Query $query): ConditionTree => $this->departmentReader->getNoDepartmentCondition(
				$query,
				self::USER_ID_FIELD,
			),
			0,
			1,
		);

		return $page['userIds'] !== [];
	}

	/**
	 * The root tab holds the direct members of the root and the staff without any department; any other
	 * tab holds the direct members of its department.
	 *
	 * @return array{userIds: int[], nextAfterUserId: int, hasMore: bool}
	 */
	private function readTabPageUserIds(int $officeId, int $departmentId, int $rootId, int $afterUserId): array
	{
		if ($departmentId === $rootId)
		{
			return $this->repository->getWorkingUserIdsPageWhere(
				$officeId,
				fn (Query $query): ConditionTree => $this->departmentReader->getRootTabCondition(
					$query,
					self::USER_ID_FIELD,
				),
				$afterUserId,
				EmployeeService::PAGE_SIZE,
			);
		}

		$userIds = $this->departmentReader->getDepartmentMemberIdsPage(
			$this->repository->getWorkingUserIdsQuery($officeId),
			$departmentId,
			$afterUserId,
			EmployeeService::PAGE_SIZE + 1,
		);
		$pageUserIds = array_slice($userIds, 0, EmployeeService::PAGE_SIZE);

		return [
			'userIds' => $pageUserIds,
			'nextAfterUserId' => $pageUserIds === [] ? $afterUserId : $pageUserIds[array_key_last($pageUserIds)],
			'hasMore' => count($userIds) > EmployeeService::PAGE_SIZE,
		];
	}

	/**
	 * @param int[] $userIds
	 */
	private function buildEmployees(int $officeId, array $userIds): Item\Collection\OfficeEmployeeCollection
	{
		if ($userIds === [])
		{
			return new Item\Collection\OfficeEmployeeCollection([]);
		}

		return $this->employeeService->buildPage($officeId, $userIds);
	}

	private function getComparator(): DepartmentTitleComparator
	{
		return $this->comparator ??= DepartmentTitleComparatorFactory::create();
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
