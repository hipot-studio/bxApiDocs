<?php

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\Model\OfficeModel;
use Bitrix\StaffTrack\Access\OfficeAccessController;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Dictionary\OfficeAccessGrantMethod;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\UserDepartmentGateway;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessListRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\AccessRequest\AccessBulkActions;
use Bitrix\StaffTrack\Internal\Service\Office\AccessRequest\OfficeSightResolver;
use Bitrix\StaffTrack\Item\OfficeAccessState;
use Bitrix\StaffTrack\Item\User;
use Bitrix\StaffTrack\Provider\UserProvider;

/**
 * The screen of access to the staff of an office: its state ({@see OfficeAccessState}) and the further pages of
 * its accesses, for the people who manage the access. A reader outside that circle is refused before anything is
 * read.
 *
 * The state takes a number of queries that does not grow with the lists: the people, their departments, the
 * authors of the accesses and who among the people sees the staff anyway are each read for a whole list at once.
 * The one exception is the edit of the whole structure, which the structure answers one person at a time
 * ({@see OfficeSightResolver}).
 */
class OfficeAccessProvider
{
	public const SELECTION_STATUS_REQUEST = 'request';
	public const SELECTION_STATUS_GRANTED = 'granted';
	public const SELECTION_LIMIT = 5000;
	public const GRANTS_PAGE_LIMIT = OfficeAccessListRepository::GRANTS_PAGE_LIMIT;
	public const BULK_APPROVE = AccessBulkActions::APPROVE;
	public const BULK_REJECT = AccessBulkActions::REJECT;
	public const BULK_REVOKE = AccessBulkActions::REVOKE;

	private OfficeRepository $officeRepository;
	private OfficeEmployeeRepository $employeeRepository;
	private OfficeAccessListRepository $accessListRepository;
	private UserDepartmentGateway $userDepartmentGateway;
	private OfficeSightResolver $sightResolver;

	public function __construct(
		?OfficeRepository $officeRepository = null,
		?OfficeEmployeeRepository $employeeRepository = null,
		?OfficeAccessListRepository $accessListRepository = null,
		?UserDepartmentGateway $userDepartmentGateway = null,
		?OfficeSightResolver $sightResolver = null,
	)
	{
		$this->officeRepository = $officeRepository ?? new OfficeRepository();
		$this->employeeRepository = $employeeRepository ?? new OfficeEmployeeRepository();
		$this->accessListRepository = $accessListRepository ?? new OfficeAccessListRepository();
		$this->userDepartmentGateway = $userDepartmentGateway ?? new UserDepartmentGateway();
		$this->sightResolver = $sightResolver ?? new OfficeSightResolver($this->employeeRepository);
	}

	/**
	 * @return Result data of a success: array{state: array} - the state as {@see OfficeAccessState::toArray()}
	 *     gives it
	 */
	public function getState(int $officeId, int $viewerId): Result
	{
		$result = new Result();

		if (!$this->canManageAccess($viewerId, $officeId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$state = $this->readState($officeId, $viewerId);
		if ($state === null)
		{
			return $result->addError($this->getNotFoundError());
		}

		return $result->setData(['state' => $state->toArray()]);
	}

	/**
	 * The state with no question about the right, for a command that has asked it already and answers with the
	 * state it leaves.
	 *
	 * @return OfficeAccessState|null null for an office that is not in the directory
	 */
	public function readState(int $officeId, int $viewerId): ?OfficeAccessState
	{
		$office = $this->officeRepository->getById($officeId);
		if ($office === null)
		{
			return null;
		}

		$staffVisibility = OfficeStaffVisibility::tryFrom((string)$office->getStaffVisibility())
			?? OfficeStaffVisibility::REQUEST;

		$pending = [];
		$page = ['items' => [], 'cursor' => null];
		if ($staffVisibility === OfficeStaffVisibility::REQUEST)
		{
			$pending = $this->accessListRepository->findPending($officeId);
			$page = $this->accessListRepository->findGrantsPage($officeId, null, '');
		}

		$users = $this->loadUsers([...array_column($pending, 'userId'), ...array_column($page['items'], 'userId')]);

		return new OfficeAccessState(
			officeId: $officeId,
			officeTitle: (string)$office->getTitle(),
			staffVisibility: $staffVisibility,
			assignedCount: $this->employeeRepository->countByOfficeId($officeId),
			requests: $this->buildRequests($pending, $users, $viewerId),
			requestsCount: $staffVisibility === OfficeStaffVisibility::REQUEST
				? ($this->accessListRepository->countPendingByOfficeIds([$officeId])[$officeId] ?? 0)
				: 0,
			grants: $this->buildGrants($officeId, $page['items'], $users),
			grantsCursor: $page['cursor'],
			grantsCount: $this->accessListRepository->countGrants($officeId),
		);
	}

	/**
	 * A page of the accesses past the cursor of the previous one, found by the query when there is one. An office
	 * open to everyone lists no accesses, so its page is empty.
	 *
	 * @param array{decidedAt: int, id: int}|null $after null starts the list
	 * @return Result data of a success: array{items: array, cursor: array{decidedAt: int, id: int}|null} - the rows
	 *     as {@see OfficeAccessState::$grants} holds them and where the next page starts, null when there is none
	 */
	public function getGrantsPage(int $officeId, int $viewerId, string $query, ?array $after): Result
	{
		$result = new Result();

		if (!$this->canManageAccess($viewerId, $officeId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$staffVisibility = $this->officeRepository->getStaffVisibilityByIds([$officeId])[$officeId] ?? null;
		if ($staffVisibility === null)
		{
			return $result->addError($this->getNotFoundError());
		}

		if ($staffVisibility === OfficeStaffVisibility::ALL)
		{
			return $result->setData(['items' => [], 'cursor' => null]);
		}

		$page = $this->accessListRepository->findGrantsPage($officeId, $after, $query);
		$users = $this->loadUsers(array_column($page['items'], 'userId'));

		return $result->setData([
			'items' => $this->withBulkActions(
				$this->buildGrants($officeId, $page['items'], $users),
				static fn (): array => AccessBulkActions::forGrant(),
			),
			'cursor' => $page['cursor'],
		]);
	}

	public function getSummary(int $officeId, int $viewerId): Result
	{
		$result = new Result();

		if (!$this->canManageAccess($viewerId, $officeId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$office = $this->officeRepository->getById($officeId);
		if ($office === null)
		{
			return $result->addError($this->getNotFoundError());
		}

		$staffVisibility = OfficeStaffVisibility::tryFrom((string)$office->getStaffVisibility())
			?? OfficeStaffVisibility::REQUEST;
		$isRequestMode = $staffVisibility === OfficeStaffVisibility::REQUEST;

		return $result->setData([
			'officeTitle' => (string)$office->getTitle(),
			'staffVisibility' => $staffVisibility->value,
			'assignedCount' => $this->employeeRepository->countByOfficeId($officeId),
			'requestsCount' => $isRequestMode
				? ($this->accessListRepository->countPendingByOfficeIds([$officeId])[$officeId] ?? 0)
				: 0,
			'grantsCount' => $this->accessListRepository->countGrants($officeId),
		]);
	}

	public function getRequestsPreview(int $officeId, int $viewerId, int $limit): Result
	{
		$result = new Result();

		if (!$this->canManageAccess($viewerId, $officeId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$staffVisibility = $this->officeRepository->getStaffVisibilityByIds([$officeId])[$officeId] ?? null;
		if ($staffVisibility === null)
		{
			return $result->addError($this->getNotFoundError());
		}

		if ($staffVisibility === OfficeStaffVisibility::ALL)
		{
			return $result->setData(['requests' => [], 'count' => 0]);
		}

		$pending = $this->accessListRepository->findPending($officeId, '', $limit);
		$users = $this->loadUsers(array_column($pending, 'userId'));

		$requests = [];
		foreach ($pending as $request)
		{
			$requests[] = [
				'id' => $request['id'],
				'revision' => $request['revision'],
				'userId' => $request['userId'],
				'name' => $users[$request['userId']]->name ?? '',
				'isOwn' => $request['userId'] === $viewerId,
			];
		}

		return $result->setData([
			'requests' => $requests,
			'count' => $this->accessListRepository->countPendingByOfficeIds([$officeId])[$officeId] ?? 0,
		]);
	}

	public function getRequests(int $officeId, int $viewerId, string $query): Result
	{
		$result = new Result();

		if (!$this->canManageAccess($viewerId, $officeId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$staffVisibility = $this->officeRepository->getStaffVisibilityByIds([$officeId])[$officeId] ?? null;
		if ($staffVisibility === null)
		{
			return $result->addError($this->getNotFoundError());
		}

		if ($staffVisibility === OfficeStaffVisibility::ALL)
		{
			return $result->setData(['items' => []]);
		}

		$pending = $this->accessListRepository->findPending($officeId, $query);
		$users = $this->loadUsers(array_column($pending, 'userId'));

		return $result->setData([
			'items' => $this->withBulkActions(
				$this->buildRequests($pending, $users, $viewerId),
				static fn (array $request): array => AccessBulkActions::forRequest($request['isOwn']),
			),
		]);
	}

	public function getGrantsPageByNumber(int $officeId, int $viewerId, string $query, int $page): Result
	{
		$result = new Result();

		if (!$this->canManageAccess($viewerId, $officeId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$cursor = null;
		for ($passed = 1; $passed < $page; $passed++)
		{
			$cursor = $this->accessListRepository->findGrantsPage($officeId, $cursor, $query)['cursor'];
			if ($cursor === null)
			{
				return $result->setData(['items' => [], 'cursor' => null]);
			}
		}

		return $this->getGrantsPage($officeId, $viewerId, $query, $cursor);
	}

	public function getSelection(
		int $officeId,
		int $viewerId,
		string $status,
		string $query,
		int $limit = self::SELECTION_LIMIT,
	): Result
	{
		$result = new Result();

		if (!$this->canManageAccess($viewerId, $officeId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$staffVisibility = $this->officeRepository->getStaffVisibilityByIds([$officeId])[$officeId] ?? null;
		if ($staffVisibility === null)
		{
			return $result->addError($this->getNotFoundError());
		}

		if ($staffVisibility === OfficeStaffVisibility::ALL)
		{
			return $result->setData(['total' => 0, 'truncated' => false, 'members' => []]);
		}

		$limit = max(1, $limit);
		$members = [];
		$isTruncated = false;

		if ($status !== self::SELECTION_STATUS_GRANTED)
		{
			$pending = $this->accessListRepository->findPending($officeId, $query, $limit + 1);
			if (count($pending) > $limit)
			{
				$isTruncated = true;
				$pending = array_slice($pending, 0, $limit);
			}

			foreach ($pending as $request)
			{
				$members[] = [
					'id' => $request['id'],
					'actions' => AccessBulkActions::forRequest($request['userId'] === $viewerId),
					'revision' => $request['revision'],
				];
			}
		}

		if (!$isTruncated && $status !== self::SELECTION_STATUS_REQUEST)
		{
			[$grants, $isTruncated] = $this->findGrantsUpTo($officeId, $query, $limit - count($members));
			foreach ($grants as $grant)
			{
				$members[] = [
					'id' => $grant['id'],
					'actions' => AccessBulkActions::forGrant(),
					'revision' => $grant['revision'],
				];
			}
		}

		return $result->setData([
			'total' => count($members),
			'truncated' => $isTruncated,
			'members' => $members,
		]);
	}

	/**
	 * @return array{offices: list<array{id: int, title: string}>, excludedIds: int[]}
	 */
	public function getManagedOffices(int $viewerId): array
	{
		$offices = [];
		$excludedIds = [];
		foreach ($this->officeRepository->getAllTitles() as $officeId => $title)
		{
			if (!$this->canManageAccess($viewerId, $officeId))
			{
				$excludedIds[] = $officeId;

				continue;
			}

			$offices[] = ['id' => $officeId, 'title' => $title];
		}

		return ['offices' => $offices, 'excludedIds' => $excludedIds];
	}

	protected function canManageAccess(int $viewerId, int $officeId): bool
	{
		return OfficeAccessController::getInstance($viewerId)
			->check(OfficeAction::MANAGE_ACCESS, OfficeModel::createFromId($officeId))
		;
	}

	/**
	 * @return array{0: list<array{id: int, revision: int}>, 1: bool}
	 */
	private function findGrantsUpTo(int $officeId, string $query, int $limit): array
	{
		if ($limit <= 0)
		{
			$probe = $this->accessListRepository->findGrantsPage($officeId, null, $query, 1);

			return [[], $probe['items'] !== []];
		}

		$grants = [];
		$cursor = null;
		do
		{
			$page = $this->accessListRepository->findGrantsPage($officeId, $cursor, $query, $limit - count($grants));
			array_push($grants, ...$page['items']);
			$cursor = $page['cursor'];
		}
		while ($cursor !== null && count($grants) < $limit && $page['items'] !== []);

		return [$grants, $cursor !== null];
	}

	/**
	 * @param list<array> $rows
	 * @param callable(array): string[] $actionsOf
	 * @return list<array>
	 */
	private function withBulkActions(array $rows, callable $actionsOf): array
	{
		foreach ($rows as $index => $row)
		{
			$rows[$index]['bulkActions'] = $actionsOf($row);
		}

		return $rows;
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, User> user id => the record of the person
	 */
	private function loadUsers(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$users = [];
		foreach (UserProvider::getInstance()->getUsers(array_values(array_unique($userIds))) as $user)
		{
			$users[$user->id] = $user;
		}

		return $users;
	}

	/**
	 * @param list<array{id: int, revision: int, userId: int, requestedAt: int}> $pending
	 * @param array<int, User> $users
	 * @return list<array{
	 *     id: int,
	 *     revision: int,
	 *     userId: int,
	 *     name: string,
	 *     avatar: string,
	 *     workPosition: string,
	 *     departmentName: string,
	 *     requestedAt: int,
	 *     isOwn: bool,
	 * }> the rows as {@see OfficeAccessState::$requests} holds them
	 */
	private function buildRequests(array $pending, array $users, int $viewerId): array
	{
		if ($pending === [])
		{
			return [];
		}

		$departmentNames = $this->userDepartmentGateway->getFirstDepartmentNames(array_column($pending, 'userId'));

		$requests = [];
		foreach ($pending as $request)
		{
			$userId = $request['userId'];
			$user = $users[$userId] ?? null;

			$requests[] = [
				'id' => $request['id'],
				'revision' => $request['revision'],
				'userId' => $userId,
				'name' => $user->name ?? '',
				'avatar' => $user->avatar ?? '',
				'workPosition' => $user->workPosition ?? '',
				'departmentName' => $departmentNames[$userId] ?? '',
				'requestedAt' => $request['requestedAt'],
				'isOwn' => $userId === $viewerId,
			];
		}

		return $requests;
	}

	/**
	 * @param list<array{
	 *     id: int,
	 *     revision: int,
	 *     userId: int,
	 *     method: OfficeAccessGrantMethod,
	 *     decidedBy: int,
	 *     decidedAt: int,
	 * }> $grants the rows of {@see OfficeAccessListRepository::findGrantsPage()}
	 * @param array<int, User> $users
	 * @return list<array{
	 *     id: int,
	 *     revision: int,
	 *     userId: int,
	 *     name: string,
	 *     avatar: string,
	 *     workPosition: string,
	 *     method: string,
	 *     grantedById: int,
	 *     grantedByName: string,
	 *     grantedAt: int,
	 *     seesWithoutGrant: bool,
	 * }> the rows as {@see OfficeAccessState::$grants} holds them
	 */
	private function buildGrants(int $officeId, array $grants, array $users): array
	{
		if ($grants === [])
		{
			return [];
		}

		$grantorNames = UserProvider::getInstance()->getNames(array_column($grants, 'decidedBy'));
		$seeingWithoutGrant = array_flip(
			$this->sightResolver->findSeeingWithoutGrant($officeId, array_column($grants, 'userId')),
		);

		$rows = [];
		foreach ($grants as $grant)
		{
			$userId = $grant['userId'];
			$user = $users[$userId] ?? null;

			$rows[] = [
				'id' => $grant['id'],
				'revision' => $grant['revision'],
				'userId' => $userId,
				'name' => $user->name ?? '',
				'avatar' => $user->avatar ?? '',
				'workPosition' => $user->workPosition ?? '',
				'method' => $grant['method']->value,
				'grantedById' => $grant['decidedBy'],
				'grantedByName' => $grantorNames[$grant['decidedBy']] ?? '',
				'grantedAt' => $grant['decidedAt'],
				'seesWithoutGrant' => isset($seeingWithoutGrant[$userId]),
			];
		}

		return $rows;
	}

	private function getAccessDeniedError(): Error
	{
		return new Error('Access to the screen of access of the office denied', OfficeErrorCode::ACCESS_DENIED);
	}

	private function getNotFoundError(): Error
	{
		return new Error('Office not found', OfficeErrorCode::NOT_FOUND);
	}
}
