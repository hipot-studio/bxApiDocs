<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanSubscriptionTable;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanMarkRepository;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanRefusalRepository;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanSourceStateRepository;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBatch;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBudget;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanQuery;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSubscription;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanPassResult;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Main\Type\DateTime;

/**
 * One source in a pass: its queue is read once for every subscription of it, from the cursor of the source
 * ({@see RunScanSourceState}), and what is read is decided for all of them ({@see RunScanCandidateDecider}). Within
 * the share of the time of the pass the source has ({@see RunScanBudget::share()}), each step started only if its
 * estimate fits the time left, in this order:
 * 1. the list of retries: the episodes whose delivery failed are read again by the moment they are counted from;
 * 2. the catch-ups of the pairs whose right came back: a batch of the runs of the template of a pair each;
 * 3. the bands: every threshold of the source has its band read from its position up to now - the threshold, so a
 *    run idle for a subscription fires not later than its threshold and the interval of the agent wherever the
 *    cursor is; a new threshold starts its band an interval back;
 * 4. the windows of the queue from the cursor, while the estimate of a window fits into the time left, not more of
 *    them than the limit of windows, and only while a subscription may still fire: past the ceiling of the burst of
 *    the source or the quotas of the burst of all its subscriptions a window would only stop at once, so the reading
 *    stops and the next pass goes on from the cursor;
 * 5. the burst: the firings decided past the quota and the limit in the reads, while the time lasts.
 * A window decided whole moves the cursor to its end; a window decided in part - the time is over, a pair waits for
 * the quota, the limit or the ceiling - moves it to the end of its decided prefix, and so does a band its position; a
 * firing kept for the burst and not delivered puts the cursor or the position of its read back before it. At the end
 * of the queue the cursor stays on the tail, and a new circle from the head starts in the same pass when the runs
 * behind the cursor may be candidates again ({@see self::isNewCircleDue()}); a tail with firings kept for the burst
 * holds the new circle until they are delivered, one pass more at most ({@see self::finishHeldCircle()}).
 */
final class RunScanSourcePass
{
	private const SERVED_CHUNK_SIZE = 500;
	/** Catch-ups of the queue a pass holds at once. */
	private const CATCH_UP_PAGE = 100;
	/** The part of its estimate a window not read for the estimate takes off it: a broken estimate decays. */
	private const COST_DECAY_DIVISOR = 4;

	private RunScanSourceState $state;
	private RunScanCandidateDecider $decider;

	/** @var array<int, RunScanPassTurn> by id of the subscription, in the order of the round */
	private array $turns = [];

	/** The queue has been read from its head in this pass. */
	private bool $isCircleStarted = false;

	/** A new circle was due at the end of the queue and waits for the burst of the tail. */
	private bool $isCircleHeld = false;

	/** A new circle was due before the pass, held by the pass before for the burst of its tail among other reasons. */
	private bool $wasCircleDue = false;

	/** The reads of the windows of the current circle in the pass. */
	private RunScanReadTrail $windowTrail;

	/**
	 * The estimate of the time a read of a band, a retry or a catch-up takes in the pass, ms: it starts from the one
	 * of a window, a read of the same index.
	 */
	private int $readCostMs = 0;

	/** @var array<int, true> the thresholds of all the subscriptions of the source, the refused ones included */
	private array $sourceThresholds = [];

	/**
	 * @var array<int, array{start: RunScanBandPosition, end: RunScanBandPosition, trail: RunScanReadTrail}> the bands
	 * read in the pass by threshold
	 */
	private array $bands = [];

	/** @var list<array{id: int, trail: RunScanReadTrail, batch: RunScanBatch}> the catch-ups decided in the pass */
	private array $catchUps = [];

	/**
	 * @param list<RunScanPassSubscription> $items the allowed subscriptions of the source, in the order of the round
	 * @param RunScanBudget $budget the share of the source in the pass
	 * @param RunScanSourceState|null $state the state of the source read for the pass, read by the pass if null
	 * @param list<int>|null $sourceThresholds the thresholds of all the subscriptions of the source, the ones refused
	 * in the pass included, so the bands of their thresholds keep their positions; null - the ones of $items
	 */
	public function __construct(
		private readonly string $triggerType,
		private readonly RunScanSource $source,
		array $items,
		private readonly DateTime $now,
		private readonly RunScanBudget $budget,
		private readonly RunScanPassResult $result,
		private readonly ProcessControlEventService $service,
		private readonly RunScanSettings $settings,
		private readonly RunScanMarkRepository $marks,
		private readonly RunScanRefusalRepository $refusals,
		private readonly RunScanSourceStateRepository $sourceStates,
		private readonly RunScanDeliverer $deliverer,
		private readonly ?RunScanSourceState $readState = null,
		?array $sourceThresholds = null,
	)
	{
		foreach ($items as $item)
		{
			$this->turns[$item->getId()] = new RunScanPassTurn($item, $settings->getQuotaPerSubscription());
			$this->sourceThresholds[$item->subscription->conditions->thresholdSeconds] = true;
		}
		foreach ($sourceThresholds ?? [] as $threshold)
		{
			$this->sourceThresholds[(int)$threshold] = true;
		}
		$this->windowTrail = new RunScanReadTrail();
	}

	public function run(): void
	{
		$this->state = $this->readState ?? $this->sourceStates->get($this->triggerType);
		$this->decider = new RunScanCandidateDecider(
			$this->triggerType,
			$this->source,
			array_values($this->turns),
			$this->now,
			$this->budget,
			$this->result,
			$this->service,
			$this->marks,
			$this->deliverer,
			$this->settings,
			$this->getDeferralSeconds(),
		);
		if ($this->state->windowCosts === [] && $this->state->windowCostMs > 0)
		{
			// an estimate kept without the costs it was made of stands for them
			$this->state->windowCosts = [min($this->getCostCeilingMs(), $this->state->windowCostMs)];
		}
		$this->readCostMs = $this->getWindowCostMs();
		$this->wasCircleDue = $this->state->isCircleDue;
		if ($this->hasMaturedSubscription())
		{
			$this->state->isCircleDue = true;
		}

		$this->readRetries();
		$this->readCatchUps();
		$this->readBands();
		$this->readWindows();
		$this->decider->deliverBurst();
		$this->finishCatchUps();
		$this->finishBands();
		$this->finishHeldCircle();
		$this->finishWindows();

		$this->state->isCircleDue =
			$this->state->isCircleDue
			|| $this->decider->hasSkipped
			|| $this->decider->hasBroken
		;
		$this->state->lastPassAt = clone $this->now;
		$this->sourceStates->save($this->state);
		$this->markServed();
	}

	/** The base answered that the flag is off: the rest of the pass is skipped. */
	public function isFlagOff(): bool
	{
		return $this->decider->isFlagOff;
	}

	/**
	 * The failed deliveries are repeated by the next pass, not by a new circle: the runs are read again by a band of
	 * the moment they are counted from, and only their failed episodes are decided.
	 */
	private function readRetries(): void
	{
		if (!$this->decider->canGoOn())
		{
			return;
		}

		$retries = $this->marks->findRetries(array_keys($this->turns), $this->now, $this->settings->getBatchSize());
		$byMoment = [];
		foreach ($retries as $retry)
		{
			$turn = $this->turns[$retry['subscriptionId']] ?? null;
			if ($turn === null)
			{
				continue;
			}

			$moment = $retry['referenceAt']->getTimestamp();
			$pair = self::pairKey($turn->getId(), $retry['workflowId'], $retry['episodeKey']);
			$byMoment[$moment]['turns'][$turn->getId()] = $turn;
			$byMoment[$moment]['pairs'][$pair] = true;
		}
		ksort($byMoment);

		foreach ($byMoment as $moment => ['turns' => $turns, 'pairs' => $pairs])
		{
			if (!$this->readRetriesOf($moment, $turns, $pairs))
			{
				return;
			}
		}
	}

	/**
	 * The moment of the retries is read on by its position until all its retried pairs are read: the runs of the same
	 * moment delivered before them may fill a batch.
	 *
	 * @param array<int, RunScanPassTurn> $turns
	 * @param array<string, true> $pairs
	 * @return bool false - the time left does not fit a read
	 */
	private function readRetriesOf(int $moment, array $turns, array $pairs): bool
	{
		$isWanted = static fn(RunScanPassTurn $turn, RunScanCandidate $candidate): bool =>
			isset($pairs[self::pairKey($turn->getId(), $candidate->workflowId, $candidate->episodeKey)])
		;
		$left = $pairs;
		$after = null;
		$readsLeft = $this->settings->getWindowLimit();
		while ($left !== [] && $readsLeft > 0)
		{
			$readsLeft--;
			$batch = $this->fetch(RunScanQuery::band(
				self::subscriptionsOf($turns),
				$this->now,
				$this->getReadLimit($turns),
				DateTime::createFromTimestamp($moment - 1),
				DateTime::createFromTimestamp($moment),
				$after,
				$this->settings->getWindowRows(),
			));
			if ($batch === null)
			{
				return false;
			}

			$candidates = array_values($batch->candidates);
			$decided = $this->decider->decide($candidates, array_values($turns), $isWanted, null, $after);
			if ($decided < count($candidates))
			{
				// the rest is retried by the next pass
				return true;
			}

			foreach ($candidates as $candidate)
			{
				foreach ($turns as $turn)
				{
					unset($left[self::pairKey($turn->getId(), $candidate->workflowId, $candidate->episodeKey)]);
				}
			}
			$readUpTo = self::readUpToOf($batch, $candidates);
			if ($batch->isQueueEnd || $readUpTo === null)
			{
				return true;
			}

			$after = RunScanCandidateDecider::positionOf($readUpTo);
		}

		return true;
	}

	/**
	 * A catch-up reads a batch of the runs of the template of its pair a pass and decides them for its subscription;
	 * a batch decided whole and delivered moves it on, the end of the runs of the template ends it. The queue is read
	 * a page at a time, the oldest first: however many pairs got their right back, a pass holds one page, and the
	 * pages it has no time for wait for the next one.
	 */
	private function readCatchUps(): void
	{
		$afterId = 0;
		do
		{
			$page = $this->refusals->getCatchUps(array_keys($this->turns), $afterId, self::CATCH_UP_PAGE);
			foreach ($page as $catchUp)
			{
				$afterId = $catchUp['id'];
				if (!$this->readCatchUp($catchUp))
				{
					return;
				}
			}
		}
		while (count($page) === self::CATCH_UP_PAGE);
	}

	/**
	 * @param array{id: int, subscriptionId: int, sourceTemplateId: int, after: RunScanCandidate|null} $catchUp
	 * @return bool false - the time left does not fit a read
	 */
	private function readCatchUp(array $catchUp): bool
	{
		$turn = $this->turns[$catchUp['subscriptionId']] ?? null;
		$templateId = $catchUp['sourceTemplateId'];
		if ($turn === null)
		{
			// refused or not counting in this pass: the catch-up waits for it
			return true;
		}
		if (!in_array($templateId, $turn->item->subscription->sourceTemplateIds, true))
		{
			$this->refusals->finishCatchUp($catchUp['id']);

			return true;
		}

		$batch = $this->fetch(RunScanQuery::catchUp(
			$turn->item->subscription,
			$this->now,
			$this->settings->getBatchSize(),
			$templateId,
			$catchUp['after'],
		));
		if ($batch === null)
		{
			return false;
		}

		$candidates = array_values($batch->candidates);
		$trail = new RunScanReadTrail();
		$decided = $this->decider->decide(
			$candidates,
			[$turn],
			static fn(RunScanPassTurn $turn, RunScanCandidate $candidate): bool =>
				$candidate->sourceTemplateId === $templateId
			,
			$trail,
			$catchUp['after'],
		);
		if ($decided < count($candidates))
		{
			// the batch is read again by the next pass, the decided runs closed by their marks
			return true;
		}

		$this->catchUps[] = ['id' => $catchUp['id'], 'trail' => $trail, 'batch' => $batch];

		return true;
	}

	/**
	 * A catch-up whose batch had a firing kept for the burst and not delivered reads the batch again next pass.
	 */
	private function finishCatchUps(): void
	{
		foreach ($this->catchUps as ['id' => $id, 'trail' => $trail, 'batch' => $batch])
		{
			if ($trail->getRestart() !== null)
			{
				continue;
			}

			$readUpTo = $batch->readUpTo;
			if ($batch->isQueueEnd || $readUpTo === null)
			{
				$this->refusals->finishCatchUp($id);
			}
			else
			{
				$this->refusals->moveCatchUp($id, $readUpTo);
			}
		}
	}

	/**
	 * Every threshold of the source reads its band from its position up to now - the threshold: the runs that have
	 * become idle for it since the band was read, wherever the cursor of the queue is. A band not read through keeps
	 * its position at the end of its decided prefix, and the next pass goes on from there.
	 */
	private function readBands(): void
	{
		$byThreshold = [];
		foreach ($this->turns as $turn)
		{
			$byThreshold[$turn->getThresholdSeconds()][$turn->getId()] = $turn;
		}
		ksort($byThreshold);

		foreach ($byThreshold as $threshold => $turns)
		{
			$start =
				$this->state->bandPositions[$threshold]
				?? new RunScanBandPosition(DateTime::createFromTimestamp(
					$this->now->getTimestamp() - $threshold - $this->settings->getIntervalSeconds(),
				))
			;
			$trail = new RunScanReadTrail();
			$to = DateTime::createFromTimestamp($this->now->getTimestamp() - $threshold);
			$end = $this->readBand($turns, $start, $to, $trail);
			$this->bands[$threshold] = ['start' => $start, 'end' => $end, 'trail' => $trail];
		}
	}

	/**
	 * @param array<int, RunScanPassTurn> $turns
	 * @return RunScanBandPosition the position the band is read up to in the pass
	 */
	private function readBand(
		array $turns,
		RunScanBandPosition $start,
		DateTime $to,
		RunScanReadTrail $trail,
	): RunScanBandPosition
	{
		$from = $start->from;
		$after = $start->after;
		if ($after === null && $from->getTimestamp() >= $to->getTimestamp())
		{
			return $start;
		}

		$readsLeft = $this->settings->getWindowLimit();
		while ($readsLeft > 0)
		{
			$readsLeft--;
			$batch = $this->fetch(RunScanQuery::band(
				self::subscriptionsOf($turns),
				$this->now,
				$this->getReadLimit($turns),
				$from,
				$to,
				$after,
				$this->settings->getWindowRows(),
			));
			if ($batch === null)
			{
				break;
			}

			$candidates = array_values($batch->candidates);
			$decided = $this->decider->decide($candidates, array_values($turns), null, $trail, $after);
			if ($decided < count($candidates))
			{
				if ($decided > 0)
				{
					$after = RunScanCandidateDecider::positionOf($candidates[$decided - 1]);
				}

				break;
			}

			$readUpTo = self::readUpToOf($batch, $candidates);
			if ($batch->isQueueEnd || $readUpTo === null)
			{
				return new RunScanBandPosition($to);
			}

			$after = RunScanCandidateDecider::positionOf($readUpTo);
		}

		return new RunScanBandPosition($from, $after);
	}

	/**
	 * A band whose firing kept for the burst was not delivered goes on from before it. A threshold whose subscriptions
	 * are all refused in the pass keeps its position; the positions of the thresholds no subscription of the source has
	 * are dropped.
	 */
	private function finishBands(): void
	{
		$positions = array_intersect_key($this->state->bandPositions, $this->sourceThresholds);
		foreach ($this->bands as $threshold => ['start' => $start, 'end' => $end, 'trail' => $trail])
		{
			$restart = $trail->getRestart();
			$positions[$threshold] =
				$restart === null
					? $end
					: new RunScanBandPosition($start->from, $restart['before'] ?? $start->after)
			;
		}

		$this->state->bandPositions = $positions;
	}

	private function readWindows(): void
	{
		$windowsLeft = $this->settings->getWindowLimit();
		while ($windowsLeft > 0 && $this->decider->canGoOn())
		{
			$turns = $this->getActiveTurns();
			if (!$this->decider->canAnyTake($turns))
			{
				// a window would only get its candidates past: the next pass goes on from the cursor
				return;
			}
			if ($this->state->cursor === null && !$this->isCircleStarted)
			{
				// the queue is read from its head: a circle starts
				$this->startCircle(false);
			}
			// a window is a read at least, and it leaves the time of the delivery of the burst kept so far
			$windowCostMs = max($this->getWindowCostMs(), $this->readCostMs);
			if (!$this->budget->fits($windowCostMs + $this->decider->getBurstCostMs()))
			{
				$this->decayWindowCost();

				return;
			}

			$windowsLeft--;
			$startedAt = $this->budget->getTime();
			$after = $this->state->cursor;
			$batch = $this->source->fetch(RunScanQuery::window(
				self::subscriptionsOf($turns),
				$this->now,
				$this->getReadLimit($turns),
				$after,
				$this->settings->getWindowRows(),
			));
			$candidates = array_values($batch->candidates);
			$decided = $this->decider->decide($candidates, $turns, null, $this->windowTrail, $after);
			$this->estimateWindowCost(($this->budget->getTime() - $startedAt) * 1000);

			if ($decided < count($candidates))
			{
				// the time is over or a pair waits in the middle of the window: the next pass goes on after its
				// decided prefix
				if ($decided > 0)
				{
					$this->state->cursor = RunScanCandidateDecider::positionOf($candidates[$decided - 1]);
				}

				return;
			}

			$readUpTo = self::readUpToOf($batch, $candidates);
			if ($readUpTo !== null)
			{
				$this->state->cursor = RunScanCandidateDecider::positionOf($readUpTo);
			}
			if (!$batch->isQueueEnd && $readUpTo !== null)
			{
				continue;
			}

			// the end of the queue: the cursor stays on the tail unless a new circle is due
			if ($this->isCircleStarted || !$this->isNewCircleDue())
			{
				return;
			}
			if ($this->decider->hasKeptBurst() || $this->windowTrail->getRestart() !== null)
			{
				// a firing of the tail kept for the burst or given up holds its place: the new circle waits for the
				// burst ({@see self::finishHeldCircle()})
				$this->isCircleHeld = true;

				return;
			}

			$this->startCircle(true);
		}
	}

	/**
	 * A new circle held for the burst of the tail starts as soon as the burst is delivered, in the same pass. A tail
	 * not delivered holds it one pass more, not longer: the circle is marked due and a circle due before the pass is
	 * not held again, so a tail the next pass cannot deliver either is left to the new circle, which neither the
	 * circle nor the deferrals of the source wait for.
	 */
	private function finishHeldCircle(): void
	{
		if (!$this->isCircleHeld)
		{
			return;
		}

		if ($this->windowTrail->getRestart() === null || $this->wasCircleDue)
		{
			$this->startCircle(true);

			return;
		}

		$this->state->isCircleDue = true;
	}

	/**
	 * A window whose firing kept for the burst was not delivered puts the cursor back before it.
	 */
	private function finishWindows(): void
	{
		$restart = $this->windowTrail->getRestart();
		if ($restart !== null)
		{
			$this->state->cursor = $restart['before'];
		}
	}

	/**
	 * Whether a subscription of the pass has matured since the last pass: its N has passed since the moment it counts
	 * from. The runs idle since before it are behind the cursor and out of the band of its threshold, so it asks for a
	 * new circle, the circle its publication asked for having possibly started while it was still fresh.
	 */
	private function hasMaturedSubscription(): bool
	{
		$lastPassAt = $this->state->lastPassAt?->getTimestamp();
		if ($lastPassAt === null)
		{
			return false;
		}

		foreach ($this->turns as $turn)
		{
			$subscription = $turn->item->subscription;
			$maturedAt = $subscription->countedFrom->getTimestamp() + $subscription->conditions->thresholdSeconds;
			if ($maturedAt > $lastPassAt && $maturedAt <= $this->now->getTimestamp())
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * At the end of the queue a new circle from the head starts when the runs behind the cursor may be candidates
	 * again:
	 * - the recheck period has passed since the circle started, or no circle is known;
	 * - a new circle is due: candidates were got past without their decision (broken in their check or the marker,
	 *   got past by the base), a right of a whole subscription came back, a subscription was added, changed or has
	 *   matured;
	 * - a deferral of the source has expired since the circle started.
	 */
	private function isNewCircleDue(): bool
	{
		$startedAt = $this->state->circleStartedAt;
		if ($startedAt === null || $this->state->isCircleDue || $this->decider->hasSkipped)
		{
			return true;
		}

		if ($this->now->getTimestamp() - $startedAt->getTimestamp() >= $this->settings->getRecheckSeconds())
		{
			return true;
		}

		return $this->marks->hasDeferralExpiredSince(
			$this->triggerType,
			$startedAt,
			$this->now,
			$this->getDeferralSeconds(),
		);
	}

	/**
	 * A circle from the head covers whatever was got past before it: the circle is not due any more. A circle that
	 * starts at the end of the queue records the length of the one that is over, up to the cap of a circle: the
	 * deferrals of the source live max(the recheck period, it).
	 */
	private function startCircle(bool $isQueueEnd): void
	{
		$startedAt = $this->state->circleStartedAt;
		if ($isQueueEnd && $startedAt !== null)
		{
			$this->state->circleSeconds = min(
				max(0, $this->now->getTimestamp() - $startedAt->getTimestamp()),
				$this->settings->getCircleCapSeconds(),
			);
		}

		$this->isCircleStarted = true;
		$this->windowTrail = new RunScanReadTrail();
		$this->state->cursor = null;
		$this->state->circleStartedAt = clone $this->now;
		$this->state->isCircleDue = false;
		$this->decider->hasSkipped = false;
		if ($this->state->isStored)
		{
			$this->sourceStates->takeCircleDueDown($this->triggerType);
		}
	}

	private function getDeferralSeconds(): int
	{
		return $this->state->getDeferralSeconds($this->settings->getRecheckSeconds());
	}

	/**
	 * A read of a band, a retry or a catch-up is made only if its estimate fits the time left with the delivery of the
	 * burst kept so far, as a window; a read not made for its estimate takes a part off it.
	 *
	 * @return RunScanBatch|null null - the time left does not fit a read
	 */
	private function fetch(RunScanQuery $query): ?RunScanBatch
	{
		if (!$this->decider->canGoOn())
		{
			return null;
		}
		if (!$this->budget->fits($this->readCostMs + $this->decider->getBurstCostMs()))
		{
			$this->readCostMs -= intdiv($this->readCostMs, self::COST_DECAY_DIVISOR);

			return null;
		}

		$startedAt = $this->budget->getTime();
		$batch = $this->source->fetch($query);
		$this->readCostMs = $this->estimate($this->readCostMs, ($this->budget->getTime() - $startedAt) * 1000);

		return $batch;
	}

	/**
	 * The estimate of a window is the most costly of the last windows of the source
	 * ({@see RunScanSourceState::WINDOW_COST_HISTORY}), the first windows of a new circle included, and never above the
	 * time of the steps of a pass.
	 */
	private function estimateWindowCost(float $spentMs): void
	{
		$costs = $this->state->windowCosts;
		$costs[] = (int)min($this->getCostCeilingMs(), max(0, round($spentMs)));
		$this->state->windowCosts = array_slice($costs, -RunScanSourceState::WINDOW_COST_HISTORY);
		$this->state->windowCostMs = $this->getWindowCostMs();
	}

	/**
	 * A window not read for its estimate takes a part off every cost the estimate is made of
	 * ({@see self::readWindows()}), so an estimate made on a cold cache or broken in the stored state decays.
	 */
	private function decayWindowCost(): void
	{
		$this->state->windowCosts = array_map(
			static fn(int $cost): int => $cost - intdiv($cost, self::COST_DECAY_DIVISOR),
			$this->state->windowCosts,
		);
		$this->state->windowCostMs = $this->getWindowCostMs();
	}

	private function getWindowCostMs(): int
	{
		$costs = $this->state->windowCosts;

		return $costs === [] ? 0 : min($this->getCostCeilingMs(), max($costs));
	}

	private function estimate(int $estimateMs, float $spentMs): int
	{
		$ceiling = $this->getCostCeilingMs();
		$sample = (int)min($ceiling, max(0, round($spentMs)));
		if ($estimateMs <= 0)
		{
			return $sample;
		}

		return max($sample, intdiv(min($ceiling, $estimateMs) * 3 + $sample, 4));
	}

	/** An estimate is never above the time of the steps of a pass. */
	private function getCostCeilingMs(): int
	{
		return (int)($this->settings->getPassStepSeconds() * 1000);
	}

	/**
	 * @return list<RunScanPassTurn> the subscriptions still taking part, in the order of the round
	 */
	private function getActiveTurns(): array
	{
		return array_values(array_filter($this->turns, static fn(RunScanPassTurn $turn): bool => !$turn->isDone));
	}

	/**
	 * @param array<RunScanPassTurn> $turns
	 */
	private function getReadLimit(array $turns): int
	{
		return max(1, $this->settings->getBatchSize() * count($turns));
	}

	private function markServed(): void
	{
		$served = array_keys(array_filter($this->turns, static fn(RunScanPassTurn $turn): bool => $turn->isServed));
		// one query per chunk: a source may serve many subscriptions in a pass
		foreach (array_chunk($served, self::SERVED_CHUNK_SIZE) as $ids)
		{
			RunScanSubscriptionTable::updateMulti($ids, ['SERVED_AT' => $this->now], true);
		}
	}

	/**
	 * @param array<RunScanPassTurn> $turns
	 * @return list<RunScanSubscription>
	 */
	private static function subscriptionsOf(array $turns): array
	{
		return array_values(array_map(
			static fn(RunScanPassTurn $turn): RunScanSubscription => $turn->item->subscription,
			$turns,
		));
	}

	/**
	 * @param list<RunScanCandidate> $candidates
	 */
	private static function readUpToOf(RunScanBatch $batch, array $candidates): ?RunScanCandidate
	{
		return $batch->readUpTo ?? ($candidates === [] ? null : $candidates[count($candidates) - 1]);
	}

	private static function pairKey(int $subscriptionId, string $workflowId, string $episodeKey): string
	{
		return $subscriptionId . "\n" . $workflowId . "\n" . $episodeKey;
	}
}
