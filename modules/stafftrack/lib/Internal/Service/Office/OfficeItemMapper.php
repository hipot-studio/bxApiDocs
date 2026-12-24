<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Access\Model\OfficeModel;
use Bitrix\StaffTrack\Access\OfficeAccessController;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Access\OfficeCustody;
use Bitrix\StaffTrack\Access\OfficeStewardship;
use Bitrix\StaffTrack\Dictionary\OfficeAccessRequestStatus;
use Bitrix\StaffTrack\Dictionary\OfficeManagerRelease;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\StructureViewAccess;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeEligibility;
use Bitrix\StaffTrack\Internal\Model\Office;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessListRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessRequestRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Item;
use Bitrix\StaffTrack\Provider\UserProvider;

/**
 * Turns a row of the office table into the office a client sees. The shape of the answer was released
 * before the storage of the office existed, so the mapping is fixed by that shape and not by the
 * columns.
 *
 * Photos come ready from {@see PhotoService} and the staff from {@see EmployeeService}: both are built
 * elsewhere, and a whole directory asks for what it needs once rather than office by office.
 *
 * A card and a directory carry different amounts of the staff: the card holds its first page, the
 * directory only the numbers. A page per office would cost a read of the records of the people per
 * office, and no client draws those names in a directory anyway.
 *
 * The card holds its page for the viewer {@see EmployeeListVisibility} lets in; anyone else is answered
 * with the numbers alone, as a directory is, and neither the staff nor their presence is assembled for
 * them. The card hands the rule the mode of its own row, so the rule does not read the office again.
 *
 * Only a card closed to its viewer tells them where their request to see the staff stands: none, pending
 * or rejected. An annulled request and a closed access read as none, since nothing keeps the viewer from
 * asking again. An open card and a directory carry no status, and the request is not read for them unless
 * the office manager of an office on request is told what he would keep.
 *
 * Whether the viewer may edit an office and manage the access to its staff is answered by the circle of
 * custody {@see OfficeCustody} - the same predicate the rules of editing and of managing the access stand
 * on, asked directly and not through the access controller and its events. The answer does not depend on
 * the office, so a directory asks it once before the offices are walked. Only the circle is told how many
 * requests wait for a decision: a card and a whole directory count them by one read, and for anyone else
 * nothing is counted and the count is null.
 *
 * Whether the viewer may delete an office is the answer of the rule of removal, asked through the access
 * controller for the office zero. It does not depend on the office either and is asked once per answer
 * the same way.
 *
 * On top of both, the office manager of an office may edit and delete that one {@see OfficeStewardship}.
 * The right is asked only of an office whose row names the viewer, with the office manager of the row, so
 * a directory of offices managed by others costs nothing more. The access to the staff stays with the
 * circle: the office manager does not manage it and is not told the count.
 */
class OfficeItemMapper
{
	private const NO_ACCESS_REQUEST = 'none';

	private PhotoService $photoService;
	private EmployeeService $employeeService;
	private EmployeeTabService $employeeTabService;
	private EmployeeListVisibility $employeeListVisibility;
	private OfficeEmployeeRepository $officeEmployeeRepository;
	private OfficeAccessRequestRepository $officeAccessRequestRepository;
	private OfficeAccessListRepository $officeAccessListRepository;

	/** @var array<int, OfficeStaffVisibility> office id => the mode of the row of the card being built */
	private array $modeOfCard = [];

	public function __construct()
	{
		$this->photoService = new PhotoService();
		$this->employeeService = new EmployeeService();
		$this->employeeTabService = new EmployeeTabService(
			employeeService: $this->employeeService,
			structureAccess: new StructureViewAccess(),
		);
		$this->employeeListVisibility = new EmployeeListVisibility();
		$this->officeEmployeeRepository = new OfficeEmployeeRepository();
		$this->officeAccessRequestRepository = new OfficeAccessRequestRepository();
		$this->officeAccessListRepository = new OfficeAccessListRepository();
	}

	/**
	 * @param Office[] $offices
	 */
	public function mapList(
		array $offices,
		int $viewerId,
		bool $withOfficeManagers = false,
		bool $withDescriptions = false,
	): Item\Collection\OfficeCollection
	{
		$officeIds = array_map(
			static fn (Office $office): int => (int)$office->getId(),
			$offices,
		);

		$photosByOffice = $this->loadPhotosByOfficeIds($officeIds);
		$countsByOffice = $this->loadEmployeeCountsByOfficeIds($officeIds);
		$isCustodian = $this->isCustodian($viewerId);
		$canDelete = $this->canDeleteOffices($viewerId);
		$pendingByOffice = $isCustodian ? $this->loadPendingAccessRequestCounts($officeIds) : [];
		$officeManagers = $withOfficeManagers
			? $this->loadOfficeManagers($this->collectOfficeManagerIds($offices))
			: []
		;

		return new Item\Collection\OfficeCollection(array_map(
			function (Office $office) use (
				$photosByOffice,
				$countsByOffice,
				$isCustodian,
				$canDelete,
				$pendingByOffice,
				$viewerId,
				$withOfficeManagers,
				$officeManagers,
				$withDescriptions,
			): Item\Office {
				$managesOffice = $this->isManagedByViewer($office, $viewerId);

				return $this->build(
					$office,
					$photosByOffice[(int)$office->getId()] ?? new Item\Collection\OfficePhotoCollection([]),
					$countsByOffice[(int)$office->getId()] ?? 0,
					null,
					$isCustodian || $managesOffice,
					$canDelete || $managesOffice,
					$withDescriptions ? (string)$office->getDescription() : null,
					carriesOfficeManager: $withOfficeManagers,
					officeManager: $officeManagers[(int)$office->getOfficeManagerId()] ?? null,
					isCustodian: $isCustodian,
					pendingAccessRequestCount: $isCustodian ? ($pendingByOffice[(int)$office->getId()] ?? 0) : null,
				);
			},
			$offices,
		));
	}

	public function map(Office $office, int $viewerId): Item\Office
	{
		$officeId = (int)$office->getId();
		$this->modeOfCard = [$officeId => $this->readStaffVisibility($office)];
		$storedManagerId = $office->getOfficeManagerId();
		$officeManagerId = $storedManagerId === null ? 0 : (int)$storedManagerId;
		$isCustodian = $this->isCustodian($viewerId);
		$managesOffice = $this->isManagedByViewer($office, $viewerId);

		$photos = $this->loadPhotos($officeId);
		$assignedCount = $this->loadEmployeeCount($officeId);
		$employees = null;
		$employeeTabs = null;
		if ($this->isEmployeeListVisibleTo($officeId, $viewerId))
		{
			[$employees, $employeeTabs] = $this->loadFirstPages($officeId, $viewerId);
		}
		$description = $office->getDescription();

		return $this->build(
			$office,
			$photos,
			$assignedCount,
			$employees,
			$isCustodian || $managesOffice,
			$this->canDeleteOffices($viewerId) || $managesOffice,
			$description === null ? '' : (string)$description,
			true,
			$officeManagerId > 0 ? $this->loadOfficeManager($officeManagerId) : null,
			$managesOffice ? $this->getReleaseOf($officeId, $viewerId, $isCustodian) : null,
			$employees === null ? $this->getAccessRequestStatus($officeId, $viewerId) : null,
			isCustodian: $isCustodian,
			pendingAccessRequestCount: $isCustodian
				? ($this->loadPendingAccessRequestCounts([$officeId])[$officeId] ?? 0)
				: null,
			employeeTabs: $employeeTabs,
			carriesEmployeeTabs: true,
		);
	}

	/**
	 * Asked about the card being built, the rule is handed the mode of its row and reads nothing more for the
	 * office. The mode travels beside the question rather than in it: the question keeps the two parameters
	 * the subclasses answer it by.
	 */
	protected function isEmployeeListVisibleTo(int $officeId, int $viewerId): bool
	{
		return $this->employeeListVisibility->isVisibleTo($officeId, $viewerId, $this->modeOfCard[$officeId] ?? null);
	}

	protected function isCustodian(int $viewerId): bool
	{
		return OfficeCustody::getInstance()->isMember($viewerId);
	}

	protected function canDeleteOffices(int $viewerId): bool
	{
		return OfficeAccessController::getInstance($viewerId)
			->check(OfficeAction::DELETE, OfficeModel::createFromId(0))
		;
	}

	protected function managesOffice(int $viewerId, int $officeId, int $officeManagerId): bool
	{
		return OfficeStewardship::getInstance()->isManagerOf($viewerId, $officeId, $officeManagerId);
	}

	/**
	 * An office manager who is no longer eligible is shown as none, the same way the right ignores him.
	 */
	protected function loadOfficeManager(int $userId): ?Item\OfficeManager
	{
		if (!OfficeStewardship::getInstance()->isEligible($userId))
		{
			return null;
		}

		foreach (UserProvider::getInstance()->getUsers([$userId]) as $user)
		{
			return new Item\OfficeManager(
				id: $user->id,
				name: $user->name,
				avatar: $user->avatar,
			);
		}

		return null;
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, Item\OfficeManager>
	 */
	protected function loadOfficeManagers(array $userIds): array
	{
		$eligibleIds = (new EmployeeEligibility())->filter($userIds);
		if ($eligibleIds === [])
		{
			return [];
		}

		$officeManagers = [];
		foreach (UserProvider::getInstance()->getNames($eligibleIds) as $userId => $name)
		{
			$officeManagers[$userId] = new Item\OfficeManager(
				id: $userId,
				name: $name,
				avatar: '',
			);
		}

		return $officeManagers;
	}

	protected function isAssignedTo(int $officeId, int $userId): bool
	{
		return ($this->officeEmployeeRepository->getOfficeIdsByUserIds([$userId])[$userId] ?? null) === $officeId;
	}

	protected function loadPhotos(int $officeId): Item\Collection\OfficePhotoCollection
	{
		return $this->photoService->getPhotos($officeId);
	}

	/**
	 * @param int[] $officeIds
	 * @return array<int, Item\Collection\OfficePhotoCollection>
	 */
	protected function loadPhotosByOfficeIds(array $officeIds): array
	{
		if ($officeIds === [])
		{
			return [];
		}

		return $this->photoService->getPhotosByOfficeIds($officeIds);
	}

	protected function loadEmployeeCount(int $officeId): int
	{
		return $this->employeeService->countByOfficeId($officeId);
	}

	/**
	 * @param int[] $officeIds
	 * @return array<int, int> office id => how many employees it has
	 */
	protected function loadEmployeeCountsByOfficeIds(array $officeIds): array
	{
		if ($officeIds === [])
		{
			return [];
		}

		return $this->employeeService->countByOfficeIds($officeIds);
	}

	/**
	 * @return int[]
	 */
	protected function loadFirstEmployeePageUserIds(int $officeId): array
	{
		return $this->employeeService->getFirstPageUserIds($officeId);
	}

	protected function loadEmployeeTabsLayout(int $officeId, int $viewerId): ?EmployeeTabsLayout
	{
		return $this->employeeTabService->layOutTabs($officeId, $viewerId);
	}

	/**
	 * @param int[] $userIds
	 */
	protected function buildEmployees(int $officeId, array $userIds): Item\Collection\OfficeEmployeeCollection
	{
		return $this->employeeService->buildPage($officeId, $userIds);
	}

	/**
	 * The flat first page and the first page of the first tab share their people, so the employees of both
	 * are built in one pass and handed back to each page in its own order.
	 *
	 * @return array{0: Item\Collection\OfficeEmployeeCollection, 1: ?Item\OfficeEmployeeTabs}
	 */
	private function loadFirstPages(int $officeId, int $viewerId): array
	{
		$flatUserIds = $this->loadFirstEmployeePageUserIds($officeId);
		$layout = $this->loadEmployeeTabsLayout($officeId, $viewerId);

		$userIds = array_values(array_unique([...$flatUserIds, ...($layout->firstPageUserIds ?? [])]));
		$employeesById = [];
		if ($userIds !== [])
		{
			foreach ($this->buildEmployees($officeId, $userIds) as $employee)
			{
				$employeesById[$employee->id] = $employee;
			}
		}

		return [
			$this->pickEmployees($employeesById, $flatUserIds),
			$layout?->toTabs($this->pickEmployees($employeesById, $layout->firstPageUserIds)),
		];
	}

	/**
	 * @param array<int, Item\OfficeEmployee> $employeesById
	 * @param int[] $userIds
	 */
	private function pickEmployees(array $employeesById, array $userIds): Item\Collection\OfficeEmployeeCollection
	{
		$employees = [];
		foreach ($userIds as $userId)
		{
			if (isset($employeesById[$userId]))
			{
				$employees[] = $employeesById[$userId];
			}
		}

		return new Item\Collection\OfficeEmployeeCollection($employees);
	}

	/**
	 * @param Office[] $offices
	 * @return int[]
	 */
	private function collectOfficeManagerIds(array $offices): array
	{
		$userIds = [];
		foreach ($offices as $office)
		{
			$userId = (int)$office->getOfficeManagerId();
			if ($userId > 0)
			{
				$userIds[$userId] = $userId;
			}
		}

		return array_values($userIds);
	}

	private function isManagedByViewer(Office $office, int $viewerId): bool
	{
		$storedManagerId = $office->getOfficeManagerId();
		$officeManagerId = $storedManagerId === null ? 0 : (int)$storedManagerId;

		return $officeManagerId > 0
			&& $officeManagerId === $viewerId
			&& $this->managesOffice($viewerId, (int)$office->getId(), $officeManagerId)
		;
	}

	/**
	 * What stays with the office manager once he gives the office up: the edit by the circle, or the staff the
	 * rule of visibility opens to him without the role - as to any employee in an office open to all, by his row
	 * of assignment or an access granted to him in an office on request - or nothing. The rule itself is not
	 * asked: while he holds the role, it opens the staff to him by the role.
	 */
	private function getReleaseOf(int $officeId, int $viewerId, bool $isCustodian): OfficeManagerRelease
	{
		if ($isCustodian)
		{
			return OfficeManagerRelease::KeepsEdit;
		}

		if (
			($this->modeOfCard[$officeId] ?? null) === OfficeStaffVisibility::ALL
			|| $this->isAssignedTo($officeId, $viewerId)
			|| $this->loadAccessRequestStatus($officeId, $viewerId) === OfficeAccessRequestStatus::APPROVED->value
		)
		{
			return OfficeManagerRelease::KeepsList;
		}

		return OfficeManagerRelease::LosesAll;
	}

	/**
	 * @return string the stored status of the viewer's request to the office, 'none' when there is none
	 */
	protected function loadAccessRequestStatus(int $officeId, int $viewerId): string
	{
		$request = $this->officeAccessRequestRepository->find($officeId, $viewerId);

		return $request === null ? self::NO_ACCESS_REQUEST : $request['status']->value;
	}

	/**
	 * @param int[] $officeIds
	 * @return array<int, int> office id => how many requests to see its staff wait for a decision
	 */
	protected function loadPendingAccessRequestCounts(array $officeIds): array
	{
		return $this->officeAccessListRepository->countPendingByOfficeIds($officeIds);
	}

	/**
	 * A grant stored after the visibility was read does not open this card, so it reads as no request.
	 */
	private function getAccessRequestStatus(int $officeId, int $viewerId): string
	{
		$status = $this->loadAccessRequestStatus($officeId, $viewerId);

		return match ($status)
		{
			OfficeAccessRequestStatus::PENDING->value, OfficeAccessRequestStatus::REJECTED->value => $status,
			default => self::NO_ACCESS_REQUEST,
		};
	}

	/**
	 * @param ?Item\Collection\OfficeEmployeeCollection $employees Null when the staff was not assembled.
	 * @param ?string $description Null for a directory, which does not carry it.
	 * @param bool $isCustodian Whether the viewer is of the circle, the one that manages the access to the staff.
	 */
	private function build(
		Office $office,
		Item\Collection\OfficePhotoCollection $photos,
		int $assignedCount,
		?Item\Collection\OfficeEmployeeCollection $employees,
		bool $canEdit,
		bool $canDelete,
		?string $description,
		bool $carriesOfficeManager = false,
		?Item\OfficeManager $officeManager = null,
		?OfficeManagerRelease $officeManagerRelease = null,
		?string $accessRequestStatus = null,
		bool $isCustodian = false,
		?int $pendingAccessRequestCount = null,
		?Item\OfficeEmployeeTabs $employeeTabs = null,
		bool $carriesEmployeeTabs = false,
	): Item\Office
	{
		return new Item\Office(
			id: (int)$office->getId(),
			title: (string)$office->getTitle(),
			address: $this->buildAddress($office),
			geoZoneRadius: (int)$office->getGeoRadius(),
			photos: $photos,
			assignedCount: $assignedCount,
			// Whether the list was assembled here: the rule of who may see it lives in
			// EmployeeListVisibility, and a card the rule closed carries no list, as a directory does not.
			isEmployeeListAvailable: $employees !== null,
			employees: $employees ?? new Item\Collection\OfficeEmployeeCollection([]),
			canEdit: $canEdit,
			workingHours: $this->buildWorkingHours($office),
			version: OfficeCardVersion::versionOf($office),
			canDelete: $canDelete,
			carriesOfficeManager: $carriesOfficeManager,
			officeManager: $officeManager,
			officeManagerRelease: $officeManagerRelease,
			accessRequestStatus: $accessRequestStatus,
			description: $description,
			staffVisibility: $this->readStaffVisibility($office),
			canManageAccess: $isCustodian,
			pendingAccessRequestCount: $pendingAccessRequestCount,
			employeeTabs: $employeeTabs,
			carriesEmployeeTabs: $carriesEmployeeTabs,
			workingDays: $this->buildWorkingDays($office),
		);
	}

	/**
	 * A stored value the dictionary does not know reads as the request mode, the narrower of the two.
	 */
	private function readStaffVisibility(Office $office): OfficeStaffVisibility
	{
		return OfficeStaffVisibility::tryFrom((string)$office->getStaffVisibility())
			?? OfficeStaffVisibility::REQUEST;
	}

	private function buildAddress(Office $office): Item\OfficeAddress
	{
		return new Item\OfficeAddress(
			value: $office->getAddress() ?? '',
			latitude: (float)$office->getLatitude(),
			longitude: (float)$office->getLongitude(),
		);
	}

	private function buildWorkingHours(Office $office): ?Item\OfficeWorkingHours
	{
		$from = $office->getWorkTimeFrom();
		$to = $office->getWorkTimeTo();

		return Item\OfficeWorkingHours::fromMinutes(
			$from === null ? null : (int)$from,
			$to === null ? null : (int)$to,
		);
	}

	/**
	 * @return int[]
	 */
	private function buildWorkingDays(Office $office): array
	{
		$mask = $office->getWorkDays();

		return OfficeWorkDays::toDays($mask === null ? null : (int)$mask);
	}
}
