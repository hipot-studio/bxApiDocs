<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanClosingMarks;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanMarkKey;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanMarkRepository;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBudget;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanDeferringSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanGroupingSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanPreparingSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanVerdict;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanPassResult;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

/**
 * Decides the candidates a source read for the subscriptions of one pass of it.
 *
 * A read is decided by portions of runs: the marks that close the candidates of a portion are read at once and held
 * in memory with it ({@see RunScanMarkRepository::findClosing()}), too many of them split the portion in halves; the
 * marker of the base is read once for the runs of a portion, and a source that reads ahead for its checks does it once
 * for the portion ({@see RunScanPreparingSource}). A candidate is matched with the groups of the decision: the
 * subscriptions of one threshold and one group of the verdict ({@see RunScanGroupingSource}; without it a subscription
 * is a group of its own) - as sets: the subscriptions of the template of the candidate and the ones of the wide
 * scopes that hold it, less the subscriptions its marks close. The pairs left open are decided by the subscriptions
 * round: each one takes its candidates until it fires once, the one that fired goes to the end of the round; a
 * candidate is checked once a group of the verdict, the first subscription of the group that takes it getting the
 * verdict for all of them, while each subscription has its own delivery. A pair whose verdict is made costs its
 * subscription a step through its queue of the portion, and the pairs the round went past are decided set by set at
 * the end of the portion: the work by pair is the check of a group, the delivery and the burst.
 *
 * The quota and the limit are the guarantee of a pass. Past them a subscription goes on deciding while the burst of
 * the source has room: a candidate decided to fire is kept with its payload and takes the turn of a firing, and the
 * burst is delivered after the reads of the pass ({@see self::deliverBurst()}) - not more firings of the source
 * than the ceiling, not more of a subscription than max(quota, ⌊ceiling / S⌋), S the subscriptions with candidates
 * in the pass, round by the order of the deliveries and while the time of the source lasts.
 *
 * A legal wait of a source that keeps deferrals ({@see RunScanDeferringSource}) is one deferral of the run and episode:
 * it closes the candidate for every subscription that takes it, the deferral of the pass as well as the one read with
 * the closing marks, so a run waiting legally is unpacked once a life of a deferral whatever the subscriptions
 * watching it. The deferrals of a portion are written by one query at its end.
 *
 * A candidate is decided once every open pair of it is: checked, delivered with any outcome but a skip of the base,
 * kept for the burst, or got past - excluded, refused with its pair, broken in its check or the marker. A pair that
 * waits for the quota, the limit or the ceiling, and anything the budget or the flag of the base breaks off, leave
 * the rest undecided, so the decided prefix of a read is where the reading goes on from; a candidate kept for the
 * burst and not delivered stops its read before it ({@see RunScanReadTrail}).
 */
final class RunScanCandidateDecider
{
	/** A template list of a subscription up to this size is indexed by template, a longer one is matched as a set. */
	private const SMALL_SCOPE = 8;

	/** The part of its estimate a delivery not made for the estimate takes off it. */
	private const COST_DECAY_DIVISOR = 4;

	/** The time or the unpackings of the source are over: nothing more is decided in the pass. */
	public bool $isOutOfBudget = false;

	/** The base answered that the flag is off: the pass is over. */
	public bool $isFlagOff = false;

	/**
	 * A subscription was got past by the base (the registry is behind, the flag in the middle of the burst): the runs
	 * behind the cursor want a new circle of the queue.
	 */
	public bool $hasSkipped = false;

	/**
	 * A check or the marker broke on a candidate in the pass: a new circle is due, though a circle that starts in the
	 * same pass does not decide the candidate again.
	 */
	public bool $hasBroken = false;

	private int $limitLeft;

	/**
	 * Firings of the source the pass makes at most, the burst included: the ceiling of the catch-up while the source
	 * catches up, of the burst otherwise; at the limit there is no burst.
	 */
	private readonly int $ceiling;

	private readonly bool $hasBurst;

	private readonly int $quota;

	/** Firings of the source started in the pass. */
	private int $firedTotal = 0;

	/** Candidates kept in the bursts of the subscriptions. */
	private int $kept = 0;

	/**
	 * The estimate of the time of a delivery, ms: a delivery is made only if it fits the time left. It starts from the
	 * one kept by the passes before, so the first delivery of a pass is guarded as well.
	 */
	private int $deliveryCostMs;

	/** A delivery was made in the pass: the estimate is its own. */
	private bool $hasDelivered = false;

	/** The last read decided or the last ask for a subscription to fire stopped at the quota, the limit, the ceiling. */
	private bool $isStoppedByDelivery = false;

	/** @var list<int> the subscriptions that hold the first candidate the last read left undecided */
	private array $holderIds = [];

	/**
	 * @var array<int, int> the quota of the burst of a subscription that lags behind the cursor, by its id: its share
	 * of the rest of the ceiling the reads of the cursor left ({@see self::grantRest()})
	 */
	private array $granted = [];

	/** The estimate of the time a portion is decided in, ms: a portion is decided only if it fits the time left. */
	private int $portionCostMs = 0;

	/** @var array<int, RunScanPassTurn> the subscriptions with candidates in the pass */
	private array $withCandidates = [];

	/** @var list<RunScanPassTurn> */
	private readonly array $turns;

	/** @var list<int> the subscriptions in the order of the round of the deliveries */
	private array $order;

	/** @var array<int, string> the group of the decision of a subscription: its group of the verdict and threshold */
	private array $groupOf = [];

	/** @var array<string, array> the groups of the decision of a set of subscriptions, by the ids of the set */
	private array $groupIndexes = [];

	/**
	 * @var array<string, array<string, array<int, RunScanPassTurn>>> the subscriptions a template matches, by the set
	 * of the subscriptions, then by template, the groups whose threshold a candidate is idle for, and whether its
	 * episode is deferred: the candidates of one kind share one set, so the pairs of a pass take no memory of their own
	 * unless marks close some of them
	 */
	private array $matches = [];

	/**
	 * @var array<string, array<int, RunScanPassTurn>> the subscriptions a candidate is decided for in the pass, by run
	 * and key of the episode: a later read of the pass does not decide them again
	 */
	private array $decided = [];

	/** @var array<string, true> the episodes deferred in the pass, by run and key of the episode */
	private array $deferred = [];

	/** @var array<string, RunScanCandidate> the deferrals of the portion, written at its end */
	private array $pendingDeferrals = [];

	/**
	 * @var array<string, array<string, RunScanVerdict|false>> the verdicts of the portion by group of the verdict and
	 * episode, false - broken
	 */
	private array $verdicts = [];

	/** @var array<string, array<string, bool>> whether a verdict of the portion fires, by group and episode */
	private array $firing = [];

	/** @var list<string> the episodes of the candidates of the portion, by position */
	private array $episodes = [];

	/** @var array<int, list<int>> the open positions of the portion by subscription, in their order */
	private array $queues = [];

	/** @var array<int, int> how far a subscription went through its queue of the portion */
	private array $passed = [];

	/** @var array<int, RunScanPassTurn> the subscriptions that take the deferral of a run and episode */
	private array $takingDeferral = [];

	/** @var array<int, true> the subscriptions nothing more is decided for in the pass */
	private array $unavailable = [];

	/** @var array<int, array<int, true>> the subscriptions refused with the pair of a template, by the template */
	private array $denied = [];

	/**
	 * @param list<RunScanPassTurn> $turns in the order of the round
	 * @param int $deferralSeconds the life of a deferral of the source
	 * @param bool $isCatchingUp whether the source catches up with its queue: the ceiling of the catch-up is its
	 * ceiling
	 * @param int $deliveryCostMs the estimate of a delivery kept by the passes before, ms; 0 - none
	 */
	public function __construct(
		private readonly string $triggerType,
		private readonly RunScanSource $source,
		array $turns,
		private readonly DateTime $now,
		private readonly RunScanBudget $budget,
		private readonly RunScanPassResult $result,
		private readonly ProcessControlEventService $service,
		private readonly RunScanMarkRepository $marks,
		private readonly RunScanDeliverer $deliverer,
		private readonly RunScanSettings $settings,
		private readonly int $deferralSeconds,
		bool $isCatchingUp = false,
		int $deliveryCostMs = 0,
	)
	{
		$this->limitLeft = $settings->getLimitPerSource();
		$this->ceiling =
			$isCatchingUp
				? $settings->getCatchUpBurstLimitPerSource()
				: $settings->getBurstLimitPerSource()
		;
		$this->deliveryCostMs = min($this->getCostCeilingMs(), max(0, $deliveryCostMs));
		$this->hasBurst = $this->ceiling > $this->limitLeft;
		$this->quota = $settings->getQuotaPerSubscription();
		$this->turns = $turns;
		$this->order = array_map(static fn(RunScanPassTurn $turn): int => $turn->getId(), $turns);
		foreach ($turns as $turn)
		{
			$subscription = $turn->item->subscription;
			if ($source instanceof RunScanDeferringSource && $source->takesDeferral($subscription))
			{
				$this->takingDeferral[$turn->getId()] = $turn;
			}

			$verdictGroup =
				$source instanceof RunScanGroupingSource
					? 'g' . $source->getVerdictGroup($subscription)
					: 's' . $turn->getId()
			;
			$this->groupOf[$turn->getId()] = $verdictGroup . "\n" . $turn->getThresholdSeconds();
		}
	}

	public function canGoOn(): bool
	{
		if ($this->isFlagOff || $this->isOutOfBudget)
		{
			return false;
		}
		if ($this->budget->isTimeOver())
		{
			$this->isOutOfBudget = true;

			return false;
		}

		return true;
	}

	private function isLimitOver(): bool
	{
		return $this->limitLeft < 1;
	}

	/**
	 * Whether a subscription may still fire in the pass: within the guarantee, or into the burst.
	 *
	 * @param list<RunScanPassTurn> $turns
	 */
	public function canAnyTake(array $turns): bool
	{
		$hasActive = false;
		foreach ($turns as $turn)
		{
			if ($this->canTake($turn))
			{
				$this->isStoppedByDelivery = false;

				return true;
			}
			$hasActive = $hasActive || !$turn->isDone;
		}

		$this->isStoppedByDelivery = $hasActive;

		return false;
	}

	/**
	 * Whether the last read decided ({@see self::decide()}) or the last ask for a subscription to fire
	 * ({@see self::canAnyTake()}) stopped at the quota, the limit or the ceiling - not at the time or the flag.
	 */
	public function isStoppedByDelivery(): bool
	{
		return $this->isStoppedByDelivery;
	}

	/**
	 * The subscriptions whose open pairs hold the first candidate the last read decided ({@see self::decide()}) left
	 * undecided, waiting for the quota, the limit or the ceiling; none if the time, the unpackings or the flag broke
	 * the read off, or the read is decided whole.
	 *
	 * @return list<int>
	 */
	public function getHolderIds(): array
	{
		return $this->holderIds;
	}

	/**
	 * Gives the subscriptions that lag behind the cursor the rest of the ceiling the reads of the cursor left: the
	 * ceiling less the firings and the burst kept so far, shared evenly and not less than the quota a share. Their
	 * quota of the burst is what they have so far and the share; the quota of the other subscriptions stays.
	 *
	 * @param list<int> $turnIds
	 */
	public function grantRest(array $turnIds): void
	{
		if ($turnIds === [])
		{
			return;
		}

		$share = max(
			$this->quota,
			intdiv(max(0, $this->ceiling - $this->firedTotal - $this->kept), count($turnIds)),
		);
		foreach ($this->turns as $turn)
		{
			if (in_array($turn->getId(), $turnIds, true))
			{
				$this->granted[$turn->getId()] = $turn->fired + count($turn->burst) + $share;
			}
		}
	}

	/**
	 * The estimate of the time of a delivery at the end of the pass, ms: the one kept by the passes before if the pass
	 * delivered nothing.
	 */
	public function getDeliveryCostMs(): int
	{
		return $this->deliveryCostMs;
	}

	/**
	 * Whether a firing is kept for the burst and not delivered yet.
	 */
	public function hasKeptBurst(): bool
	{
		return $this->kept > 0;
	}

	/**
	 * The estimate of the time the delivery of the burst kept so far takes, ms.
	 */
	public function getBurstCostMs(): int
	{
		return $this->kept * $this->deliveryCostMs;
	}

	/**
	 * Delivers the bursts kept in the reads of the pass, a firing of each subscription in turn by the order of the
	 * deliveries: the ceiling of the source and the quota of the burst bound them, and a delivery is made only while
	 * the time left fits its estimate. What is not delivered stops its read before it.
	 */
	public function deliverBurst(): void
	{
		$quota = $this->getBurstQuota();
		while ($this->kept > 0)
		{
			foreach ($this->inOrder($this->turns) as $turn)
			{
				if ($turn->burst === [])
				{
					continue;
				}
				$isOverQuota = $turn->fired >= $this->getQuotaOf($turn, $quota);
				if ($turn->isDone || $isOverQuota || $this->firedTotal >= $this->ceiling)
				{
					$this->dropBurst($turn);

					continue;
				}
				if ($this->isFlagOff || !$this->budget->fits($this->deliveryCostMs))
				{
					if (!$this->isFlagOff)
					{
						$this->decayDeliveryCost();
					}
					foreach ($this->turns as $left)
					{
						$this->dropBurst($left);
					}

					return;
				}

				$kept = array_shift($turn->burst);
				$this->kept--;
				$candidate = $kept->candidate;
				if (!$turn->isSourceAllowed($candidate->sourceTemplateId))
				{
					// refused with its pair in this pass: the catch-up of the pair brings it back
					continue;
				}

				$outcome = $this->fire($turn, $candidate, $kept->verdict);
				if ($outcome?->status === RunScanDeliveryOutcome::SKIP_FLAG_OFF)
				{
					$this->hasSkipped = true;
					$kept->giveUp();

					continue;
				}
				if ($outcome?->isStarted())
				{
					$this->countFiring($turn);
				}
			}
		}
	}

	/**
	 * @param list<RunScanCandidate> $candidates in the order of the read
	 * @param list<RunScanPassTurn> $turns the subscriptions the read was made for
	 * @param \Closure|null $isWanted (RunScanPassTurn, RunScanCandidate): bool - the pairs the read is made for, null -
	 * every pair the candidates match
	 * @param RunScanReadTrail|null $trail the reads of the position the read belongs to; null - the read has no
	 * position to keep
	 * @param RunScanCandidate|null $after the position the read started after
	 * @param int $from the candidates before it are decided already: the read goes on with the rest of them, for the
	 * subscriptions left when the ones that held it lag behind the cursor
	 * @return int how many candidates from the start of the read are decided
	 */
	public function decide(
		array $candidates,
		array $turns,
		?\Closure $isWanted,
		?RunScanReadTrail $trail = null,
		?RunScanCandidate $after = null,
		int $from = 0,
	): int
	{
		$candidates = array_values($candidates);
		$turns = $this->inOrder($turns);
		$this->isStoppedByDelivery = false;
		$this->holderIds = [];
		$from = min(max(0, $from), count($candidates));
		$read = $from > 0 ? ($trail?->getRead() ?? 0) : ($trail?->begin() ?? 0);
		$decided = $from;
		$rest = $from > 0 ? array_slice($candidates, $from) : $candidates;
		foreach ($this->splitIntoPortions($rest, $this->settings->getPortionRuns()) as $portion)
		{
			$before = $decided > 0 ? self::positionOf($candidates[$decided - 1]) : $after;
			$portionDecided = $this->decidePortion(
				new RunScanPortion($portion, $decided, $before, $trail, $read),
				$turns,
				$isWanted,
			);
			$decided += $portionDecided;
			if ($portionDecided < count($portion))
			{
				$trail?->stopAt($read, $decided);
				break;
			}
		}
		// what the time and the flag leave undecided is theirs; the rest waits for the quota, the limit or the ceiling
		$this->isStoppedByDelivery = $decided < count($candidates) && !$this->isOutOfBudget && !$this->isFlagOff;
		if (!$this->isStoppedByDelivery)
		{
			$this->holderIds = [];
		}

		return $decided;
	}

	/**
	 * @param list<RunScanPassTurn> $turns
	 */
	private function decidePortion(RunScanPortion $portion, array $turns, ?\Closure $isWanted): int
	{
		$candidates = $portion->candidates;
		if ($candidates === [] || !$this->canGoOn())
		{
			return 0;
		}
		if (!$this->budget->fits($this->portionCostMs))
		{
			$this->isOutOfBudget = true;

			return 0;
		}

		$startedAt = $this->budget->getTime();
		$workflowIds = self::workflowIdsOf($candidates);
		$closing = $this->findClosing($workflowIds, $turns, $this->settings->getPortionMarkRows());
		if ($closing === null)
		{
			$minRuns = max(1, $this->settings->getPortionMinRuns());
			if (count($workflowIds) > $minRuns)
			{
				[$first, $second] = $portion->split(intdiv(count($workflowIds) + 1, 2), $this->splitIntoPortions(...));
				$decided = $this->decidePortion($first, $turns, $isWanted);
				if ($decided < count($first->candidates) || $second === null)
				{
					return $decided;
				}

				return $decided + $this->decidePortion($second, $turns, $isWanted);
			}

			// the smallest portion is read whatever its marks, those of the current episodes only
			$closing = $this->findClosingOfEpisodes($workflowIds, $turns, $candidates);
		}

		$this->verdicts = [];
		$this->firing = [];
		$this->episodes = array_map(self::episodeOf(...), $candidates);
		$open = $this->findOpenPairs($candidates, $turns, $closing, $isWanted);
		$this->dropExcluded($candidates, $open);
		$this->prepare($candidates, $open);
		try
		{
			$this->decideRound($portion, $turns, $open);
		}
		finally
		{
			$this->writeDeferrals();
		}

		$decided = $this->closePortion($candidates, $open);
		$this->portionCostMs = self::estimate(
			$this->portionCostMs,
			($this->budget->getTime() - $startedAt) * 1000,
			$this->getCostCeilingMs(),
		);

		return $decided;
	}

	/**
	 * The pairs the round went past are decided for the later reads of the pass, set by set; a subscription refused
	 * in the pass, with its pair or whole, gets past the rest of its queue. The pairs left - a subscription stopped in
	 * its queue by the quota, the limit, the ceiling, the budget or the flag - keep their candidates undecided.
	 *
	 * @param list<RunScanCandidate> $candidates
	 * @param array<int, array<int, RunScanPassTurn>> $open
	 * @return int how many candidates from the start of the portion are decided
	 */
	private function closePortion(array $candidates, array $open): int
	{
		$left = [];
		foreach ($this->queues as $id => $queue)
		{
			$count = count($queue);
			if (($this->passed[$id] ?? 0) >= $count || isset($this->unavailable[$id]))
			{
				continue;
			}

			for ($at = $this->passed[$id] ?? 0; $at < $count; $at++)
			{
				$index = $queue[$at];
				if (!isset($this->denied[$candidates[$index]->sourceTemplateId][$id]))
				{
					$left[$index][$id] = true;
				}
			}
		}

		foreach ($open as $index => $pairs)
		{
			$this->closeAll($index, isset($left[$index]) ? array_diff_key($pairs, $left[$index]) : $pairs);
		}
		$this->queues = [];
		$this->passed = [];

		$decided = 0;
		while ($decided < count($candidates) && !isset($left[$decided]))
		{
			$decided++;
		}
		$this->holderIds = isset($left[$decided]) ? array_keys($left[$decided]) : [];

		return $decided;
	}

	/**
	 * @param array<int, RunScanPassTurn> $pairs the subscriptions the candidate at the position is decided for
	 */
	private function closeAll(int $index, array $pairs): void
	{
		if ($pairs === [])
		{
			return;
		}

		$episode = $this->episodes[$index];
		$this->decided[$episode] = isset($this->decided[$episode]) ? $this->decided[$episode] + $pairs : $pairs;
	}

	/**
	 * @param list<string> $workflowIds
	 * @param list<RunScanPassTurn> $turns
	 */
	private function findClosing(array $workflowIds, array $turns, int $maxRows): ?RunScanClosingMarks
	{
		return $this->marks->findClosing(
			$workflowIds,
			array_map(static fn(RunScanPassTurn $turn): int => $turn->getId(), $turns),
			$this->takingDeferral !== [],
			$this->now,
			$this->deferralSeconds,
			$maxRows,
		);
	}

	/**
	 * @param list<string> $workflowIds
	 * @param list<RunScanPassTurn> $turns
	 * @param list<RunScanCandidate> $candidates
	 */
	private function findClosingOfEpisodes(array $workflowIds, array $turns, array $candidates): RunScanClosingMarks
	{
		$episodes = [];
		foreach ($candidates as $candidate)
		{
			$episodes[$candidate->workflowId][] = RunScanMarkKey::hash($this->triggerType, $candidate->episodeKey);
		}

		return $this->marks->findClosingOfEpisodes(
			$workflowIds,
			array_map(static fn(RunScanPassTurn $turn): int => $turn->getId(), $turns),
			$this->takingDeferral !== [],
			$this->now,
			$this->deferralSeconds,
			$episodes,
		);
	}

	/**
	 * The open pairs of the candidates: for each group of the decision whose threshold the candidate is idle for, the
	 * subscriptions of its template, less the ones its marks close, the ones it is decided for in the pass and, for
	 * a deferred episode, the ones that take the deferral.
	 *
	 * @param list<RunScanCandidate> $candidates
	 * @param list<RunScanPassTurn> $turns
	 * @return array<int, array<int, RunScanPassTurn>> the open pairs: the subscriptions by position in the portion
	 */
	private function findOpenPairs(
		array $candidates,
		array $turns,
		RunScanClosingMarks $closing,
		?\Closure $isWanted,
	): array
	{
		[$setKey, $groups] = $this->getGroups($turns);
		$moment = $this->now->getTimestamp();
		$open = [];
		$count = 0;
		foreach ($candidates as $index => $candidate)
		{
			$open[$index] = [];
			$workflowId = $candidate->workflowId;
			if ($closing->isExcluded($workflowId))
			{
				continue;
			}

			$markKey = RunScanMarkKey::hash($this->triggerType, $candidate->episodeKey);
			$episode = self::episodeOf($candidate);
			$isDeferred = isset($this->deferred[$episode]) || $closing->isDeferred($workflowId, $markKey);
			$templateId = $candidate->sourceTemplateId;
			$referenceAt = $candidate->referenceAt->getTimestamp();

			$kind = $templateId . ($isDeferred ? 'd' : 'o');
			foreach ($groups as $group)
			{
				$kind .= $referenceAt > $moment - $group['threshold'] ? '-' : '+';
			}
			$pairs =
				$this->matches[$setKey][$kind]
				??= self::match($groups, $templateId, $referenceAt, $moment, $isDeferred)
			;
			if ($pairs === [])
			{
				continue;
			}

			$closed = array_filter([
				$closing->getClosedFor($workflowId, $markKey),
				$this->decided[$episode] ?? [],
				$this->unavailable,
				$this->denied[$templateId] ?? [],
			]);
			if ($closed !== [])
			{
				$left = array_diff_key($pairs, ...$closed);
				if (count($left) < count($pairs))
				{
					$pairs = $left;
				}
			}
			if ($isWanted !== null)
			{
				$pairs = array_filter(
					$pairs,
					static fn(RunScanPassTurn $turn): bool => $isWanted($turn, $candidate),
				);
			}

			$open[$index] = $pairs;
			$this->withCandidates += $pairs;
			$count += count($pairs);
		}

		$this->result->add($this->triggerType, RunScanPassResult::CANDIDATES, $count);

		return $open;
	}

	/**
	 * The subscriptions of the groups whose threshold a candidate is idle for that its template matches: the ones of
	 * the template and of the wide scopes holding it; a deferred episode is closed for the ones that take the deferral.
	 *
	 * @return array<int, RunScanPassTurn>
	 */
	private static function match(
		array $groups,
		int $templateId,
		int $referenceAt,
		int $moment,
		bool $isDeferred,
	): array
	{
		$pairs = [];
		foreach ($groups as $group)
		{
			if ($referenceAt > $moment - $group['threshold'])
			{
				continue;
			}

			$matched = $group['byTemplate'][$templateId] ?? [];
			foreach ($group['wide'] as $wide)
			{
				if (isset($wide['templates'][$templateId]))
				{
					$matched += $wide['turns'];
				}
			}
			if ($matched !== [] && $isDeferred && $group['taking'] !== [])
			{
				$matched = array_diff_key($matched, $group['taking']);
			}

			$pairs += $matched;
		}

		return $pairs;
	}

	/**
	 * The groups of the decision of a set of subscriptions: the threshold, the subscriptions by template (a short
	 * list of templates) or by the set of their templates (a long one, the scope "any template"), and the ones that
	 * take the deferral.
	 *
	 * @param list<RunScanPassTurn> $turns
	 * @return array{string, array<string, array{
	 *     threshold: int,
	 *     byTemplate: array<int, array<int, RunScanPassTurn>>,
	 *     wide: array<string, array{templates: array<int, true>, turns: array<int, RunScanPassTurn>}>,
	 *     taking: array<int, RunScanPassTurn>,
	 * }>} the key of the set of the subscriptions and its groups
	 */
	private function getGroups(array $turns): array
	{
		$ids = array_map(static fn(RunScanPassTurn $turn): int => $turn->getId(), $turns);
		sort($ids);
		$key = implode(',', $ids);
		if (isset($this->groupIndexes[$key]))
		{
			return [$key, $this->groupIndexes[$key]];
		}

		$groups = [];
		foreach ($turns as $turn)
		{
			$id = $turn->getId();
			$groupKey = $this->groupOf[$id];
			$groups[$groupKey] ??= [
				'threshold' => $turn->getThresholdSeconds(),
				'byTemplate' => [],
				'wide' => [],
				'taking' => [],
			];

			$templateIds = $turn->item->subscription->sourceTemplateIds;
			if (count($templateIds) <= self::SMALL_SCOPE)
			{
				foreach ($templateIds as $templateId)
				{
					$groups[$groupKey]['byTemplate'][$templateId][$id] = $turn;
				}
			}
			else
			{
				$sorted = $templateIds;
				sort($sorted);
				$scope = md5(implode(',', $sorted));
				$groups[$groupKey]['wide'][$scope]['templates'] ??= array_fill_keys($templateIds, true);
				$groups[$groupKey]['wide'][$scope]['turns'][$id] = $turn;
			}

			if (isset($this->takingDeferral[$id]))
			{
				$groups[$groupKey]['taking'][$id] = $turn;
			}
		}

		$this->groupIndexes[$key] = $groups;

		return [$key, $groups];
	}

	/**
	 * The marker of the base read once for the runs of the portion that have open pairs: a run it guards, a debug or
	 * a test run is excluded for every subscription; a run the marker breaks on is got past.
	 *
	 * @param list<RunScanCandidate> $candidates
	 * @param array<int, array<int, RunScanPassTurn>> $open
	 */
	private function dropExcluded(array $candidates, array &$open): void
	{
		$workflowIds = [];
		foreach ($open as $index => $pairs)
		{
			if ($pairs !== [])
			{
				$workflowIds[$candidates[$index]->workflowId] = $candidates[$index]->workflowId;
			}
		}
		if ($workflowIds === [])
		{
			return;
		}

		$broken = [];
		try
		{
			$codes = $this->findExcluded(array_values($workflowIds));
		}
		catch (\Throwable)
		{
			// a run the marker breaks on must not hold back the others: each of them is read on its own
			$codes = [];
			foreach ($workflowIds as $workflowId)
			{
				try
				{
					$codes += $this->findExcluded([$workflowId]);
				}
				catch (\Throwable $exception)
				{
					$this->registerBroken($exception);
					$broken[$workflowId] = true;
					$this->hasBroken = true;
				}
			}
		}

		$excluded = [];
		foreach ($codes as $workflowId => $code)
		{
			$workflowId = (string)$workflowId;
			if (isset($workflowIds[$workflowId]))
			{
				$excluded[$workflowId] = (string)$code;
			}
		}
		if ($excluded !== [])
		{
			$this->marks->markExcludedAll($excluded);
			$this->result->add($this->triggerType, RunScanPassResult::EXCLUDED, count($excluded));
		}

		foreach ($open as $index => $pairs)
		{
			$workflowId = $candidates[$index]->workflowId;
			if ($pairs !== [] && (isset($excluded[$workflowId]) || isset($broken[$workflowId])))
			{
				$this->closeAll($index, $pairs);
				$open[$index] = [];
			}
		}
	}

	/**
	 * @param list<string> $workflowIds
	 * @return array<string, string> the code of exclusion by id of an excluded run
	 */
	private function findExcluded(array $workflowIds): array
	{
		if ($this->source->readsOutsideInstance())
		{
			return $this->service->findExcludedRuns($workflowIds);
		}

		return array_fill_keys(
			$this->service->filterLoopGuarded($workflowIds),
			ProcessControlTrigger::REFUSAL_LOOP_PROTECTION,
		);
	}

	/**
	 * A source that reads ahead for its checks does it once for the candidates of the portion still to be checked.
	 * A read ahead that breaks leaves the checks to read on their own.
	 *
	 * @param list<RunScanCandidate> $candidates
	 * @param array<int, array<int, RunScanPassTurn>> $open
	 */
	private function prepare(array $candidates, array $open): void
	{
		if (!($this->source instanceof RunScanPreparingSource))
		{
			return;
		}

		$toCheck = [];
		foreach ($open as $index => $pairs)
		{
			if ($pairs !== [])
			{
				$toCheck[] = $candidates[$index];
			}
		}
		if ($toCheck === [])
		{
			return;
		}

		try
		{
			$this->source->prepare($toCheck, $this->budget);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	/**
	 * The subscriptions decide their open candidates round: each one in turn until it fires once. A subscription
	 * whose candidate waits for the room of the burst takes no more turns in the portion.
	 *
	 * @param list<RunScanPassTurn> $turns
	 * @param array<int, array<int, RunScanPassTurn>> $open
	 */
	private function decideRound(RunScanPortion $portion, array $turns, array $open): void
	{
		$this->queues = [];
		$this->passed = [];
		foreach ($open as $index => $pairs)
		{
			foreach ($pairs as $id => $turn)
			{
				$this->queues[$id][] = $index;
			}
		}

		$waiting = [];
		while (true)
		{
			$hasActed = false;
			foreach ($this->inOrder($turns) as $turn)
			{
				$id = $turn->getId();
				$isQueueOver = ($this->passed[$id] ?? 0) >= count($this->queues[$id] ?? []);
				if ($isQueueOver || isset($waiting[$id]) || !$this->canTake($turn))
				{
					continue;
				}
				if (!$this->canGoOn())
				{
					return;
				}

				$hasActed = true;
				if (!$this->decideTurn($turn, $portion))
				{
					$waiting[$id] = true;
				}
			}

			if (!$hasActed)
			{
				return;
			}
		}
	}

	/**
	 * Decides the candidates of a subscription in their order until it fires once. A candidate whose group of the
	 * verdict has decided it already costs the subscription nothing but a step through its queue: only the checks,
	 * the deliveries and the burst take the time, the budget and the flag of the base, so these are asked again after
	 * them only.
	 *
	 * @return bool false - the candidate at the head of the queue waits for the room of the burst
	 */
	private function decideTurn(RunScanPassTurn $turn, RunScanPortion $portion): bool
	{
		$candidates = $portion->candidates;
		$id = $turn->getId();
		$group = $this->groupOf[$id];
		$takesDeferral = $this->takesDeferral($turn);
		$queue = $this->queues[$id];
		$count = count($queue);
		$at = $this->passed[$id] ?? 0;
		$mayGoOn = false;
		try
		{
			while ($at < $count)
			{
				if (!$mayGoOn)
				{
					if (!$this->canGoOn())
					{
						return true;
					}
					$mayGoOn = true;
				}

				$index = $queue[$at];
				$candidate = $candidates[$index];
				if ($turn->isDone || isset($this->denied[$candidate->sourceTemplateId][$id]))
				{
					// refused with its pair or with the whole subscription in this pass
					$at++;

					continue;
				}

				$episode = $this->episodes[$index];
				if ($takesDeferral && isset($this->deferred[$episode]))
				{
					// another subscription found the legal wait in this pass: the run is not unpacked again
					$at++;

					continue;
				}

				$verdict = $this->verdicts[$group][$episode] ?? null;
				if ($verdict !== null)
				{
					$turn->isServed = true;
					if ($verdict === false)
					{
						$this->hasBroken = true;
						$at++;

						continue;
					}
					if (!$this->firing[$group][$episode])
					{
						$at++;

						continue;
					}
				}
				else
				{
					$verdict = $this->check($turn, $candidate, $group, $episode);
					$mayGoOn = false;
					if ($verdict?->isExhausted())
					{
						$this->isOutOfBudget = true;

						return true;
					}

					$turn->isServed = true;
					if ($verdict === null)
					{
						// a broken check is got past: a new circle decides it again
						$this->hasBroken = true;
						$at++;

						continue;
					}
					if (!$verdict->isFire())
					{
						$at++;

						continue;
					}
				}

				if (!$turn->canFire() || $this->isLimitOver())
				{
					// past the guarantee: the firing waits for the burst and takes the turn of the subscription
					if ($this->firedTotal + $this->kept >= $this->ceiling && !$this->evictOverQuota())
					{
						// the ceiling is taken within the quotas: the candidate stays undecided, the read goes on
						// from it
						return false;
					}

					$at++;
					$before = $index > 0 ? self::positionOf($candidates[$index - 1]) : $portion->before;
					$turn->burst[] = new RunScanKeptFiring(
						$candidate,
						$verdict,
						$portion->trail,
						$portion->read,
						$portion->offset + $index,
						$before,
					);
					$this->kept++;
					$this->moveToEnd($id);

					return true;
				}

				if (!$this->budget->fits($this->deliveryCostMs))
				{
					// the delivery does not fit the time left: the candidate stays undecided
					$this->decayDeliveryCost();
					$this->isOutOfBudget = true;

					return true;
				}

				$outcome = $this->fire($turn, $candidate, $verdict);
				$mayGoOn = false;
				if ($outcome?->status === RunScanDeliveryOutcome::SKIP_FLAG_OFF)
				{
					// the firing is left to a later pass
					return true;
				}

				$at++;
				if ($outcome?->isStarted())
				{
					$this->countFiring($turn);

					return true;
				}
				if (!$this->canTake($turn))
				{
					return true;
				}
			}

			return true;
		}
		finally
		{
			$this->passed[$id] = $at;
		}
	}

	/**
	 * Decides a candidate by its source, once a group of the verdict in the portion: the subscriptions of the group
	 * get the verdict made for the first of them. A candidate whose check breaks is logged and left for a later pass:
	 * one broken run does not stop the candidates after it.
	 *
	 * @return RunScanVerdict|null the verdict of the source, null - the check broke
	 */
	private function check(
		RunScanPassTurn $turn,
		RunScanCandidate $candidate,
		string $group,
		string $episode,
	): ?RunScanVerdict
	{
		try
		{
			$verdict = $this->source->check($candidate, $turn->item->subscription, $this->budget);
		}
		catch (\Throwable $exception)
		{
			$this->registerBroken($exception);
			$this->verdicts[$group][$episode] = false;
			$this->firing[$group][$episode] = false;

			return null;
		}

		if ($verdict->isExhausted())
		{
			return $verdict;
		}
		if ($verdict->isDefer())
		{
			// a source that keeps no deferral has its deferred candidate checked again by the next pass
			if ($this->takesDeferral($turn))
			{
				$this->deferred[$episode] = true;
				$this->pendingDeferrals[$episode] = $candidate;
			}
			$this->result->add($this->triggerType, RunScanPassResult::DEFERRED);
		}

		$this->firing[$group][$episode] = $verdict->isFire();

		return $this->verdicts[$group][$episode] = $verdict;
	}

	/**
	 * The deferrals of the portion are written by one query before the position goes past the portion: a portion
	 * broken off loses only its own deferrals, and the next pass checks their runs again.
	 */
	private function writeDeferrals(): void
	{
		if ($this->pendingDeferrals === [])
		{
			return;
		}

		$deferrals = array_values($this->pendingDeferrals);
		$this->pendingDeferrals = [];
		$this->marks->deferAll($this->triggerType, $deferrals, $this->now);
	}

	/**
	 * @return RunScanDeliveryOutcome|null null - the delivery broke off: the attempt is counted, the list of retries
	 * repeats it
	 */
	private function fire(
		RunScanPassTurn $turn,
		RunScanCandidate $candidate,
		RunScanVerdict $verdict,
	): ?RunScanDeliveryOutcome
	{
		$startedAt = $this->budget->getTime();
		try
		{
			$outcome = $this->deliverer->deliver(
				RunScanMarkKey::of($turn->item->subscription, $candidate),
				$candidate,
				$turn->item->base,
				$verdict->payload,
				$this->now,
			);
		}
		catch (\Throwable $exception)
		{
			$this->registerBroken($exception);

			return null;
		}
		finally
		{
			$this->hasDelivered = true;
			$this->deliveryCostMs = self::estimate(
				$this->deliveryCostMs,
				($this->budget->getTime() - $startedAt) * 1000,
				$this->getCostCeilingMs(),
			);
		}

		switch ($outcome->status)
		{
			case RunScanDeliveryOutcome::STARTED:
				$this->result->add($this->triggerType, RunScanPassResult::FIRED);
				break;

			case RunScanDeliveryOutcome::NOT_STARTED:
			case RunScanDeliveryOutcome::FAILED:
				// the attempt stays: the list of retries repeats the firing; an episode closed with «ошибка» is not
				$isClosed = $outcome->code === RunScanDeliverer::DELIVERY_FAILED_CODE;
				$this->result->add(
					$this->triggerType,
					$isClosed ? RunScanPassResult::ERRORS : RunScanPassResult::FAILED,
				);
				break;

			case RunScanDeliveryOutcome::EXCLUDED:
				$this->result->add($this->triggerType, RunScanPassResult::EXCLUDED);
				break;

			case RunScanDeliveryOutcome::REFUSED:
				// the right was taken away after the gate: the pair leaves this pass, the deliverer opened its period
				$this->result->add($this->triggerType, RunScanPassResult::REFUSED);
				$code = $outcome->code ?? ProcessControlTrigger::REFUSAL_ACCESS_DENIED;
				$isSourceDenied =
					$code === ProcessControlTrigger::REFUSAL_ACCESS_DENIED
					&& !$turn->item->base->isAnyScope
				;
				if ($isSourceDenied)
				{
					$turn->denySource($candidate->sourceTemplateId);
					$this->denied[$candidate->sourceTemplateId][$turn->getId()] = true;
				}
				else
				{
					$this->setDone($turn);
				}
				break;

			case RunScanDeliveryOutcome::SKIP_FLAG_OFF:
				$this->isFlagOff = true;
				break;

			case RunScanDeliveryOutcome::SKIP_NO_SUBSCRIBERS:
				// the registry of the base is behind: the subscription waits for a new circle
				$this->setDone($turn);
				$this->hasSkipped = true;
				break;

			default:
				break;
		}

		return $outcome;
	}

	private function setDone(RunScanPassTurn $turn): void
	{
		$turn->isDone = true;
		$this->unavailable[$turn->getId()] = true;
	}

	private function canTake(RunScanPassTurn $turn): bool
	{
		if ($turn->canFire() && !$this->isLimitOver())
		{
			return true;
		}

		// a subscription not found yet in the pass counts itself in: found, it makes the quota of the others lower
		$quota = $this->getBurstQuota(isset($this->withCandidates[$turn->getId()]) ? 0 : 1);

		return
			$this->hasBurst
			&& !$turn->isDone
			&& $turn->fired + count($turn->burst) < $this->getQuotaOf($turn, $quota)
			&& ($this->firedTotal + $this->kept < $this->ceiling || $this->findOverQuota($quota) !== null)
		;
	}

	/**
	 * The subscription that kept the most past its quota of the burst: it kept while fewer subscriptions had
	 * candidates in the pass, and gives way to one found later.
	 */
	private function findOverQuota(int $quota): ?RunScanPassTurn
	{
		$found = null;
		$most = 0;
		foreach ($this->turns as $turn)
		{
			$over = $turn->fired + count($turn->burst) - $this->getQuotaOf($turn, $quota);
			if ($turn->burst !== [] && $over > $most)
			{
				$found = $turn;
				$most = $over;
			}
		}

		return $found;
	}

	/**
	 * Gives up the last candidate kept by the subscription most past its quota: its read goes on from before it.
	 *
	 * @return bool whether room of the ceiling was freed
	 */
	private function evictOverQuota(): bool
	{
		$turn = $this->findOverQuota($this->getBurstQuota());
		if ($turn === null)
		{
			return false;
		}

		array_pop($turn->burst)?->giveUp();
		$this->kept--;

		return true;
	}

	/**
	 * The quota of a subscription in the burst: max(quota, ⌊ceiling / S⌋), S the subscriptions with candidates in
	 * the pass so far - it only goes down while the pass reads on, and the delivery of the burst keeps the final one.
	 *
	 * @param int $more the subscriptions counted in besides
	 */
	private function getBurstQuota(int $more = 0): int
	{
		return max($this->quota, intdiv($this->ceiling, max(1, count($this->withCandidates) + $more)));
	}

	/**
	 * The quota of the burst of a subscription: the one granted to it as a lag ({@see self::grantRest()}), the quota
	 * of the burst of the source otherwise.
	 */
	private function getQuotaOf(RunScanPassTurn $turn, int $burstQuota): int
	{
		return $this->granted[$turn->getId()] ?? $burstQuota;
	}

	private function countFiring(RunScanPassTurn $turn): void
	{
		$turn->quotaLeft--;
		$turn->fired++;
		$this->limitLeft--;
		$this->firedTotal++;
		$this->moveToEnd($turn->getId());
	}

	private function moveToEnd(int $id): void
	{
		$this->order = [...array_values(array_diff($this->order, [$id])), $id];
	}

	/**
	 * The burst of a subscription not delivered in the pass is given up: the reads go on from before it, but for the
	 * pairs refused in the pass - the catch-up of a pair brings them back.
	 */
	private function dropBurst(RunScanPassTurn $turn): void
	{
		foreach ($turn->burst as $kept)
		{
			if (!$turn->isDone && $turn->isSourceAllowed($kept->candidate->sourceTemplateId))
			{
				$kept->giveUp();
			}
		}
		$this->kept -= count($turn->burst);
		$turn->burst = [];
	}

	/**
	 * An estimate follows the samples of its step, never below the last one and never above the time of the steps
	 * of a pass.
	 */
	private static function estimate(int $estimateMs, float $spentMs, int $ceilingMs): int
	{
		$sample = (int)min($ceilingMs, max(0, round($spentMs)));
		if ($estimateMs <= 0)
		{
			return $sample;
		}

		return max($sample, intdiv(min($ceilingMs, $estimateMs) * 3 + $sample, 4));
	}

	/**
	 * A delivery not made for its estimate kept by the passes before takes a part off it: an estimate kept from a slow
	 * delivery does not stop the deliveries of the source for good. An estimate the pass has measured stays.
	 */
	private function decayDeliveryCost(): void
	{
		if (!$this->hasDelivered)
		{
			$this->deliveryCostMs -= intdiv($this->deliveryCostMs, self::COST_DECAY_DIVISOR);
		}
	}

	private function getCostCeilingMs(): int
	{
		return (int)($this->settings->getPassStepSeconds() * 1000);
	}

	/**
	 * A candidate broke off its own handling: it is repeated by a later pass.
	 */
	private function registerBroken(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		$this->result->add($this->triggerType, RunScanPassResult::FAILED);
	}

	/**
	 * @param list<RunScanPassTurn> $turns
	 * @return list<RunScanPassTurn> in the order of the round
	 */
	private function inOrder(array $turns): array
	{
		$position = array_flip($this->order);
		usort(
			$turns,
			static fn(RunScanPassTurn $left, RunScanPassTurn $right): int =>
				($position[$left->getId()] ?? PHP_INT_MAX) <=> ($position[$right->getId()] ?? PHP_INT_MAX)
			,
		);

		return $turns;
	}

	/**
	 * The candidates of a read in the order of the read, a portion holding the candidates of at most the given number
	 * of runs.
	 *
	 * @param list<RunScanCandidate> $candidates
	 * @return list<list<RunScanCandidate>>
	 */
	private function splitIntoPortions(array $candidates, int $runsPerPortion): array
	{
		$runsPerPortion = max(1, $runsPerPortion);
		$portions = [];
		$portion = [];
		$runs = [];
		foreach ($candidates as $candidate)
		{
			if (!isset($runs[$candidate->workflowId]) && count($runs) >= $runsPerPortion)
			{
				$portions[] = $portion;
				$portion = [];
				$runs = [];
			}

			$runs[$candidate->workflowId] = true;
			$portion[] = $candidate;
		}
		if ($portion !== [])
		{
			$portions[] = $portion;
		}

		return $portions;
	}

	/**
	 * The position of a candidate keeps its keyset only: no source template and no row of the source.
	 */
	public static function positionOf(RunScanCandidate $candidate): RunScanCandidate
	{
		if ($candidate->sourceTemplateId === 0 && $candidate->row === [])
		{
			return $candidate;
		}

		return new RunScanCandidate(
			$candidate->workflowId,
			0,
			$candidate->episodeKey,
			$candidate->referenceAt,
		);
	}

	/**
	 * @param list<RunScanCandidate> $candidates
	 * @return list<string>
	 */
	private static function workflowIdsOf(array $candidates): array
	{
		$workflowIds = [];
		foreach ($candidates as $candidate)
		{
			$workflowIds[$candidate->workflowId] = $candidate->workflowId;
		}

		return array_values($workflowIds);
	}

	private function takesDeferral(RunScanPassTurn $turn): bool
	{
		return isset($this->takingDeferral[$turn->getId()]);
	}

	private static function episodeOf(RunScanCandidate $candidate): string
	{
		return $candidate->workflowId . "\n" . $candidate->episodeKey;
	}
}
