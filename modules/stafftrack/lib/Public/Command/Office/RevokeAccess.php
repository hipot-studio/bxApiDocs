<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Integration\Im\OfficeAccessNotifier;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessRequestRepository;
use Bitrix\StaffTrack\Internal\Service\Office\AccessRequest\OfficeSightResolver;
use Bitrix\StaffTrack\Internals\Exception\InvalidDtoException;
use Bitrix\StaffTrack\Public\Provider\OfficeAccessProvider;

/**
 * Closes an access to the staff of an office on the screen of its access. The access is closed only in an office
 * shown on request, under the revision the screen showed; the person may ask again at once. Past the answer the
 * person is told and pushed the office only when they stopped seeing the staff with the close.
 */
class RevokeAccess extends AbstractCommand
{
	protected OfficeAccessRequestRepository $officeAccessRequestRepository;
	protected OfficeAccessNotifier $officeAccessNotifier;
	protected OfficeSightResolver $officeSightResolver;
	protected OfficeAccessProvider $officeAccessProvider;

	protected function init(): void
	{
		parent::init();

		$this->officeAccessRequestRepository = new OfficeAccessRequestRepository();
		$this->officeAccessNotifier = new OfficeAccessNotifier();
		$this->officeSightResolver = new OfficeSightResolver();
		$this->officeAccessProvider = new OfficeAccessProvider();
	}

	/**
	 * @param OfficeDto $officeDto
	 * @param int $grantId the row of the access
	 * @param int $revision the revision of the access the screen showed
	 * @return Result data: array{state: array|null} - state as
	 *     {@see \Bitrix\StaffTrack\Item\OfficeAccessState::toArray()} gives it, null when it could not be read
	 */
	public function execute(OfficeDto $officeDto, int $grantId = 0, int $revision = 0): Result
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

		$revokeResult = $this->revokeWhileHeld($officeDto->id, $grantId, $revision);
		if (!$revokeResult->isSuccess())
		{
			return $result->addErrors($revokeResult->getErrors());
		}

		$revoked = $revokeResult->getData();
		$state = $this->readState($officeDto->id);

		if ($revoked['refusal'] !== null)
		{
			return $result->addError($this->getRefusalError($revoked['refusal'], $state));
		}

		$userId = $revoked['userId'];
		$officeTitle = $revoked['officeTitle'];
		$this->addBackgroundJob(fn () => $this->tellRevoked($officeDto->id, $officeTitle, $userId));

		return $result->setData(['state' => $state]);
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
	 * The mode is read and the access closed under the lock of the office, which a switch of the mode takes as
	 * well, so no access is closed in an office opened to everyone meanwhile.
	 *
	 * @return Result data: array{refusal: string|null, userId: int, officeTitle: string} - refusal is the code of
	 *     a refusal the screen read anew goes with
	 */
	private function revokeWhileHeld(int $officeId, int $grantId, int $revision): Result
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

			$mode = OfficeStaffVisibility::tryFrom((string)$office->getStaffVisibility())
				?? OfficeStaffVisibility::REQUEST;
			if ($mode !== OfficeStaffVisibility::REQUEST)
			{
				return $result->setData(['refusal' => OfficeErrorCode::STAFF_VISIBILITY_CHANGED]);
			}

			$grant = $grantId > 0 ? $this->officeAccessRequestRepository->findById($grantId) : null;
			if ($grant === null)
			{
				return $result->setData(['refusal' => OfficeErrorCode::ACCESS_ALREADY_REVOKED]);
			}

			try
			{
				$isRevoked = $this->officeAccessRequestRepository
					->revoke($grantId, $revision, $officeId, $this->userId)
				;
			}
			catch (\Throwable $exception)
			{
				$this->logFailureQuietly(__FUNCTION__, $this->describeThrowable($exception));

				return $result->addError($this->getSaveFailedError());
			}

			if (!$isRevoked)
			{
				return $result->setData(['refusal' => OfficeErrorCode::ACCESS_ALREADY_REVOKED]);
			}

			return $result->setData([
				'refusal' => null,
				'userId' => $grant['userId'],
				'officeTitle' => (string)$office->getTitle(),
			]);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->officeRepository->unlock($officeId);
		}
	}

	private function getRefusalError(string $code, ?array $state): Error
	{
		$message = $code === OfficeErrorCode::STAFF_VISIBILITY_CHANGED
			? 'The staff of the office is no longer shown on request'
			: 'The access is already closed';

		return new Error($message, $code, ['state' => $state]);
	}

	/**
	 * A person who sees the staff for another reason - assigned to the office or of the circle - lost nothing with
	 * the close and is told nothing. When nobody can say whether the person sees it, nobody is told either: a
	 * notification of a close the person does not feel would be wrong.
	 */
	private function tellRevoked(int $officeId, string $officeTitle, int $userId): void
	{
		try
		{
			$seeingIds = $this->officeSightResolver->findSeeingWithoutGrant($officeId, [$userId]);
		}
		catch (\Throwable $exception)
		{
			$this->logFailureQuietly(__FUNCTION__, $this->describeThrowable($exception));

			return;
		}

		if (in_array($userId, $seeingIds, true))
		{
			return;
		}

		$this->runQuietly(
			'sendResult',
			fn () => $this->officeAccessNotifier->sendResult(
				OfficeAccessNotifier::RESULT_REVOKED,
				$userId,
				$officeId,
				$officeTitle,
				$this->userId,
			),
		);
		$this->runQuietly(
			'notifyAccessChanged',
			fn () => $this->changeNotifier->notifyAccessChanged($userId, $officeId),
		);
	}

	/**
	 * The close is committed by the time anybody is told, so a failure of the messenger or of the push channel
	 * takes nothing back.
	 */
	private function runQuietly(string $operation, callable $announcement): void
	{
		try
		{
			$announcement();
		}
		catch (\Throwable $exception)
		{
			$this->logFailureQuietly($operation, $this->describeThrowable($exception));
		}
	}

	/**
	 * Read on the master, which alone holds the close for sure by now. A failure of the reading takes nothing
	 * back: the answer goes without the screen, and the client reads it anew.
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
