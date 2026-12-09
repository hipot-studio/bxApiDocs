<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Dictionary\OfficeEmployeeErrorCode;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\SelectorEntityNormalizer;
use Bitrix\StaffTrack\Internal\Integration\Im\OfficeAccessNotifier;
use Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessRequestRepository;
use Bitrix\StaffTrack\Internal\Service\Office\AccessRequest\AccessGrantPlanner;
use Bitrix\StaffTrack\Internals\Exception\InvalidDtoException;
use Bitrix\StaffTrack\Public\Provider\OfficeAccessProvider;
use Bitrix\StaffTrack\Public\Provider\OfficeStaffPreviewProvider;

/**
 * Opens the access to the staff of an office to the people and the departments chosen on the screen of its access,
 * held to the limits of an edit of the staff. The selection is expanded before the office is held; the plan and the
 * write go under the lock, the write in one transaction. Past the answer the confirmations of the approved requests
 * are dropped and everyone granted is told once and pushed the office.
 */
class GrantAccess extends AbstractCommand
{
	private const NOTIFICATION_PORTION = 500;

	protected OfficeStaffPreviewProvider $officeStaffPreviewProvider;
	protected AccessGrantPlanner $accessGrantPlanner;
	protected OfficeAccessRequestRepository $officeAccessRequestRepository;
	protected OfficeAccessNotifier $officeAccessNotifier;
	protected OfficeAccessProvider $officeAccessProvider;

	protected function init(): void
	{
		parent::init();

		$this->officeStaffPreviewProvider = new OfficeStaffPreviewProvider();
		$this->accessGrantPlanner = new AccessGrantPlanner();
		$this->officeAccessRequestRepository = new OfficeAccessRequestRepository();
		$this->officeAccessNotifier = new OfficeAccessNotifier();
		$this->officeAccessProvider = new OfficeAccessProvider();
	}

	/**
	 * @param OfficeDto $officeDto
	 * @param array $entities codes of the entity selector, as for the staff of an office
	 * @return Result data: array{granted: int, alreadySeeing: int, unsuitable: int, state: array|null} - state as
	 *     {@see \Bitrix\StaffTrack\Item\OfficeAccessState::toArray()} gives it, null when it could not be read
	 */
	public function execute(OfficeDto $officeDto, array $entities = []): Result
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

		// Counted before the parse, which names no limit in its refusal.
		if (count($entities) > SelectorEntityNormalizer::MAX_SELECTOR_ENTITIES)
		{
			return $result->addError(new Error(
				'No more than ' . SelectorEntityNormalizer::MAX_SELECTOR_ENTITIES . ' codes may be chosen at once',
				OfficeEmployeeErrorCode::TOO_MANY_CODES,
				['limit' => SelectorEntityNormalizer::MAX_SELECTOR_ENTITIES],
			));
		}

		$parseResult = $this->officeStaffPreviewProvider->parseSelection($entities);
		if (!$parseResult->isSuccess())
		{
			return $result->addErrors($parseResult->getErrors());
		}

		$expandResult = $this->accessGrantPlanner->expand($parseResult->getData()['selection']);
		if (!$expandResult->isSuccess())
		{
			return $result->addErrors($expandResult->getErrors());
		}

		$expanded = $expandResult->getData();

		$grantResult = $this->grantWhileHeld($officeDto->id, $expanded['userIds']);
		if (!$grantResult->isSuccess())
		{
			return $result->addErrors($grantResult->getErrors());
		}

		$grant = $grantResult->getData();
		$state = $this->readState($officeDto->id);

		if ($grant['isModeChanged'])
		{
			return $result->addError(new Error(
				'The staff of the office is no longer shown on request',
				OfficeErrorCode::STAFF_VISIBILITY_CHANGED,
				['state' => $state],
			));
		}

		if ($grant['grantedIds'] !== [])
		{
			$this->addBackgroundJob(
				fn () => $this->tellGranted(
					$officeDto->id,
					$grant['officeTitle'],
					$grant['grantedIds'],
					$grant['approved'],
				),
			);
		}

		return $result->setData([
			'granted' => count($grant['grantedIds']),
			'alreadySeeing' => $grant['alreadySeeing'],
			'unsuitable' => $expanded['unsuitable'],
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
	 * The mode, the plan and the write go under the lock of the office, which a switch of the mode takes as well,
	 * so no access is opened in an office opened to everyone meanwhile.
	 *
	 * @param int[] $userIds the expanded selection
	 * @return Result data: array{
	 *     isModeChanged: bool,
	 *     officeTitle: string,
	 *     grantedIds: int[],
	 *     approved: list<array{id: int, userId: int, revision: int}>,
	 *     alreadySeeing: int,
	 * }
	 */
	private function grantWhileHeld(int $officeId, array $userIds): Result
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

			$grant = [
				'isModeChanged' => false,
				'officeTitle' => (string)$office->getTitle(),
				'grantedIds' => [],
				'approved' => [],
				'alreadySeeing' => 0,
			];

			$mode = OfficeStaffVisibility::tryFrom((string)$office->getStaffVisibility())
				?? OfficeStaffVisibility::REQUEST;
			if ($mode !== OfficeStaffVisibility::REQUEST)
			{
				return $result->setData(['isModeChanged' => true] + $grant);
			}

			$planResult = $this->accessGrantPlanner->plan($officeId, $userIds, $this->userId);
			if (!$planResult->isSuccess())
			{
				return $result->addErrors($planResult->getErrors());
			}

			$plan = $planResult->getData();
			$grant['alreadySeeing'] = $plan['alreadySeeing'];
			if ($plan['userIds'] === [])
			{
				return $result->setData($grant);
			}

			$written = $this->writeGrants($officeId, $plan['userIds']);
			if ($written === null)
			{
				return $result->addError($this->getSaveFailedError());
			}

			return $result->setData([
				'grantedIds' => $written['granted'],
				'approved' => $written['approved'],
				'alreadySeeing' => $plan['alreadySeeing'] + count($written['alreadyGranted']),
			] + $grant);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->officeRepository->unlock($officeId);
		}
	}

	/**
	 * The transaction is rolled back in one place only, and a failed COMMIT leaves the call as an exception, as in
	 * {@see AddEmployees::writeRows()}.
	 *
	 * @param int[] $userIds
	 * @return array{
	 *     approved: list<array{id: int, userId: int, revision: int}>,
	 *     granted: int[],
	 *     alreadyGranted: int[],
	 * }|null what {@see OfficeAccessRequestRepository::grant()} wrote - alreadyGranted holds whoever got the access
	 *     by a decision taken between the plan and the write; null when nothing was written
	 */
	private function writeGrants(int $officeId, array $userIds): ?array
	{
		$connection = OfficeAccessRequestTable::getEntity()->getConnection();
		$connection->startTransaction();

		try
		{
			$written = $this->officeAccessRequestRepository->grant($officeId, $userIds, $this->userId);
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			$this->logFailureQuietly(__FUNCTION__, $this->describeThrowable($exception));

			return null;
		}

		$connection->commitTransaction();

		return $written;
	}

	/**
	 * Five hundred people at a time: the confirmations of the requests the grant approved go first, then every
	 * person of the portion is told once, in the name of the granter, and pushed the office. The grant is committed
	 * by now, so a failure of the messenger or of the push channel takes nothing back.
	 *
	 * @param int[] $grantedIds ascending
	 * @param list<array{id: int, userId: int, revision: int}> $approved
	 */
	private function tellGranted(int $officeId, string $officeTitle, array $grantedIds, array $approved): void
	{
		$approvedByUser = array_column($approved, null, 'userId');

		foreach (array_chunk($grantedIds, self::NOTIFICATION_PORTION) as $portion)
		{
			foreach ($portion as $userId)
			{
				$request = $approvedByUser[$userId] ?? null;
				if ($request !== null)
				{
					$this->runQuietly(
						'dropRequest',
						fn () => $this->officeAccessNotifier->dropRequest($request['id'], $request['revision']),
					);
				}
			}

			foreach ($portion as $userId)
			{
				$this->runQuietly(
					'sendResult',
					fn () => $this->officeAccessNotifier->sendResult(
						OfficeAccessNotifier::RESULT_APPROVED,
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
		}
	}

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
	 * Read on the master, which alone holds the grant for sure by now. A failure of the reading takes nothing back:
	 * the answer goes without the screen, and the client reads it anew.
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
