<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\OfficeEmployeeErrorCode;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;

class AssignUnassignedEmployees extends AbstractStaffAssignment
{
	public const ERROR_TOO_MANY_USER_IDS = OfficeEmployeeErrorCode::TOO_MANY_USER_IDS;

	public const MAX_USER_IDS = 1000;

	/**
	 * @param int[]|null $userIds
	 * @return Result Data of a success: {
	 *     assigned: int,
	 *     rejected: array<int, array{userId: int, code: string}>,
	 * }
	 */
	public function execute(OfficeDto $officeDto, ?array $userIds = null): Result
	{
		$result = new Result();

		if (!$this->isCustodyMember($this->userId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		if ($userIds !== null && count($userIds) > self::MAX_USER_IDS)
		{
			return $result->addError($this->getTooManyUserIdsError());
		}

		$officeId = $officeDto->id;
		if ($officeId <= 0)
		{
			return $result->addError($this->getNotFoundError());
		}

		if (!$this->officeRepository->lock($officeId))
		{
			$this->logFailureQuietly(__FUNCTION__, 'office ' . $officeId . ' is held by another operation');

			return $result->addError($this->getBusyError());
		}

		try
		{
			$office = $this->officeRepository->getById($officeId);
			if ($office === null)
			{
				return $result->addError($this->getNotFoundError());
			}

			$chunks = $userIds === null
				? $this->walkUnassigned()
				: $this->walkChosen($this->normalizeUserIds($userIds))
			;

			$report = $this->writeUnassigned($officeId, $chunks);
		}
		finally
		{
			$this->officeRepository->unlock($officeId);
		}

		$this->notifyStaffAssigned($officeId, (string)$office->getTitle(), $report['assignedUserIds']);

		if ($report['assigned'] > 0)
		{
			$this->addBackgroundJob(fn () => $this->settleAccessRequests($officeId));
		}

		if ($report['failure'] !== null)
		{
			$this->logFailureQuietly(__FUNCTION__, $this->describeThrowable($report['failure']));

			return $result->addError($this->getSaveFailedError());
		}

		return $result->setData([
			'assigned' => $report['assigned'],
			'rejected' => $report['rejected'],
		]);
	}

	protected function keepMovers(array $movers, int $viewerId): array
	{
		return [];
	}

	/**
	 * @param iterable<int, int[]> $chunks
	 * @return array{
	 *     assigned: int,
	 *     assignedUserIds: int[],
	 *     rejected: array<int, array{userId: int, code: string}>,
	 *     failure: \Throwable|null,
	 * }
	 */
	private function writeUnassigned(int $officeId, iterable $chunks): array
	{
		$assigned = 0;
		$assignedUserIds = [];
		$rejected = [];
		$failure = null;

		try
		{
			foreach ($chunks as $chunk)
			{
				$report = $this->writeChunk($officeId, $chunk, 0);

				$assigned += $report['assigned'];
				array_push($assignedUserIds, ...$report['assignedUserIds']);
				$rejected = [...$rejected, ...$report['rejected']];
			}
		}
		catch (\Throwable $exception)
		{
			$failure = $exception;
		}

		return [
			'assigned' => $assigned,
			'assignedUserIds' => $assignedUserIds,
			'rejected' => $rejected,
			'failure' => $failure,
		];
	}

	/**
	 * @return \Generator<int, int[]>
	 */
	private function walkUnassigned(): \Generator
	{
		$afterUserId = 0;

		do
		{
			$page = $this->officeEmployeeRepository->getUnassignedUserIdsPage(
				$afterUserId,
				OfficeEmployeeRepository::WRITE_CHUNK_SIZE,
			);

			if ($page['userIds'] !== [])
			{
				yield $page['userIds'];
			}

			$afterUserId = $page['nextAfterUserId'];
		}
		while ($page['hasMore'] && $page['userIds'] !== []);
	}

	/**
	 * @param int[] $userIds
	 * @return \Generator<int, int[]>
	 */
	private function walkChosen(array $userIds): \Generator
	{
		foreach (array_chunk($userIds, OfficeEmployeeRepository::WRITE_CHUNK_SIZE) as $chunk)
		{
			$unassigned = $this->officeEmployeeRepository->filterUnassignedUserIds($chunk);
			if ($unassigned !== [])
			{
				yield $unassigned;
			}
		}
	}

	/**
	 * @return int[]
	 */
	private function normalizeUserIds(array $userIds): array
	{
		$normalized = [];

		foreach ($userIds as $userId)
		{
			$userId = is_scalar($userId) ? (int)$userId : 0;
			if ($userId > 0)
			{
				$normalized[$userId] = $userId;
			}
		}

		return array_values($normalized);
	}

	private function getTooManyUserIdsError(): Error
	{
		return new Error(
			'Too many identifiers of employees',
			self::ERROR_TOO_MANY_USER_IDS,
			['limit' => self::MAX_USER_IDS],
		);
	}
}
