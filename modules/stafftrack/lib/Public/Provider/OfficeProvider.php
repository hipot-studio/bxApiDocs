<?php

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\Model\OfficeModel;
use Bitrix\StaffTrack\Access\OfficeAccessController;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Access\OfficeCustody;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\StructureViewAccess;
use Bitrix\StaffTrack\Internal\Integration\Location\MapSourceAvailability;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\EmployeeListVisibility;
use Bitrix\StaffTrack\Internal\Service\Office\EmployeeSearchService;
use Bitrix\StaffTrack\Internal\Service\Office\EmployeeService;
use Bitrix\StaffTrack\Internal\Service\Office\EmployeeTabService;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeItemMapper;
use Bitrix\StaffTrack\Item\Collection\OfficeCollection;
use Bitrix\StaffTrack\Item\Collection\OfficeEmployeeCollection;
use Bitrix\StaffTrack\Item\EmployeeSearchResult;
use Bitrix\StaffTrack\Item\Office;

/**
 * Every reading takes the viewer it is done for: the staff of an office is shown by name to the viewer
 * {@see EmployeeListVisibility} lets in and to nobody else, so no reading of it goes without one.
 */
class OfficeProvider
{
	private OfficeRepository $officeRepository;
	private OfficeItemMapper $officeItemMapper;
	private EmployeeService $employeeService;
	private EmployeeListVisibility $employeeListVisibility;

	public function __construct()
	{
		$this->officeRepository = new OfficeRepository();
		$this->officeItemMapper = new OfficeItemMapper();
		$this->employeeService = new EmployeeService();
		$this->employeeListVisibility = new EmployeeListVisibility();
	}

	public function getList(int $viewerId): OfficeCollection
	{
		return $this->officeItemMapper->mapList($this->officeRepository->getList(), $viewerId);
	}

	public function getPage(int $viewerId, int $limit, int $offset, string $titleQuery = ''): OfficeCollection
	{
		return $this->officeItemMapper->mapList(
			$this->officeRepository->getPage($limit, $offset, trim($titleQuery)),
			$viewerId,
			withOfficeManagers: true,
			withDescriptions: true,
		);
	}

	public function getById(int $officeId, int $viewerId): ?Office
	{
		$office = $this->officeRepository->getById($officeId);
		if ($office === null)
		{
			return null;
		}

		return $this->officeItemMapper->map($office, $viewerId);
	}

	public function getSummaryById(int $officeId, int $viewerId): ?Office
	{
		$office = $this->officeRepository->getById($officeId);
		if ($office === null)
		{
			return null;
		}

		$offices = $this->officeItemMapper->mapList(
			[$office],
			$viewerId,
			withOfficeManagers: true,
			withDescriptions: true,
		);
		foreach ($offices as $item)
		{
			return $item;
		}

		return null;
	}

	public function exists(int $officeId): bool
	{
		return $this->officeRepository->getById($officeId) !== null;
	}

	/**
	 * A page of the staff of an office, continued by the cursor the previous one gave out; zero starts
	 * the list. The card of the office is not built along the way - the links of its photos are reached
	 * for in the disk, and no name on this page needs them.
	 *
	 * A viewer the rule of visibility does not let in is refused with the code of access, and the page
	 * is not read for them. A query narrows the page by name and is refused the same way.
	 *
	 * @return Result data: array{
	 *     employees: OfficeEmployeeCollection,
	 *     nextAfterUserId: int,
	 *     hasMore: bool,
	 * }
	 */
	public function getEmployeesPage(
		int $officeId,
		int $viewerId,
		int $afterUserId = 0,
		string $query = '',
		int $departmentId = 0,
	): Result
	{
		$result = new Result();

		if (!$this->employeeListVisibility->isVisibleTo($officeId, $viewerId))
		{
			return $result->addError(
				new Error('Access to the staff of the office denied', OfficeErrorCode::ACCESS_DENIED),
			);
		}

		if ($departmentId > 0)
		{
			return $result->setData(
				$this->getEmployeeTabService()->getTabPage($officeId, $departmentId, $afterUserId, $viewerId),
			);
		}

		return $result->setData($this->employeeService->getPage($officeId, $afterUserId, $query));
	}

	/**
	 * @param int[] $officeIds
	 * @return array<int, OfficeEmployeeCollection>
	 */
	public function getPlateEmployees(array $officeIds, int $viewerId, int $limit): array
	{
		return $this->employeeService->getFirstEmployeesOfOffices(
			$this->employeeListVisibility->filterVisible($officeIds, $viewerId),
			$limit,
		);
	}

	public function getUnassignedEmployeesPage(int $viewerId, int $afterUserId = 0): Result
	{
		$result = new Result();

		if (!$this->getOfficeCustody()->isMember($viewerId))
		{
			return $result->addError(
				new Error('Access to the employees without an office denied', OfficeErrorCode::ACCESS_DENIED),
			);
		}

		return $result->setData($this->getEmployeeService()->getUnassignedPage(max(0, $afterUserId)));
	}

	public function hasUnassignedEmployees(int $viewerId): bool
	{
		return $this->getOfficeCustody()->isMember($viewerId)
			&& $this->getEmployeeService()->hasUnassigned()
		;
	}

	public function getUnassignedEmployeesCount(int $viewerId): int
	{
		return $this->getOfficeCustody()->isMember($viewerId)
			? $this->getEmployeeService()->countUnassigned()
			: 0
		;
	}

	public function searchEmployees(string $query, int $viewerId): EmployeeSearchResult
	{
		return $this->getEmployeeSearchService()->search($query, $viewerId);
	}

	/**
	 * Whether the viewer may add an office: the circle of custody and a map to place the office on, both
	 * of them required. Asked apart from the directory, so that the answer does not depend on what the
	 * directory holds.
	 *
	 * The circle goes first because it is the cheaper of the two - its verdict is remembered per user for
	 * the request - and because a viewer outside it is refused whatever the portal has selected.
	 */
	public function canCreateOffice(int $userId): bool
	{
		return $this->getOfficeCustody()->isMember($userId)
			&& $this->getMapSourceAvailability()->isConfigured()
		;
	}

	public function canCreateOfficeByCoordinates(int $userId): bool
	{
		return $this->getOfficeCustody()->isMember($userId);
	}

	public function canUpdateOffice(int $userId, int $officeId): bool
	{
		return OfficeAccessController::getInstance($userId)
			->check(OfficeAction::UPDATE, OfficeModel::createFromId($officeId))
		;
	}

	public function canDeleteOffice(int $userId, int $officeId): bool
	{
		return OfficeAccessController::getInstance($userId)
			->check(OfficeAction::DELETE, OfficeModel::createFromId($officeId))
		;
	}

	public function canManageOfficeAccess(int $userId, int $officeId): bool
	{
		return OfficeAccessController::getInstance($userId)
			->check(OfficeAction::MANAGE_ACCESS, OfficeModel::createFromId($officeId))
		;
	}

	public function canViewOfficeEmployees(int $userId, int $officeId): bool
	{
		return $this->employeeListVisibility->isVisibleTo($officeId, $userId);
	}

	protected function getOfficeCustody(): OfficeCustody
	{
		return OfficeCustody::getInstance();
	}

	protected function getMapSourceAvailability(): MapSourceAvailability
	{
		return new MapSourceAvailability();
	}

	protected function getEmployeeService(): EmployeeService
	{
		return $this->employeeService;
	}

	protected function getEmployeeTabService(): EmployeeTabService
	{
		return new EmployeeTabService(structureAccess: new StructureViewAccess());
	}

	protected function getEmployeeSearchService(): EmployeeSearchService
	{
		return new EmployeeSearchService();
	}
}
