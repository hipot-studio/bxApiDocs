<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Main\Type\DateTime;

/**
 * The state of a source of the scanner, kept between passes: one cursor walks the queue of the source round for
 * every subscription of the source.
 *
 * The cursor is the last candidate the passes got past: the moment, the run and the key of the episode, without
 * the source template and the row of the source; null - the head of the queue. The circle is the walk of the
 * queue from the head the cursor is in; the length of the last one sets how long the deferrals of the source live.
 * A band of a threshold is read from its own position ({@see RunScanBandPosition}). A window is estimated as the most
 * costly of the last windows of the source.
 *
 * A subscription that lags behind the cursor is read from its own position ({@see RunScanLag}). The source catches up
 * while its windows are stopped by the limits of the delivery or a subscription lags; a delivery is estimated by the
 * cost kept from the passes before.
 */
final class RunScanSourceState
{
	/**
	 * The windows the estimate of a window is the most costly of: about a pass of windows, so that a window dearer than
	 * the run of the windows before it - the head of a new circle, a cold page - holds the estimate up for the next
	 * pass as well, and a window of a cost gone by stops holding it within a pass or two.
	 */
	public const WINDOW_COST_HISTORY = 8;

	public ?RunScanCandidate $cursor;
	public ?DateTime $circleStartedAt;
	public ?DateTime $lastPassAt;

	/** @var array<int, RunScanBandPosition> by threshold in seconds */
	public array $bandPositions;

	/** @var list<int> the costs of the last windows of the source, ms, the oldest first */
	public array $windowCosts;

	/** @var array<int, RunScanLag> by id of the subscription */
	public array $lags;

	/**
	 * @param array<int, RunScanBandPosition> $bandPositions
	 * @param bool $isStored whether the state was read from its row
	 * @param list<int> $windowCosts
	 * @param array<int, RunScanLag> $lags
	 * @param int $deliveryCostMs the estimate of a delivery, ms; 0 - none yet
	 */
	public function __construct(
		public readonly string $triggerType,
		?RunScanCandidate $cursor = null,
		?DateTime $circleStartedAt = null,
		public bool $isCircleDue = false,
		?DateTime $lastPassAt = null,
		public int $windowCostMs = 0,
		public readonly bool $isStored = false,
		public int $circleSeconds = 0,
		array $bandPositions = [],
		array $windowCosts = [],
		array $lags = [],
		public bool $isCatchingUp = false,
		public int $deliveryCostMs = 0,
	)
	{
		$this->cursor = $cursor;
		$this->circleStartedAt = $circleStartedAt === null ? null : clone $circleStartedAt;
		$this->lastPassAt = $lastPassAt === null ? null : clone $lastPassAt;
		$this->bandPositions = $bandPositions;
		$this->windowCosts = array_slice(array_values($windowCosts), -self::WINDOW_COST_HISTORY);
		$this->lags = $lags;
	}

	/**
	 * The deferrals of the source live max(the recheck period, the last circle): a run waiting legally is unpacked
	 * not more often than once a circle. The circle is counted up to {@see RunScanSettings::CIRCLE_CAP_RECHECKS}
	 * periods, a length written before the cap included.
	 */
	public function getDeferralSeconds(int $recheckSeconds): int
	{
		$circleSeconds = min($this->circleSeconds, RunScanSettings::CIRCLE_CAP_RECHECKS * $recheckSeconds);

		return max($recheckSeconds, $circleSeconds);
	}
}
