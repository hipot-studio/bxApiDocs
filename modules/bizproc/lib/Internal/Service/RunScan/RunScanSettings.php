<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Main\Config\Option;

/**
 * The numbers of the run scanner. Each one is a constant a hidden option of the module may override;
 * a value that is not a positive integer falls back to the constant.
 */
final class RunScanSettings
{
	public const INTERVAL_SECONDS = 300;
	public const MIN_THRESHOLD_SECONDS = 900;
	public const BATCH_SIZE = 100;
	public const WINDOW_LIMIT = 20;
	public const WINDOW_ROWS = 20000;
	public const PORTION_RUNS = 1000;
	public const PORTION_MIN_RUNS = 100;
	public const PORTION_MARK_ROWS = 50000;
	public const QUOTA_PER_SUBSCRIPTION = 10;
	public const LIMIT_PER_SOURCE = 50;
	public const BURST_LIMIT_PER_SOURCE = 300;
	public const UNPACK_LIMIT = 200;
	public const PASS_TIME_LIMIT_SECONDS = 20;
	/** The end of a pass after its last step, kept out of the time of its steps. */
	public const CLOSING_RESERVE_SECONDS = 0.25;
	public const RECHECK_SECONDS = 3600;
	/** The length of a circle the deferrals of a source live at most, in recheck periods. */
	public const CIRCLE_CAP_RECHECKS = 4;
	public const DELIVERY_ATTEMPTS = 3;
	public const CLEANUP_BATCH_SIZE = 500;
	public const CLEANUP_CONTINUE_SECONDS = 60;
	public const SUBSCRIPTION_CLEANUP_PORTION = 1000;

	private const MODULE_ID = 'bizproc';
	private const OPTION_PREFIX = 'run_scan_';

	/** The period of the pass agent. */
	public function getIntervalSeconds(): int
	{
		return $this->read('interval_seconds', self::INTERVAL_SECONDS);
	}

	/** The lowest N of a scanner node: three intervals of the agent. */
	public function getMinThresholdSeconds(): int
	{
		return $this->read('min_threshold_seconds', self::MIN_THRESHOLD_SECONDS);
	}

	/** Candidates of a subscription a read of a source holds at most: a window reads this many per subscription. */
	public function getBatchSize(): int
	{
		return $this->read('batch_size', self::BATCH_SIZE);
	}

	/** Windows of its queue a source reads in one pass at most; the time of the pass stops it sooner. */
	public function getWindowLimit(): int
	{
		return $this->read('window_limit', self::WINDOW_LIMIT);
	}

	/** Rows of its index a source reads at most for one window. */
	public function getWindowRows(): int
	{
		return $this->read('window_rows', self::WINDOW_ROWS);
	}

	/** Runs of a read decided at once: their marks are read by one query and held in memory together. */
	public function getPortionRuns(): int
	{
		return $this->read('portion_runs', self::PORTION_RUNS);
	}

	/** Runs a portion is split down to at most when its marks are too many. */
	public function getPortionMinRuns(): int
	{
		return $this->read('portion_min_runs', self::PORTION_MIN_RUNS);
	}

	/** Marks a portion may hold in memory: more of them, and the portion is split in halves. */
	public function getPortionMarkRows(): int
	{
		return $this->read('portion_mark_rows', self::PORTION_MARK_ROWS);
	}

	/** Firings of one subscription in one pass. */
	public function getQuotaPerSubscription(): int
	{
		return $this->read('quota_per_subscription', self::QUOTA_PER_SUBSCRIPTION);
	}

	/** Firings of all subscriptions of one source in one pass. */
	public function getLimitPerSource(): int
	{
		return $this->read('limit_per_source', self::LIMIT_PER_SOURCE);
	}

	/**
	 * Firings of one source in one pass at most while the budget of the pass lasts: beyond the limit the pass
	 * delivers a burst from the budget left after its reads. Never below the limit.
	 */
	public function getBurstLimitPerSource(): int
	{
		return max($this->getLimitPerSource(), $this->read('burst_limit_per_source', self::BURST_LIMIT_PER_SOURCE));
	}

	/** States of runs a source may unpack in a pass, below the ceiling of the burst. */
	public function getUnpackLimit(): int
	{
		return $this->read('unpack_limit', self::UNPACK_LIMIT);
	}

	/**
	 * States of runs a source unpacks in a pass at most: max(the unpack limit, the ceiling of the burst), so the
	 * burst is bounded by the share of the time of the source, not by the unpackings.
	 */
	public function getUnpackLimitPerSource(): int
	{
		return max($this->getUnpackLimit(), $this->getBurstLimitPerSource());
	}

	/** The time of one pass, shared by its sources and checked before every step of them. */
	public function getPassTimeLimitSeconds(): int
	{
		return $this->read('pass_time_limit_seconds', self::PASS_TIME_LIMIT_SECONDS);
	}

	/**
	 * The time of the steps of a pass: its time less the reserve of its end - the state of the sources and the
	 * subscriptions served written after the last step - so the pass as a whole stays within its time.
	 */
	public function getPassStepSeconds(): float
	{
		return max(1.0, $this->getPassTimeLimitSeconds() - self::CLOSING_RESERVE_SECONDS);
	}

	/** How long a legal wait found in the stall mode defers the next check of the run. */
	public function getRecheckSeconds(): int
	{
		return $this->read('recheck_seconds', self::RECHECK_SECONDS);
	}

	/**
	 * The length of a circle of the queue counted at most: an idle scanner (the flag off, the agent stopped) does not
	 * stretch the life of the deferrals of a source.
	 */
	public function getCircleCapSeconds(): int
	{
		return self::CIRCLE_CAP_RECHECKS * $this->getRecheckSeconds();
	}

	/** Delivery attempts started for one episode before it is marked failed. */
	public function getDeliveryAttempts(): int
	{
		return $this->read('delivery_attempts', self::DELIVERY_ATTEMPTS);
	}

	/** Rows the cleanup deletes at once. */
	public function getCleanupBatchSize(): int
	{
		return $this->read('cleanup_batch_size', self::CLEANUP_BATCH_SIZE);
	}

	/** The delay of the next step of a cleanup that has more to delete. */
	public function getCleanupContinueSeconds(): int
	{
		return $this->read('cleanup_continue_seconds', self::CLEANUP_CONTINUE_SECONDS);
	}

	/** Marks of a removed subscription its cleanup deletes at once. */
	public function getSubscriptionCleanupPortion(): int
	{
		return $this->read('subscription_cleanup_portion', self::SUBSCRIPTION_CLEANUP_PORTION);
	}

	private function read(string $name, int $default): int
	{
		$value = filter_var(
			Option::get(self::MODULE_ID, self::OPTION_PREFIX . $name, ''),
			FILTER_VALIDATE_INT,
			['options' => ['min_range' => 1]],
		);

		return $value === false ? $default : $value;
	}
}
