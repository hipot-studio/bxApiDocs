<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Entity\Thumbnail\ThumbnailQueueItem;
use Bitrix\Disk\Internal\Enum\Thumbnail\SendOutcome;
use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Disk\Internal\Repository\Thumbnail\ThumbnailQueueRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;
use Bitrix\Transformer\Command;
use Psr\Log\LoggerInterface;

/**
 * One tick of the queue of background thumbnails. Video and documents go to the transformer within budgets
 * kept below the limits of its controller, the rest of those limits stays for the viewer and other modules;
 * svg is rendered here, a few per tick. The tick is bounded in time as a whole, since an agent may run on a hit.
 * A kind that is switched off, or that the transformer cannot take, waits in the queue without spending attempts.
 */
final class ThumbnailDispatcher
{
	private const BATCH_SIZE = 50;
	private const MAX_BATCHES = 20;
	private const SENT_TIMEOUT_PORTION = 100;
	private const CLEANUP_PORTION = 500;

	/** How many ids of the queue one tick looks through for refusals of removed files. */
	public const FAILED_CLEANUP_ID_WINDOW = 5000;
	private const FAILED_CLEANUP_PERIOD = 86400;
	public const OPTION_FAILED_CLEANUP_AT = 'thumbnail_failed_cleanup_at';
	public const OPTION_FAILED_CLEANUP_CURSOR = 'thumbnail_failed_cleanup_cursor';

	private const BUDGET_WINDOW = '-5 minutes';
	private const DAILY_WINDOW = '-1 day';

	private readonly ThumbnailQueueRepository $repository;
	private readonly TransformerSender $sender;
	private readonly SvgThumbnailRasterizer $rasterizer;
	private readonly ThumbnailOutcomeRecorder $recorder;
	private readonly ThumbnailReadyNotifier $notifier;
	private readonly LoggerInterface $logger;
	/** @var \Closure(): float */
	private readonly \Closure $clock;

	private int $totalLeft = 0;
	private int $videoLeft = 0;
	private int $svgLeft = 0;
	/** @var array<string, true> kinds stopped until the end of the tick, by value */
	private array $stoppedKinds = [];

	/**
	 * @param (\Closure(): float)|null $clock Seconds, as microtime(true) gives them.
	 */
	public function __construct(
		?ThumbnailQueueRepository $repository = null,
		?TransformerSender $sender = null,
		?SvgThumbnailRasterizer $rasterizer = null,
		?ThumbnailReadyNotifier $notifier = null,
		?\Closure $clock = null,
		?LoggerInterface $logger = null,
	)
	{
		$this->repository = $repository ?? new ThumbnailQueueRepository();
		$this->sender = $sender ?? new TransformerSender();
		$this->rasterizer = $rasterizer ?? new SvgThumbnailRasterizer();
		$this->recorder = new ThumbnailOutcomeRecorder($this->repository);
		$this->notifier = $notifier ?? new ThumbnailReadyNotifier();
		$this->clock = $clock ?? static fn(): float => microtime(true);
		$this->logger = $logger ?? LoggerFactory::create(id: 'thumbnail', feature: 'thumbnail');
	}

	public function dispatch(): DispatchReport
	{
		$report = new DispatchReport();
		$deadline = ($this->clock)() + ThumbnailSettings::getTickSeconds();

		$this->retryStaleSent($report);

		// The agent runs every minute on every portal: with nothing due, budgets and kinds are not even read.
		if (!$this->repository->hasPendingDue(new DateTime()))
		{
			$this->cleanup($report);

			return $report;
		}

		$this->initBudgets();

		for ($batch = 0; $batch < self::MAX_BATCHES; $batch++)
		{
			// A batch of useless rows sends nothing, yet the deletion spends the tick too.
			if ($batch > 0 && ($this->clock)() >= $deadline)
			{
				$report->stoppedByTime = true;
				break;
			}

			$items = $this->repository->findPending(self::BATCH_SIZE, $this->getKindsToProcess());
			if (empty($items))
			{
				break;
			}

			foreach ($this->dropUseless($items, $report) as $item)
			{
				$kind = $item->getKind();
				if ($kind === null || !in_array($kind, $this->getKindsToProcess(), true))
				{
					continue;
				}

				$timeLeft = $deadline - ($this->clock)();
				if ($timeLeft <= 0)
				{
					$report->stoppedByTime = true;
					break 2;
				}
				if ($kind === ThumbnailKind::Svg && $timeLeft < SvgThumbnailRasterizer::MAX_CONVERSION_TIME)
				{
					$report->stoppedByTime = true;
					$this->stoppedKinds[$kind->value] = true;

					continue;
				}

				$this->process($item, $report);
			}
		}

		$this->cleanup($report);

		return $report;
	}

	private function process(ThumbnailQueueItem $item, DispatchReport $report): void
	{
		try
		{
			if ($item->getKind() === ThumbnailKind::Svg)
			{
				$this->rasterize($item, $report);
			}
			else
			{
				$this->send($item, $report);
			}
		}
		catch (\Throwable $exception)
		{
			$this->logger->error('Thumbnail queue row failed: {message}', [
				'message' => $exception->getMessage(),
				'fileId' => $item->getFileId(),
			]);

			$this->recordSafely($item, SendOutcome::Retry);
			$report->retried++;
		}
	}

	private function send(ThumbnailQueueItem $item, DispatchReport $report): void
	{
		$kind = $item->getKind();
		$outcome = $this->sender->send($item);

		if ($outcome === SendOutcome::Dropped)
		{
			$this->recorder->record($item, $outcome);
			$report->dropped++;

			return;
		}

		if ($outcome === SendOutcome::Disabled)
		{
			$this->stoppedKinds[$kind->value] = true;
			$this->recorder->record($item, $outcome);

			return;
		}

		$this->totalLeft--;
		if ($kind === ThumbnailKind::Video)
		{
			$this->videoLeft--;
		}

		if ($outcome === SendOutcome::Retry && $item->getErrorCode() === Command::ERROR_CONTROLLER_LIMIT_EXCEED)
		{
			// The controller counts every command of the portal: the next ones of the kind would be refused too.
			$this->stoppedKinds[$kind->value] = true;
		}

		$this->recorder->record($item, $outcome);
		match ($outcome)
		{
			SendOutcome::Sent => $report->sent++,
			SendOutcome::Retry => $report->retried++,
			default => $report->failed++,
		};
	}

	private function rasterize(ThumbnailQueueItem $item, DispatchReport $report): void
	{
		$this->svgLeft--;

		$result = $this->rasterizer->rasterize((int)$item->getFileId());
		if (!$result->isSuccess())
		{
			$this->recorder->record($item, SendOutcome::Fail);
			$report->failed++;

			return;
		}

		$this->recorder->recordDone($item);
		$report->done++;
		$this->notifier->notify((int)$item->getFileId());
	}

	/**
	 * A command sent long ago without a callback is lost: it is ordered again as a temporary refusal.
	 */
	private function retryStaleSent(DispatchReport $report): void
	{
		$before = (new DateTime())->add('-' . ThumbnailSettings::getSentTimeoutSeconds() . ' seconds');
		foreach ($this->repository->findSentBefore($before, self::SENT_TIMEOUT_PORTION) as $item)
		{
			$this->recordSafely($item, SendOutcome::Retry);
			$report->retried++;
		}
	}

	private function initBudgets(): void
	{
		$this->stoppedKinds = [];
		$this->svgLeft = ThumbnailSettings::getSvgPerTick();
		$this->totalLeft = 0;
		$this->videoLeft = 0;

		$isVideoEnabled = ThumbnailSettings::isKindEnabled(ThumbnailKind::Video);
		$isDocumentEnabled = ThumbnailSettings::isKindEnabled(ThumbnailKind::Document);
		if (!$isVideoEnabled && !$isDocumentEnabled)
		{
			return;
		}

		$windowStart = (new DateTime())->add(self::BUDGET_WINDOW);
		$this->totalLeft = min(
			ThumbnailSettings::getTotalBudgetPer5Minutes() - $this->repository->countSentSince($windowStart),
			ThumbnailSettings::getDailyBudget()
				- $this->repository->countSendsSince((new DateTime())->add(self::DAILY_WINDOW)),
		);

		if ($isVideoEnabled)
		{
			$this->videoLeft = ThumbnailSettings::getVideoBudgetPer5Minutes()
				- $this->repository->countSentSince($windowStart, ThumbnailKind::Video)
			;
		}
	}

	/**
	 * @return ThumbnailKind[]
	 */
	private function getKindsToProcess(): array
	{
		$kinds = [];
		foreach (ThumbnailKind::cases() as $kind)
		{
			if (isset($this->stoppedKinds[$kind->value]) || !ThumbnailSettings::isKindEnabled($kind))
			{
				continue;
			}

			$hasBudget = match ($kind)
			{
				ThumbnailKind::Svg => $this->svgLeft > 0,
				ThumbnailKind::Video => $this->totalLeft > 0 && $this->videoLeft > 0,
				ThumbnailKind::Document => $this->totalLeft > 0,
			};
			if ($hasBudget)
			{
				$kinds[] = $kind;
			}
		}

		return $kinds;
	}

	/**
	 * Rows of a removed file or object have nothing to build, rows of a file with a picture have nothing to wait for.
	 *
	 * @param ThumbnailQueueItem[] $items
	 * @return ThumbnailQueueItem[]
	 */
	private function dropUseless(array $items, DispatchReport $report): array
	{
		$fileIds = array_map(static fn(ThumbnailQueueItem $item): int => (int)$item->getFileId(), $items);
		$objectIds = array_map(static fn(ThumbnailQueueItem $item): int => (int)$item->getObjectId(), $items);

		$existingFileIds = array_flip($this->repository->findExistingFileIds($fileIds));
		$existingObjectIds = array_flip($this->repository->findExistingObjectIds($objectIds));
		$fileIdsWithPreview = array_flip($this->repository->findFileIdsWithPreviewImage($fileIds));

		$useful = [];
		$uselessIds = [];
		foreach ($items as $item)
		{
			$fileId = (int)$item->getFileId();
			if (
				isset($existingFileIds[$fileId])
				&& isset($existingObjectIds[(int)$item->getObjectId()])
				&& !isset($fileIdsWithPreview[$fileId])
			)
			{
				$useful[] = $item;

				continue;
			}

			$uselessIds[] = (int)$item->getId();
		}

		$this->repository->deleteByIds($uselessIds);
		$report->dropped += count($uselessIds);

		return $useful;
	}

	/**
	 * Done rows go after the retention; refusals stay while their b_file lives, so a file is never queued again.
	 */
	private function cleanup(DispatchReport $report): void
	{
		try
		{
			$before = (new DateTime())->add('-' . ThumbnailSettings::getRetentionDays() . ' days');
			$report->cleaned += $this->repository->deleteDoneBefore($before, self::CLEANUP_PORTION);
			$report->cleaned += $this->cleanupFailedOfMissingFiles();
		}
		catch (\Throwable $exception)
		{
			$this->logger->error('Thumbnail queue cleanup failed: {message}', [
				'message' => $exception->getMessage(),
			]);
		}
	}

	/**
	 * Refusals of removed b_file go in a pass over the ids of the queue started once a day,
	 * a window of ids per tick; the place of the pass is kept in an option between the ticks.
	 */
	private function cleanupFailedOfMissingFiles(): int
	{
		$moduleId = Driver::INTERNAL_MODULE_ID;
		$cursor = (string)Option::get($moduleId, self::OPTION_FAILED_CLEANUP_CURSOR, '');
		if ($cursor === '')
		{
			$lastPass = (int)Option::get($moduleId, self::OPTION_FAILED_CLEANUP_AT, 0);
			if (time() - $lastPass < self::FAILED_CLEANUP_PERIOD)
			{
				return 0;
			}

			$bounds = $this->repository->findIdBounds();
			if ($bounds === null)
			{
				Option::set($moduleId, self::OPTION_FAILED_CLEANUP_AT, (string)time());

				return 0;
			}
			$cursor = $bounds[0] - 1;
		}

		$afterId = (int)$cursor;
		$lastId = $afterId + self::FAILED_CLEANUP_ID_WINDOW;
		$deleted = $this->repository->deleteFailedOfMissingFiles($afterId, $lastId);

		$maxId = $this->repository->findIdBounds()[1] ?? 0;
		if ($lastId >= $maxId)
		{
			Option::delete($moduleId, ['name' => self::OPTION_FAILED_CLEANUP_CURSOR]);
			Option::set($moduleId, self::OPTION_FAILED_CLEANUP_AT, (string)time());
		}
		else
		{
			Option::set($moduleId, self::OPTION_FAILED_CLEANUP_CURSOR, (string)$lastId);
		}

		return $deleted;
	}

	private function recordSafely(ThumbnailQueueItem $item, SendOutcome $outcome): void
	{
		try
		{
			$this->recorder->record($item, $outcome);
		}
		catch (\Throwable $exception)
		{
			$this->logger->error('Thumbnail queue row could not be saved: {message}', [
				'message' => $exception->getMessage(),
				'fileId' => $item->getFileId(),
			]);
		}
	}
}
