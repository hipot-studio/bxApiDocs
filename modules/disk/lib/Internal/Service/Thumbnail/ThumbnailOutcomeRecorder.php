<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\Internal\Entity\Thumbnail\ThumbnailQueueItem;
use Bitrix\Disk\Internal\Enum\Thumbnail\SendOutcome;
use Bitrix\Disk\Internal\Model\ThumbnailQueueTable;
use Bitrix\Disk\Internal\Repository\Thumbnail\ThumbnailQueueRepository;
use Bitrix\Main\Type\DateTime;

/**
 * Moves a queue row to the state an attempt ended with: the dispatcher and the transformer callback agree
 * on retries and refusals through it.
 */
final class ThumbnailOutcomeRecorder
{
	public function __construct(
		private readonly ThumbnailQueueRepository $repository = new ThumbnailQueueRepository(),
	)
	{
	}

	public function record(ThumbnailQueueItem $item, SendOutcome $outcome): void
	{
		if ($outcome === SendOutcome::Dropped)
		{
			$this->repository->dropHistoricalUpload($item);

			return;
		}

		$isResumed = in_array($item->getStatus(), ThumbnailQueueTable::RESUMED_STATUSES, true);
		$isLazyPending = $item->getStatus() === ThumbnailQueueTable::STATUS_LAZY_PENDING;

		match ($outcome)
		{
			SendOutcome::Sent => $item
				->setStatus($isResumed || $isLazyPending
					? ThumbnailQueueTable::STATUS_RESUMED_SENT
					: ThumbnailQueueTable::STATUS_SENT)
				->setSentAt(new DateTime())
				->setErrorCode(null)
			,
			SendOutcome::Retry => $this->scheduleRetry($item),
			SendOutcome::Fail => $item->setStatus($isResumed
				? ThumbnailQueueTable::STATUS_RESUMED_FAILED
				: ThumbnailQueueTable::STATUS_FAILED),
			SendOutcome::Disabled => $item->setStatus($this->getPendingStatus($item)),
		};

		$this->repository->save($item);
	}

	public function recordDone(ThumbnailQueueItem $item): void
	{
		$item
			->setStatus(in_array($item->getStatus(), ThumbnailQueueTable::RESUMED_STATUSES, true)
				? ThumbnailQueueTable::STATUS_RESUMED_DONE
				: ThumbnailQueueTable::STATUS_DONE)
			->setErrorCode(null)
		;

		$this->repository->save($item);
	}

	/**
	 * Every failed attempt waits the interval of its number; the attempt after the last interval is final.
	 */
	private function scheduleRetry(ThumbnailQueueItem $item): void
	{
		$isResumed = in_array($item->getStatus(), ThumbnailQueueTable::RESUMED_STATUSES, true);
		$pendingStatus = $this->getPendingStatus($item);
		$attempts = $item->getAttempts() + 1;
		$item->setAttempts($attempts);

		$intervals = ThumbnailSettings::getRetryIntervals();
		if ($attempts > count($intervals))
		{
			$item->setStatus($isResumed
				? ThumbnailQueueTable::STATUS_RESUMED_FAILED
				: ThumbnailQueueTable::STATUS_FAILED);

			return;
		}

		$item
			->setStatus($pendingStatus)
			->setNotBefore((new DateTime())->add('+' . $intervals[$attempts - 1] . ' seconds'))
		;
	}

	private function getPendingStatus(ThumbnailQueueItem $item): int
	{
		if (in_array($item->getStatus(), ThumbnailQueueTable::RESUMED_STATUSES, true))
		{
			return ThumbnailQueueTable::STATUS_RESUMED_PENDING;
		}

		return $item->getStatus() === ThumbnailQueueTable::STATUS_LAZY_PENDING
			? ThumbnailQueueTable::STATUS_LAZY_PENDING
			: ThumbnailQueueTable::STATUS_PENDING
		;
	}
}
