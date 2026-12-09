<?php

namespace Bitrix\StaffTrack\Internal\Service\Office\AccessRequest;

use Bitrix\StaffTrack\Internal\Integration\Im\OfficeAccessNotifier;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessRequestRepository;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeChangeNotifier;

/**
 * Decides a request to see the staff of an office, the same way whether the decision is taken by a button of
 * the confirmation or on the screen of the access. Who may decide is the business of the caller.
 *
 * The first decision is final: one conditional transition takes the request out of pending under the revision
 * it is decided for, without a lock of the office. Only the decision that won it is announced: the deciders
 * lose the confirmations of the revision, the requester is told the outcome on behalf of the decider and is
 * pushed the office. The decision is written before anybody is told, so a failure of the messenger or of the
 * push channel is logged and takes nothing back. A decision that lost changes nothing and tells nobody anything.
 */
class AccessRequestDecider
{
	private OfficeAccessRequestRepository $requestRepository;
	private OfficeAccessNotifier $notifier;
	private OfficeChangeNotifier $changeNotifier;

	public function __construct(
		?OfficeAccessRequestRepository $requestRepository = null,
		?OfficeAccessNotifier $notifier = null,
		?OfficeChangeNotifier $changeNotifier = null,
	)
	{
		$this->requestRepository = $requestRepository ?? new OfficeAccessRequestRepository();
		$this->notifier = $notifier ?? new OfficeAccessNotifier();
		$this->changeNotifier = $changeNotifier ?? new OfficeChangeNotifier();
	}

	/**
	 * Decides a pending request of the given revision and announces the decision when it won.
	 *
	 * @param array{id: int, officeId: int, userId: int, revision: int, officeTitle: string} $request the request
	 *     under the revision it is decided for, with the title of its office for the outcome
	 * @param bool $approve
	 * @param int $deciderId
	 * @return bool false when somebody decided the request first, it was asked again or annulled since, or it is
	 *     gone
	 */
	public function decide(array $request, bool $approve, int $deciderId): bool
	{
		if ($deciderId <= 0 || $request['id'] <= 0 || $request['revision'] <= 0)
		{
			return false;
		}

		if (!$this->requestRepository->decide($request['id'], $request['revision'], $approve, $deciderId))
		{
			return false;
		}

		$this->announce($request, $approve, $deciderId);

		return true;
	}

	protected function logFailure(string $operation, string $reason): void
	{
		AddMessage2Log(static::class . '::' . $operation . ' failed: ' . $reason, 'stafftrack');
	}

	/**
	 * @param array{id: int, officeId: int, userId: int, revision: int, officeTitle: string} $request
	 */
	private function announce(array $request, bool $approve, int $deciderId): void
	{
		$this->runQuietly(
			'dropRequest',
			fn () => $this->notifier->dropRequest($request['id'], $request['revision']),
		);
		$this->runQuietly(
			'sendResult',
			fn () => $this->notifier->sendResult(
				$approve ? OfficeAccessNotifier::RESULT_APPROVED : OfficeAccessNotifier::RESULT_REJECTED,
				$request['userId'],
				$request['officeId'],
				$request['officeTitle'],
				$deciderId,
			),
		);
		$this->runQuietly(
			'notifyAccessChanged',
			fn () => $this->changeNotifier->notifyAccessChanged($request['userId'], $request['officeId']),
		);
	}

	private function runQuietly(string $operation, callable $announcement): void
	{
		try
		{
			$announcement();
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($operation, $this->describeThrowable($exception));
		}
	}

	/**
	 * The class of a failure and the frame it was raised in, never its message: a failure of the storage
	 * carries the query, and the query carries the text of the notification.
	 */
	private function describeThrowable(\Throwable $exception): string
	{
		return $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine();
	}
}
