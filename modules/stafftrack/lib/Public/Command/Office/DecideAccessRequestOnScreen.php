<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Dictionary\OfficeAccessRequestStatus;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessRequestRepository;
use Bitrix\StaffTrack\Internal\Service\Office\AccessRequest\AccessRequestDecider;
use Bitrix\StaffTrack\Internals\Exception\InvalidDtoException;
use Bitrix\StaffTrack\Public\Provider\OfficeAccessProvider;

/**
 * A decision on a request to see the staff of an office, taken on the screen of its access by any member of the
 * circle that manages offices, whether or not the confirmation reached them. The decision is the one a button of
 * the confirmation takes ({@see DecideAccessRequest}): the first decision under the revision is final, and only
 * the one that won is announced. The office is not held: the decision is a conditional transition of the request.
 */
class DecideAccessRequestOnScreen extends AbstractCommand
{
	protected OfficeAccessRequestRepository $officeAccessRequestRepository;
	protected AccessRequestDecider $accessRequestDecider;
	protected OfficeAccessProvider $officeAccessProvider;

	protected function init(): void
	{
		parent::init();

		$this->officeAccessRequestRepository = new OfficeAccessRequestRepository();
		$this->accessRequestDecider = new AccessRequestDecider(
			$this->officeAccessRequestRepository,
			changeNotifier: $this->changeNotifier,
		);
		$this->officeAccessProvider = new OfficeAccessProvider();
	}

	/**
	 * @param OfficeDto $officeDto
	 * @param int $requestId
	 * @param int $revision the revision of the request the screen showed
	 * @param bool $approve
	 * @return Result data: array{approved: bool, state: array|null} - state as
	 *     {@see \Bitrix\StaffTrack\Item\OfficeAccessState::toArray()} gives it, null when it could not be read
	 */
	public function execute(OfficeDto $officeDto, int $requestId = 0, int $revision = 0, bool $approve = false): Result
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

		// The screen may show a request opened a moment ago, which a replica does not hold yet.
		$this->useMasterOnly(true);

		try
		{
			$office = $this->officeRepository->getById($officeDto->id);
			$request = $office === null || $requestId <= 0
				? null
				: $this->officeAccessRequestRepository->findById($requestId);
		}
		finally
		{
			$this->useMasterOnly(false);
		}

		if ($office === null)
		{
			return $result->addError($this->getNotFoundError());
		}

		if (
			$request === null
			|| $request['officeId'] !== $officeDto->id
			|| $request['status'] !== OfficeAccessRequestStatus::PENDING
			|| $request['revision'] !== $revision
		)
		{
			return $result->addError($this->getClosedError($this->readState($officeDto->id)));
		}

		if ($request['userId'] === $this->userId)
		{
			return $result->addError(
				new Error('Nobody may decide on their own request', OfficeErrorCode::ACCESS_REQUEST_OWN),
			);
		}

		$isDecided = $this->accessRequestDecider->decide(
			[
				'id' => $request['id'],
				'officeId' => $request['officeId'],
				'userId' => $request['userId'],
				'revision' => $revision,
				'officeTitle' => (string)$office->getTitle(),
			],
			$approve,
			$this->userId,
		);

		$state = $this->readState($officeDto->id);

		if (!$isDecided)
		{
			return $result->addError($this->getClosedError($state));
		}

		return $result->setData([
			'approved' => $approve,
			'state' => $state,
		]);
	}

	protected function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	private function getClosedError(?array $state): Error
	{
		return new Error(
			'The request is no longer waiting for a decision',
			OfficeErrorCode::ACCESS_REQUEST_CLOSED,
			['state' => $state],
		);
	}

	/**
	 * Read on the master, which alone holds the decision for sure by now. A failure of the reading takes nothing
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
