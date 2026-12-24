<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanMarkRepository;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanRefusalRepository;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanSourceStateRepository;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBudget;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanPassResult;
use Bitrix\Bizproc\Public\Feature\Node\ProcessControlNodesFlag;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Type\DateTime;

/**
 * One pass of the run scanner.
 *
 * 1. The flag of the base is off - nothing is read. Another pass holds the lock - nothing is done.
 * 2. The subscriptions of the pass ({@see RunScanSubscriptionResolver}) and their access, decided before any run
 *    is read ({@see RunScanAccessGate}).
 * 3. Each source reads its queue once for all its subscriptions, from the cursor of the source
 *    ({@see RunScanSourcePass}). The sources go round by their last pass, the one read longest ago first, each one
 *    within its share of the time of the pass - the time left over the sources left, so what one does not use goes
 *    to the next ones - and with its own unpackings, as many as the ceiling of its mode at least: of the catch-up
 *    while the source catches up with its queue. A subscription refused in the pass keeps its position and its lag
 *    behind the cursor of its source. A source that breaks is logged and does not stop the others.
 * 4. The result asks for the frequent passes of the catch-up ({@see RunScanPassResult::isCatchingUp()}) while a source
 *    of the pass catches up and fires in it, or catches up and the pass had no time for it: a broken source, one
 *    without allowed subscriptions or one that fired nothing does not hold the frequent passes. The result keeps the
 *    time of the pass whatever its end.
 */
final class RunScanPass
{
	private readonly ProcessControlEventService $service;
	private readonly RunScanSettings $settings;
	private readonly RunScanTriggerResolver $triggers;
	private readonly RunScanMarkRepository $marks;
	private readonly RunScanRefusalRepository $refusals;
	private readonly RunScanSourceStateRepository $sourceStates;
	private readonly RunScanLock $lock;
	private readonly RunScanDeliverer $deliverer;
	private readonly ?\Closure $clock;

	/**
	 * @param ProcessControlEventService|null $service the service of the base, the one of the locator by default
	 * @param \Closure|null $clock the real time of the time limit of the pass, see {@see RunScanBudget}
	 */
	public function __construct(
		?ProcessControlEventService $service = null,
		?RunScanSettings $settings = null,
		?RunScanTriggerResolver $triggers = null,
		?RunScanLock $lock = null,
		?\Closure $clock = null,
	)
	{
		$this->clock = $clock;
		$this->service = $service ?? ServiceLocator::getInstance()->get(ProcessControlEventService::class);
		$this->settings = $settings ?? new RunScanSettings();
		$this->triggers = $triggers ?? new RunScanTriggerResolver();
		$this->lock = $lock ?? new RunScanLock();
		$this->marks = new RunScanMarkRepository($this->settings);
		$this->refusals = new RunScanRefusalRepository();
		$this->sourceStates = new RunScanSourceStateRepository();
		$this->deliverer = new RunScanDeliverer($this->service, $this->marks, $this->refusals, $this->settings);
	}

	/**
	 * @param DateTime|null $now the moment the pass is made for, the current one by default; the time limit of the
	 * pass is counted in real time anyway
	 */
	public function run(?DateTime $now = null): RunScanPassResult
	{
		$startedAt = $this->getTime();
		$result = new RunScanPassResult();
		try
		{
			return $this->runPass($now === null ? new DateTime() : clone $now, $result);
		}
		finally
		{
			$result->setPassSeconds(max(0.0, $this->getTime() - $startedAt));
		}
	}

	private function runPass(DateTime $now, RunScanPassResult $result): RunScanPassResult
	{
		if (!Feature::isEnabled(ProcessControlNodesFlag::class))
		{
			return $result->skip(RunScanPassResult::SKIP_FLAG_OFF);
		}

		if (!$this->lock->acquire())
		{
			return $result->skip(RunScanPassResult::SKIP_LOCKED);
		}

		try
		{
			$this->runLocked($now, $result);
		}
		finally
		{
			$this->lock->release();
		}

		return $result;
	}

	/** The real time, in seconds, by the clock of the pass. */
	private function getTime(): float
	{
		return $this->clock === null ? microtime(true) : (float)($this->clock)();
	}

	private function runLocked(DateTime $now, RunScanPassResult $result): void
	{
		// the time of a pass counts from its start: the subscriptions and their rights are read within it too
		$budget = new RunScanBudget(
			$this->settings->getUnpackLimitPerSource(),
			$this->settings->getPassStepSeconds(),
			$this->clock,
		);
		$subscriptions = (new RunScanSubscriptionResolver($this->service, $this->triggers))->resolve($now);
		if ($subscriptions === [])
		{
			$result->skip(RunScanPassResult::SKIP_NO_SUBSCRIPTIONS);

			return;
		}

		$gate = new RunScanAccessGate($this->service, $this->refusals);
		$allowed = $gate->filter($subscriptions, $now);
		foreach ($gate->getRefusedCounts() as $triggerType => $count)
		{
			$result->add($triggerType, RunScanPassResult::REFUSED, $count);
		}

		$sources = [];
		foreach (self::groupByType($allowed) as $triggerType => $items)
		{
			$source = $this->triggers->getSource($triggerType);
			if ($source !== null)
			{
				$sources[$triggerType] = [$source, $items];
			}
		}

		$thresholds = [];
		$subscriptionIds = [];
		foreach ($subscriptions as $item)
		{
			$thresholds[$item->getTriggerType()][$item->subscription->conditions->thresholdSeconds] = true;
			$subscriptionIds[$item->getTriggerType()][] = $item->getId();
		}

		$states = $this->sourceStates->getMany(array_keys($sources));
		$sourcesLeft = count($sources);
		$notReached = $sources;
		foreach (self::inRound(array_keys($sources), $states) as $triggerType)
		{
			if ($budget->isTimeOver())
			{
				break;
			}

			unset($notReached[$triggerType]);
			[$source, $items] = $sources[$triggerType];
			$sourcePass = new RunScanSourcePass(
				$triggerType,
				$source,
				$items,
				$now,
				$budget->share(
					$sourcesLeft--,
					$this->settings->getUnpackLimitPerSource($states[$triggerType]->isCatchingUp),
				),
				$result,
				$this->service,
				$this->settings,
				$this->marks,
				$this->refusals,
				$this->sourceStates,
				$this->deliverer,
				$states[$triggerType],
				array_keys($thresholds[$triggerType] ?? []),
				$subscriptionIds[$triggerType] ?? [],
			);
			try
			{
				$sourcePass->run();
			}
			catch (\Throwable $exception)
			{
				// one broken source does not stop the others
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				$result->addError(new Error("The source of {$triggerType} broke off: " . $exception->getMessage()));

				continue;
			}

			if ($sourcePass->isFlagOff())
			{
				$result->skip(RunScanPassResult::SKIP_FLAG_OFF);

				return;
			}

			$fired = $result->getSources()[$triggerType][RunScanPassResult::FIRED] ?? 0;
			if ($sourcePass->isCatchingUp() && $fired > 0)
			{
				$result->markCatchingUp($triggerType);
			}
		}

		// a source the pass had no time for starts the next pass as it is
		foreach (array_keys($notReached) as $triggerType)
		{
			if ($states[$triggerType]->isCatchingUp)
			{
				$result->markCatchingUp($triggerType);
			}
		}
	}

	/**
	 * The sources in the order of their last pass, the one never read and then the one read longest ago first, so a
	 * source a pass had no time for goes first next time.
	 *
	 * @param list<string> $triggerTypes
	 * @param array<string, RunScanSourceState> $states
	 * @return list<string>
	 */
	private static function inRound(array $triggerTypes, array $states): array
	{
		$position = array_flip($triggerTypes);
		usort(
			$triggerTypes,
			static fn(string $left, string $right): int =>
				[$states[$left]->lastPassAt?->getTimestamp() ?? PHP_INT_MIN, $position[$left]]
				<=> [$states[$right]->lastPassAt?->getTimestamp() ?? PHP_INT_MIN, $position[$right]]
			,
		);

		return $triggerTypes;
	}

	/**
	 * @param list<RunScanPassSubscription> $items
	 * @return array<string, list<RunScanPassSubscription>> by type of the node, the order of the round kept
	 */
	private static function groupByType(array $items): array
	{
		$groups = [];
		foreach ($items as $item)
		{
			$groups[$item->getTriggerType()][] = $item;
		}

		return $groups;
	}
}
