<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Model\OfficeTable;
use Bitrix\StaffTrack\Internal\Service\Office\AccessRequest\AccessRequestCanceller;
use Bitrix\StaffTrack\Internals\Exception\InvalidDtoException;
use Bitrix\StaffTrack\Public\Provider\OfficeAccessProvider;

/**
 * Switches who sees the staff of an office. Opening the office to everyone closes the requests still waiting
 * in the same transaction, and their requesters and deciders are told past the answer; going back to the
 * request mode writes the mode alone, and the accesses kept in the meantime apply again.
 */
class SetStaffVisibility extends AbstractCommand
{
	protected AccessRequestCanceller $accessRequestCanceller;
	protected OfficeAccessProvider $officeAccessProvider;

	protected function init(): void
	{
		parent::init();

		$this->accessRequestCanceller = new AccessRequestCanceller();
		$this->officeAccessProvider = new OfficeAccessProvider();
	}

	/**
	 * @param OfficeDto $officeDto
	 * @param string $staffVisibility a value of {@see OfficeStaffVisibility}
	 * @return Result data: array{changed: bool, staffVisibility: string, state: array|null} - state as
	 *     {@see \Bitrix\StaffTrack\Item\OfficeAccessState::toArray()} gives it, null when it could not be read
	 */
	public function execute(OfficeDto $officeDto, string $staffVisibility = ''): Result
	{
		$result = new Result();

		if (!$this->hasAccess(OfficeAction::MANAGE_ACCESS, $officeDto->id))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		try
		{
			$officeDto->validatePrimary();
		}
		catch (InvalidDtoException $exception)
		{
			return $result->addError($this->getInvalidDtoError($exception));
		}

		$mode = OfficeStaffVisibility::tryFrom($staffVisibility);
		if ($mode === null)
		{
			return $result->addError(
				new Error('The staff visibility mode is unknown', OfficeErrorCode::INVALID_ACCESS_VALUE),
			);
		}

		$switchResult = $this->switchWhileHeld($officeDto->id, $mode);
		if (!$switchResult->isSuccess())
		{
			return $result->addErrors($switchResult->getErrors());
		}

		$switch = $switchResult->getData();

		if ($switch['changed'])
		{
			$this->changeNotifier->notifyUpdated($officeDto->id);
		}

		$state = $this->readState($officeDto->id);

		$closed = $switch['closed'];
		if ($closed !== [])
		{
			$this->addBackgroundJob(
				fn () => $this->accessRequestCanceller->afterOfficeOpened(
					$closed,
					$officeDto->id,
					$switch['officeTitle'],
					true,
				),
			);
		}

		return $result->setData([
			'changed' => $switch['changed'],
			'staffVisibility' => $mode->value,
			'state' => $state,
		]);
	}

	protected function addBackgroundJob(callable $job): void
	{
		Application::getInstance()->addBackgroundJob($job);
	}

	protected function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	/**
	 * The mode is read and written under the lock of the office, which its removal and every change of its
	 * requests take as well.
	 *
	 * @return Result data: array{changed: bool, closed: list<array{id: int, userId: int, revision: int}>,
	 *     officeTitle: string}
	 */
	private function switchWhileHeld(int $officeId, OfficeStaffVisibility $mode): Result
	{
		$result = new Result();

		if (!$this->officeRepository->lock($officeId))
		{
			$this->logFailureQuietly(__FUNCTION__, 'office ' . $officeId . ' is held by another operation');

			return $result->addError(new Error('The office is held by another operation', OfficeErrorCode::BUSY));
		}

		// Taking the lock switches the pool back off the master, and a replica behind it may still hold the mode
		// a switch running just before replaced.
		$this->useMasterOnly(true);

		try
		{
			$office = $this->officeRepository->getById($officeId);
			if ($office === null)
			{
				return $result->addError($this->getNotFoundError());
			}

			$switch = [
				'changed' => false,
				'closed' => [],
				'officeTitle' => (string)$office->getTitle(),
			];

			$current = OfficeStaffVisibility::tryFrom((string)$office->getStaffVisibility())
				?? OfficeStaffVisibility::REQUEST;
			if ($current === $mode)
			{
				return $result->setData($switch);
			}

			$closed = $mode === OfficeStaffVisibility::ALL
				? $this->openToAll($officeId)
				: $this->limitToRequest($officeId);
			if ($closed === null)
			{
				return $result->addError($this->getSaveFailedError());
			}

			return $result->setData(['changed' => true, 'closed' => $closed] + $switch);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->officeRepository->unlock($officeId);
		}
	}

	/**
	 * The requests still waiting are closed in the transaction of the mode: nobody has to decide on them in an
	 * office open to everyone. The transaction is rolled back in one place only, and a failed COMMIT leaves
	 * the call as an exception, as in {@see AddEmployees::writeRows()}.
	 *
	 * @return list<array{id: int, userId: int, revision: int}>|null the requests closed; null when nothing was
	 *     written
	 */
	private function openToAll(int $officeId): ?array
	{
		$connection = OfficeTable::getEntity()->getConnection();
		$connection->startTransaction();

		try
		{
			$this->officeRepository->setStaffVisibility($officeId, OfficeStaffVisibility::ALL);
			$closed = $this->accessRequestCanceller->takeForOpenedOffice($officeId);
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			$this->logFailureQuietly(__FUNCTION__, $this->describeThrowable($exception));

			return null;
		}

		$connection->commitTransaction();

		return $closed;
	}

	/**
	 * The requests waiting and the accesses kept stay as they are, and nobody is told.
	 *
	 * @return array{}|null null when the mode was not written
	 */
	private function limitToRequest(int $officeId): ?array
	{
		try
		{
			$this->officeRepository->setStaffVisibility($officeId, OfficeStaffVisibility::REQUEST);
		}
		catch (\Throwable $exception)
		{
			$this->logFailureQuietly(__FUNCTION__, $this->describeThrowable($exception));

			return null;
		}

		return [];
	}

	/**
	 * Read on the master, which alone holds the switch for sure by now. The switch is committed, so a failure
	 * of the reading takes nothing back: the answer goes without the screen, and the client reads it anew.
	 */
	private function readState(int $officeId): ?array
	{
		$this->useMasterOnly(true);

		try
		{
			return $this->officeAccessProvider->readState($officeId, $this->userId)?->toArray();
		}
		catch (\Throwable $exception)
		{
			$this->logFailureQuietly(__FUNCTION__, $this->describeThrowable($exception));

			return null;
		}
		finally
		{
			$this->useMasterOnly(false);
		}
	}
}
