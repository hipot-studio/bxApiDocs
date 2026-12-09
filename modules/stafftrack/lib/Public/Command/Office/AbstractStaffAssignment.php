<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\StaffTrack\Access\OfficeCustody;
use Bitrix\StaffTrack\Dictionary\OfficeEmployeeErrorCode;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\AccessRequest\AccessRequestCanceller;

abstract class AbstractStaffAssignment extends AbstractCommand
{
	public const ERROR_BUSY = OfficeErrorCode::BUSY;

	/**
	 * How many refusals in a row end the person by person pass over a chunk the batch refused. A batch
	 * goes back over one impassable row, and it goes back the same way over something that will refuse
	 * everybody - an unreachable connection, a storage with no room left, a table taken away. The second
	 * is told from the first by repetition rather than by the code of the storage, which differs between
	 * the engines, and the count is of refusals in a row: a success resets it.
	 */
	public const SINGLE_PASS_FAILURE_LIMIT = 3;

	protected OfficeEmployeeRepository $officeEmployeeRepository;
	protected AccessRequestCanceller $accessRequestCanceller;

	protected function init(): void
	{
		parent::init();

		$this->officeEmployeeRepository = new OfficeEmployeeRepository();
		$this->accessRequestCanceller = new AccessRequestCanceller();
	}

	/**
	 * @param array<int, int> $movers
	 * @return array<int, int>
	 */
	abstract protected function keepMovers(array $movers, int $viewerId): array;

	/**
	 * Annuls the pending requests of the people now on the staff of the office. Runs past the answer, the
	 * assignment being committed by then, and finds the requesters from the side of the requests, which are
	 * few, rather than from the people assigned, who may be the whole company; the requests are walked a
	 * page at a time. A failure is logged by the canceller and takes nothing back.
	 */
	protected function settleAccessRequests(int $officeId): void
	{
		$this->accessRequestCanceller->cancelForAssignedRequesters($officeId);
	}

	/**
	 * One chunk of the set. The people are split by the office they belong to right now, and the split is
	 * kept in maps rather than in lists: the row of a person is looked up by them anyway, and a person
	 * repeated inside one chunk collapses here for free - a repetition reaching the batch would take the
	 * whole chunk back with it.
	 *
	 * @param int[] $chunk
	 * @param int $viewerId the caller outside the circle of custody, 0 for the circle
	 * @return array{
	 *     assigned: int,
	 *     assignedUserIds: int[],
	 *     movedByOffice: array<int, int>,
	 *     rejected: array<int, array{userId: int, code: string}>,
	 * }
	 */
	protected function writeChunk(int $officeId, array $chunk, int $viewerId): array
	{
		$officeIdsByUser = $this->officeEmployeeRepository->getOfficeIdsByUserIds($chunk);

		/** @var array<int, int> $movers user id => the office they are taken from */
		$movers = [];
		/** @var array<int, true> $fresh user id => belongs to no office at all */
		$fresh = [];

		foreach ($chunk as $userId)
		{
			$userId = (int)$userId;
			$currentOfficeId = (int)($officeIdsByUser[$userId] ?? 0);

			// Already on the staff of this office: no removal, no insertion, no line of the report.
			if ($currentOfficeId === $officeId)
			{
				continue;
			}

			if ($currentOfficeId > 0)
			{
				$movers[$userId] = $currentOfficeId;
			}
			else
			{
				$fresh[$userId] = true;
			}
		}

		$movers = $this->keepMovers($movers, $viewerId);

		$userIds = [...array_keys($movers), ...array_keys($fresh)];
		if ($userIds === [])
		{
			return ['assigned' => 0, 'assignedUserIds' => [], 'movedByOffice' => [], 'rejected' => []];
		}

		if ($this->writeRows($officeId, array_keys($movers), $userIds))
		{
			return [
				'assigned' => count($userIds),
				'assignedUserIds' => $userIds,
				'movedByOffice' => array_count_values($movers),
				'rejected' => [],
			];
		}

		return $this->writeOneByOne($officeId, $movers, $userIds);
	}

	/**
	 * The chunk written again person by person, after the batch went back whole. The batch is all or
	 * nothing and one row sinks it: somebody read as belonging nowhere was assigned elsewhere before the
	 * insert, or a facing call deadlocked on the same rows. Losing the whole chunk over one person would
	 * be the wrong answer, so the reason is not asked for - it is not readable across the engines anyway -
	 * and the rejected are the people who really did not pass.
	 *
	 * The pass is bounded by {@see self::SINGLE_PASS_FAILURE_LIMIT}: what refuses everybody would
	 * otherwise be asked five hundred times for an answer already known, and the rest of the chunk goes
	 * to the rejected with the same reason.
	 *
	 * @param array<int, int> $movers user id => the office they are taken from
	 * @param int[] $userIds
	 * @return array{
	 *     assigned: int,
	 *     assignedUserIds: int[],
	 *     movedByOffice: array<int, int>,
	 *     rejected: array<int, array{userId: int, code: string}>,
	 * }
	 */
	private function writeOneByOne(int $officeId, array $movers, array $userIds): array
	{
		$assignedUserIds = [];
		$movedByOffice = [];
		$rejected = [];
		$failuresInARow = 0;

		foreach ($userIds as $position => $userId)
		{
			if ($failuresInARow >= self::SINGLE_PASS_FAILURE_LIMIT)
			{
				foreach (array_slice($userIds, $position) as $restUserId)
				{
					$rejected[] = $this->rejectSaveFailed($restUserId);
				}

				break;
			}

			$fromOfficeId = $movers[$userId] ?? 0;
			$moverIds = $fromOfficeId > 0 ? [$userId] : [];

			if (!$this->writeRows($officeId, $moverIds, [$userId]))
			{
				$failuresInARow++;
				$rejected[] = $this->rejectSaveFailed($userId);

				continue;
			}

			$failuresInARow = 0;
			$assignedUserIds[] = $userId;

			if ($fromOfficeId > 0)
			{
				$movedByOffice[$fromOfficeId] = ($movedByOffice[$fromOfficeId] ?? 0) + 1;
			}
		}

		return [
			'assigned' => count($assignedUserIds),
			'assignedUserIds' => $assignedUserIds,
			'movedByOffice' => $movedByOffice,
			'rejected' => $rejected,
		];
	}

	/**
	 * The one transaction of the write: the previous rows of the people being moved go first and the new
	 * rows follow, so nobody is left with no office at all by a move done half way.
	 *
	 * The transaction is rolled back in one place only: a second rollback on the same connection would
	 * push its level below zero and break every transaction after it until the end of the process.
	 * A failed COMMIT leaves the call as an exception on purpose, the commit being outside the try: there is
	 * nothing to roll back after it, and a rollback attempt would push the level below zero again.
	 *
	 * @param int[] $moverIds the people whose previous row has to go
	 * @param int[] $userIds everybody a row is written for
	 */
	private function writeRows(int $officeId, array $moverIds, array $userIds): bool
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		$failure = $this->tryWriteRows($officeId, $moverIds, $userIds);
		if ($failure === null)
		{
			$connection->commitTransaction();

			return true;
		}

		$connection->rollbackTransaction();
		$this->logFailureQuietly(__FUNCTION__, $failure);

		return false;
	}

	/**
	 * @param int[] $moverIds
	 * @param int[] $userIds
	 * @return string|null the reason the rows were not written, null once they are
	 */
	private function tryWriteRows(int $officeId, array $moverIds, array $userIds): ?string
	{
		try
		{
			$deleteResult = $this->officeEmployeeRepository->deleteByUserIds($moverIds);
			if (!$deleteResult->isSuccess())
			{
				return implode('; ', $deleteResult->getErrorMessages());
			}

			$addResult = $this->officeEmployeeRepository->addMulti($officeId, $userIds, $this->userId);
			if (!$addResult->isSuccess())
			{
				return implode('; ', $addResult->getErrorMessages());
			}

			return null;
		}
		catch (\Throwable $exception)
		{
			return $this->describeThrowable($exception);
		}
	}

	/**
	 * @return array{userId: int, code: string}
	 */
	private function rejectSaveFailed(int $userId): array
	{
		return [
			'userId' => $userId,
			'code' => OfficeEmployeeErrorCode::SAVE_FAILED,
		];
	}

	protected function addBackgroundJob(callable $job): void
	{
		Application::getInstance()->addBackgroundJob($job);
	}

	protected function isCustodyMember(int $userId): bool
	{
		return OfficeCustody::getInstance()->isMember($userId);
	}

	protected function getBusyError(): Error
	{
		return new Error('The office is held by another operation', self::ERROR_BUSY);
	}
}
