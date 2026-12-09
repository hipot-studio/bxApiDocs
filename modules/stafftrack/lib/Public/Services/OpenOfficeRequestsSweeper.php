<?php

namespace Bitrix\StaffTrack\Public\Services;

use Bitrix\Main\Application;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessRequestRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\AccessRequest\AccessRequestCanceller;
use Bitrix\StaffTrack\Internal\Service\Office\OfficesAvailability;

/**
 * Closes the requests still waiting in the offices open to everyone, the way opening an office to everyone closes
 * them: the update of the module opens every office it finds, and nobody has to decide on seeing a staff everybody
 * sees. The offices are taken in the order of their identifiers, each under its lock; the accesses and the refusals
 * stay.
 */
class OpenOfficeRequestsSweeper
{
	private OfficeAccessRequestRepository $requestRepository;
	private OfficeRepository $officeRepository;
	private AccessRequestCanceller $accessRequestCanceller;
	private OfficesAvailability $officesAvailability;

	public function __construct(
		?OfficeAccessRequestRepository $requestRepository = null,
		?OfficeRepository $officeRepository = null,
		?AccessRequestCanceller $accessRequestCanceller = null,
		?OfficesAvailability $officesAvailability = null,
	)
	{
		$this->requestRepository = $requestRepository ?? new OfficeAccessRequestRepository();
		$this->officeRepository = $officeRepository ?? new OfficeRepository();
		$this->accessRequestCanceller = $accessRequestCanceller ?? new AccessRequestCanceller();
		$this->officesAvailability = $officesAvailability ?? new OfficesAvailability();
	}

	/**
	 * Sweeps the offices holding a pending request that come after the given one, as many as the limit allows.
	 *
	 * An office held by another operation ends the call before it, and the next call starts with it: the operation
	 * may be switching the mode of the office or removing it, and the sweep has no answer to wait with.
	 *
	 * The requesters are told and pushed only where the office directory is on: elsewhere nobody can open the office
	 * the notification names. The deciders lose the confirmations everywhere.
	 *
	 * @param int $afterOfficeId
	 * @param int $limit
	 * @return array{lastOfficeId: int, hasMore: bool} the office the next call starts after, and whether the next
	 *     call may find anything
	 */
	public function sweepAfter(int $afterOfficeId, int $limit): array
	{
		$officeIds = $this->requestRepository->findOfficeIdsWithPending($afterOfficeId, $limit);
		if ($officeIds === [])
		{
			return ['lastOfficeId' => $afterOfficeId, 'hasMore' => false];
		}

		// Asked before anything is closed: a failure of the question leaves every request waiting.
		$notifyRequesters = $this->officesAvailability->isAvailable();
		$lastOfficeId = $afterOfficeId;

		foreach ($officeIds as $officeId)
		{
			if (!$this->sweepOffice($officeId, $notifyRequesters))
			{
				return ['lastOfficeId' => $lastOfficeId, 'hasMore' => true];
			}

			$lastOfficeId = $officeId;
		}

		return ['lastOfficeId' => $lastOfficeId, 'hasMore' => count($officeIds) === $limit];
	}

	/**
	 * Kept behind a method of its own, as in the commands: a test has a single connection and no replica.
	 */
	protected function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	protected function logFailure(string $operation, string $reason): void
	{
		AddMessage2Log(static::class . '::' . $operation . ' failed: ' . $reason, 'stafftrack');
	}

	/**
	 * The mode is read and the requests are closed under the lock of the office, which a switch of its mode and its
	 * removal take as well; the requesters and the deciders are told once the office is let go.
	 *
	 * @return bool false when the office is held by another operation
	 */
	private function sweepOffice(int $officeId, bool $notifyRequesters): bool
	{
		if (!$this->officeRepository->lock($officeId))
		{
			return false;
		}

		// Taking the lock leaves the pool off the master, and a replica behind it may still hold the mode a switch
		// committed just before.
		$this->useMasterOnly(true);

		try
		{
			$closing = $this->closeIfOpenToAll($officeId);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->officeRepository->unlock($officeId);
		}

		if ($closing !== null && $closing['closed'] !== [])
		{
			$this->accessRequestCanceller->afterOfficeOpened(
				$closing['closed'],
				$officeId,
				$closing['title'],
				$notifyRequesters,
			);
		}

		return true;
	}

	/**
	 * An office put back on request by now keeps its requests: there a request is the way to the staff, and it waits
	 * for a decision as usual. A failure of the storage takes the transaction of the office back and is logged, and
	 * the sweep goes on: the requests keep waiting rather than holding up every office behind them.
	 *
	 * @return array{closed: list<array{id: int, userId: int, revision: int}>, title: string}|null null when nothing
	 *     was closed
	 */
	private function closeIfOpenToAll(int $officeId): ?array
	{
		$office = $this->officeRepository->getById($officeId);
		if (
			$office === null
			|| OfficeStaffVisibility::tryFrom((string)$office->getStaffVisibility()) !== OfficeStaffVisibility::ALL
		)
		{
			return null;
		}

		$connection = OfficeAccessRequestTable::getEntity()->getConnection();
		$connection->startTransaction();

		try
		{
			$closed = $this->accessRequestCanceller->takeForOpenedOffice($officeId);
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			$this->logFailureQuietly(
				__FUNCTION__,
				'office ' . $officeId . ': ' . $this->describeThrowable($exception),
			);

			return null;
		}

		// A failed commit leaves as an exception, and the step with it: there is nothing to roll back after it.
		$connection->commitTransaction();

		return ['closed' => $closed, 'title' => (string)$office->getTitle()];
	}

	/**
	 * A log that cannot be written must not stop the sweep.
	 */
	private function logFailureQuietly(string $operation, string $reason): void
	{
		try
		{
			$this->logFailure($operation, $reason);
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * The class of a failure and the frame it was raised in, never its message: a failure of the storage carries
	 * the query, and the query carries the people it was about.
	 */
	private function describeThrowable(\Throwable $exception): string
	{
		return $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine();
	}
}
