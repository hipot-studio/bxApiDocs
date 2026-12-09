<?php

namespace Bitrix\StaffTrack\Internal\Service\Office\AccessRequest;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\OfficeAccessRequestStatus;
use Bitrix\StaffTrack\Dictionary\OfficeEmployeeErrorCode;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\IdNormalizer;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeEligibility;
use Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable;
use Bitrix\StaffTrack\Internal\Service\Office\EmployeeSetResolver;
use Bitrix\StaffTrack\Internal\Service\Office\StaffPlanService;
use Bitrix\StaffTrack\Item\OfficeStaffSelection;

/**
 * Whom a grant of an access to the staff of an office opens it to. The selection is expanded by the rules of an
 * edit of the staff ({@see StaffPlanService}) and held to the same limits: 5000 expanded and 1000 granted at once.
 *
 * The plan skips whoever sees the staff already - the granter, an open access, an assignment and the circle that
 * manages offices - except a person with a pending request, which the grant approves, a member of the circle
 * included. Whether a person sees the staff without an access is asked last and no further than the limit needs.
 */
class AccessGrantPlanner
{
	private const CHUNK_SIZE = 500;

	private EmployeeSetResolver $employeeSetResolver;
	private EmployeeEligibility $employeeEligibility;
	private OfficeSightResolver $sightResolver;

	public function __construct(
		?EmployeeSetResolver $employeeSetResolver = null,
		?EmployeeEligibility $employeeEligibility = null,
		?OfficeSightResolver $sightResolver = null,
	)
	{
		$this->employeeSetResolver = $employeeSetResolver ?? new EmployeeSetResolver();
		$this->employeeEligibility = $employeeEligibility ?? new EmployeeEligibility();
		$this->sightResolver = $sightResolver ?? new OfficeSightResolver();
	}

	/**
	 * The employees of the selection at the moment of the call. The people named outright are walked first, then
	 * every node by itself, so a node without an employee is told apart from one whose employees were met already;
	 * everyone is asked about once, however many walks meet them.
	 *
	 * @return Result data of a success: array{userIds: int[], unsuitable: int} - unsuitable counts the people named
	 *     outright who are no employees and the nodes without an employee
	 */
	public function expand(OfficeStaffSelection $selection): Result
	{
		$result = new Result();

		$nodeWalks = [
			...array_map(
				static fn (int $nodeId): array => [[], [$nodeId], []],
				IdNormalizer::normalize($selection->flatNodeIds),
			),
			...array_map(
				static fn (int $nodeId): array => [[], [], [$nodeId]],
				IdNormalizer::normalize($selection->deepNodeIds),
			),
		];

		$namedIds = IdNormalizer::normalize($selection->userIds);
		$walks = $namedIds === [] ? $nodeWalks : [[$namedIds, [], []], ...$nodeWalks];

		$isEmployee = [];
		$employees = [];
		$unsuitable = 0;

		foreach ($walks as [$userIds, $flatNodeIds, $deepNodeIds])
		{
			$met = 0;

			foreach ($this->employeeSetResolver->stream($userIds, $flatNodeIds, $deepNodeIds) as $chunk)
			{
				$this->checkFresh($chunk, $isEmployee);

				foreach ($chunk as $userId)
				{
					if (!$isEmployee[$userId])
					{
						continue;
					}

					$met++;
					$employees[$userId] = true;

					if (count($employees) > StaffPlanService::EXPANSION_CEILING)
					{
						return $result->addError($this->getSelectionTooLargeError());
					}
				}
			}

			if ($userIds !== [])
			{
				$unsuitable += count($userIds) - $met;
			}
			elseif ($met === 0)
			{
				$unsuitable++;
			}
		}

		return $result->setData([
			'userIds' => array_keys($employees),
			'unsuitable' => $unsuitable,
		]);
	}

	/**
	 * Runs under the lock of the office, on the master: the requests read here are the ones the grant writes over.
	 *
	 * @param int[] $userIds the expanded selection
	 * @return Result data of a success: array{userIds: int[], alreadySeeing: int} - userIds are those to approve
	 *     and to grant, ascending
	 */
	public function plan(int $officeId, array $userIds, int $granterId): Result
	{
		$result = new Result();

		$userIds = IdNormalizer::normalize($userIds);
		sort($userIds);

		$alreadySeeing = 0;
		if (in_array($granterId, $userIds, true))
		{
			$alreadySeeing++;
			$userIds = array_values(array_diff($userIds, [$granterId]));
		}

		$statuses = $this->findStatuses($officeId, $userIds);
		$pendingIds = [];
		$candidateIds = [];

		foreach ($userIds as $userId)
		{
			$status = $statuses[$userId] ?? null;

			if ($status === OfficeAccessRequestStatus::PENDING)
			{
				$pendingIds[] = $userId;
			}
			elseif ($status === OfficeAccessRequestStatus::APPROVED)
			{
				$alreadySeeing++;
			}
			else
			{
				$candidateIds[] = $userId;
			}
		}

		$room = StaffPlanService::STAFF_LIMIT - count($pendingIds);
		if ($room < 0)
		{
			return $result->addError($this->getTooManyError());
		}

		$seeingIds = $candidateIds === []
			? []
			: $this->sightResolver->findSeeingWithoutGrant($officeId, $candidateIds, $room);
		$grantIds = array_values(array_diff($candidateIds, $seeingIds));

		if (count($grantIds) > $room)
		{
			return $result->addError($this->getTooManyError());
		}

		$plannedIds = [...$pendingIds, ...$grantIds];
		sort($plannedIds);

		return $result->setData([
			'userIds' => $plannedIds,
			'alreadySeeing' => $alreadySeeing + count($seeingIds),
		]);
	}

	/**
	 * @param int[] $chunk
	 * @param array<int, bool> $isEmployee whether a person is an employee, by person, filled in for the fresh ones
	 */
	private function checkFresh(array $chunk, array &$isEmployee): void
	{
		$freshIds = [];

		foreach ($chunk as $userId)
		{
			if (!isset($isEmployee[$userId]))
			{
				$isEmployee[$userId] = false;
				$freshIds[] = $userId;
			}
		}

		if ($freshIds === [])
		{
			return;
		}

		foreach ($this->employeeEligibility->filter($freshIds) as $userId)
		{
			$isEmployee[$userId] = true;
		}
	}

	/**
	 * The statuses are read for the chosen alone, never for the whole office: an office may hold an access for every
	 * person of the portal.
	 *
	 * @param int[] $userIds
	 * @return array<int, OfficeAccessRequestStatus> by person, for those with a row in the office
	 */
	private function findStatuses(int $officeId, array $userIds): array
	{
		$statuses = [];

		foreach (array_chunk($userIds, self::CHUNK_SIZE) as $chunk)
		{
			$rows = OfficeAccessRequestTable::query()
				->setSelect(['USER_ID', 'STATUS'])
				->where('OFFICE_ID', $officeId)
				->whereIn('USER_ID', $chunk)
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$status = OfficeAccessRequestStatus::tryFrom((string)$row['STATUS']);
				if ($status !== null)
				{
					$statuses[(int)$row['USER_ID']] = $status;
				}
			}
		}

		return $statuses;
	}

	private function getSelectionTooLargeError(): Error
	{
		return new Error(
			'The selection may not expand into more than ' . StaffPlanService::EXPANSION_CEILING . ' people',
			OfficeEmployeeErrorCode::SELECTION_TOO_LARGE,
			['limit' => StaffPlanService::EXPANSION_CEILING],
		);
	}

	private function getTooManyError(): Error
	{
		return new Error(
			'No more than ' . StaffPlanService::STAFF_LIMIT . ' people may be granted the access at once',
			OfficeEmployeeErrorCode::TOO_MANY,
			['limit' => StaffPlanService::STAFF_LIMIT],
		);
	}
}
