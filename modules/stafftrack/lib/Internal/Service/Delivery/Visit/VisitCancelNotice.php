<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Im\VisitCancelNotifier;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitEventRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;

/**
 * The notice of the logistician that the manager cancelled a visit that stays in its run, and that he restored it,
 * given once the change is there for everybody. The commands leave it for past the hit: a hook of CRM may run them
 * in a transaction of its own, and a change that transaction takes back is to be told to nobody, while a message of
 * the messenger, once given, is pushed out whatever becomes of the transaction.
 *
 * The visit is read anew from the master, and the notice is given only while the visit holds the very change it tells
 * of: a cancel by the manager at its moment, not marked by the logist and not told yet, or a restore at its moment.
 * The cancel told is marked with the one told, so a second job of the same cancel, or the agent of a cancel retried,
 * tells nobody twice. The restore leaves no mark: two restores of one second in one hit, the first taken back by the
 * transaction of CRM, are both told. No caller makes them: CRM restores an activity from its recycle bin once, and
 * a restore taken back is not made again in the same hit.
 *
 * A failure never leaves the notice: it is logged without the text of the failure, and the notice is not given.
 *
 * @phpstan-import-type StoredVisit from VisitRepository
 */
class VisitCancelNotice
{
	private const MARKED_STATUSES = [
		DeliveryActivitySource::STATUS_DELIVERED,
		DeliveryActivitySource::STATUS_NOT_DELIVERED,
	];

	private readonly VisitCancelNotifier $notifier;
	private readonly VisitNoticeRecipient $recipient;
	private readonly VisitRepository $visits;
	private readonly StopRepository $stops;

	public function __construct(
		?VisitCancelNotifier $notifier = null,
		?VisitNoticeRecipient $recipient = null,
		?VisitRepository $visits = null,
		?StopRepository $stops = null,
	)
	{
		$this->notifier = $notifier ?? new VisitCancelNotifier();
		$this->recipient = $recipient ?? new VisitNoticeRecipient();
		$this->visits = $visits ?? new VisitRepository();
		$this->stops = $stops ?? new StopRepository();
	}

	/**
	 * Tells of the cancel the manager made at the moment given. The one told is the one of the stop of the visit as
	 * it is now, who is the one the visit is in the hands of; once told, he is the one to tell of the restore.
	 */
	public function cancelled(int $visitId, int $managerId, DateTime $cancelledAt): void
	{
		$this->safely($visitId, function () use ($visitId, $managerId, $cancelledAt): void {
			$visit = $this->visits->get($visitId);
			if ($visit === null || !$this->awaitsNoticeOfCancel($visit, $managerId, $cancelledAt))
			{
				return;
			}

			$stop = $this->stops->listByActivityIds([$visitId])[$visitId] ?? null;
			if ($stop === null || ($stop['driverId'] === null && $stop['issueId'] === null))
			{
				// The visit has nobody in the run to hand it out.
				return;
			}

			$recipientId = $this->recipient->of($stop, $managerId);
			if ($recipientId !== null && $this->notifier->cancelled($recipientId, $managerId, $visit))
			{
				$this->visits->setCancelNotice($visitId, $recipientId);
			}
		});
	}

	public function removed(int $visitId, int $managerId, int $recipientId, int $eventId): void
	{
		$this->safely($visitId, function () use ($visitId, $managerId, $recipientId, $eventId): void {
			$visit = $this->visits->get($visitId);
			if (
				$visit === null
				|| $visit['state'] !== VisitRepository::STATE_CANCELLED
				|| $visit['cancelNoticeTo'] !== null
				|| (new VisitEventRepository())->latestId($visitId) !== $eventId
			)
			{
				return;
			}

			if ($this->notifier->removed($recipientId, $managerId, $visit))
			{
				$this->visits->setCancelNotice($visitId, $recipientId);
			}
		});
	}

	/**
	 * Tells of the restore the manager made at the moment given the one told of the cancel, unless he restored the
	 * visit himself. A visit off the deliveries is not in the hands of the logist any more, and nobody is told.
	 */
	public function restored(int $visitId, int $managerId, DateTime $restoredAt): void
	{
		$this->safely($visitId, function () use ($visitId, $managerId, $restoredAt): void {
			$visit = $this->visits->get($visitId);
			if (
				$visit === null
				|| $visit['state'] !== VisitRepository::STATE_ACTIVE
				|| $visit['cancelledBy'] !== null
				|| !$this->isAt($visit['cancelledAt'], $restoredAt)
			)
			{
				return;
			}

			$recipientId = $visit['cancelNoticeTo'];
			if ($recipientId !== null && $recipientId !== $managerId)
			{
				$this->notifier->restored($recipientId, $managerId, $visit);
			}
		});
	}

	protected function logFailure(string $reason): void
	{
		AddMessage2Log(static::class . ' failed: ' . $reason, 'stafftrack');
	}

	/**
	 * @param \Closure(): void $notice
	 */
	private function safely(int $visitId, \Closure $notice): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$notice();
		}
		catch (\Throwable $exception)
		{
			// The class and the frame only: a failure of the storage carries the query, and the query the visit.
			$this->logFailure(
				'the notice of visit ' . $visitId . ': '
					. $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine()
			);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * The visit stays in its run under the cancel of this manager at this moment, not marked by the logist, and
	 * nobody is told of the cancel yet: the cancel clears the one told of an earlier cancel.
	 *
	 * @param StoredVisit $visit
	 */
	private function awaitsNoticeOfCancel(array $visit, int $managerId, DateTime $cancelledAt): bool
	{
		return $visit['state'] === VisitRepository::STATE_ACTIVE
			&& $visit['cancelledBy'] === $managerId
			&& $this->isAt($visit['cancelledAt'], $cancelledAt)
			&& !in_array($visit['deliveryStatus'], self::MARKED_STATUSES, true)
			&& $visit['cancelNoticeTo'] === null
		;
	}

	/**
	 * The moment as the visit keeps it: to the second, by the time of the zone of the server, the way the storage
	 * writes it ({@see \Bitrix\Main\DB\SqlHelper::convertToDbDateTime}). Not by the timestamp: a time kept without its
	 * zone in the hour the clock goes back is read as of one of its two passes, which one depends on PHP, and a moment
	 * of the other pass is an hour off it.
	 */
	private function isAt(?DateTime $stored, DateTime $moment): bool
	{
		return $stored !== null && $this->asStored($stored) === $this->asStored($moment);
	}

	private function asStored(DateTime $moment): string
	{
		return (clone $moment)->setDefaultTimeZone()->format('Y-m-d H:i:s');
	}
}
