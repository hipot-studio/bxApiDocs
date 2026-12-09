<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Stall;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBudget;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSubscription;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanVerdict;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStallTrigger;
use Bitrix\Main\Type\DateTime;

/**
 * Decides an idle run of the node «Процесс не продвигается». «Зависание» fires only on a run that waits for
 * nothing, a legal wait is deferred and rechecked later; «Любой простой» fires on every idle run and reports what
 * it waits for.
 *
 * The wait of a run is a property of the run and its episode: it is told once a pass, whatever the subscriptions
 * and their modes, and the tasks in work of a portion of candidates are read at once ({@see self::prepare()}). The
 * pass is the one of the budget the checks are made with.
 */
final class StallCandidateChecker
{
	private readonly WaitClassifier $classifier;

	/** The budget of the pass the classifications are kept for. */
	private ?RunScanBudget $budget = null;

	/** @var array<string, WaitClassification> by run and key of the episode, without the roots of the runs */
	private array $classifications = [];

	public function __construct(?WaitClassifier $classifier = null)
	{
		$this->classifier = $classifier ?? new WaitClassifier();
	}

	/**
	 * Reads the tasks in work of the candidates not told yet in the pass by one query.
	 *
	 * @param list<RunScanCandidate> $candidates
	 */
	public function prepare(array $candidates, RunScanBudget $budget): void
	{
		$this->enterPass($budget);

		$workflowIds = [];
		foreach ($candidates as $candidate)
		{
			if (!isset($this->classifications[self::episodeOf($candidate)]))
			{
				$workflowIds[$candidate->workflowId] = $candidate->workflowId;
			}
		}

		$this->classifier->readTasksAhead(array_values($workflowIds));
	}

	/**
	 * @param RunScanCandidate $candidate the row of the candidate is the row of b_bp_workflow_instance
	 * @param DateTime $now the moment of the pass: of the firing and of the expiry of a lock
	 */
	public function check(
		RunScanCandidate $candidate,
		RunScanSubscription $subscription,
		RunScanBudget $budget,
		DateTime $now,
	): RunScanVerdict
	{
		$this->enterPass($budget);

		$episode = self::episodeOf($candidate);
		$classification = $this->classifications[$episode] ?? null;
		if ($classification === null)
		{
			$instance = ['ID' => $candidate->workflowId] + $candidate->row;
			$classification = $this->classifier->classify($instance, $budget, $now);
			if ($classification === null)
			{
				return RunScanVerdict::exhausted();
			}

			$this->classifications[$episode] = $classification->withoutRoot();
		}

		$mode = ProcessStallTrigger::normalizeMode(
			$subscription->conditions->getParam(ProcessStallTrigger::PROPERTY_MODE),
		);
		if ($mode === ProcessStallTrigger::MODE_STALL && $classification->isLegitimateWait())
		{
			return RunScanVerdict::defer();
		}

		$fields = new StallPayload(
			$candidate->referenceAt,
			$now,
			$classification->type,
			$classification->taskId,
			$classification->taskName,
		);

		return RunScanVerdict::fire($fields->toPayload());
	}

	/**
	 * A budget of another pass drops what was told in the former one.
	 */
	private function enterPass(RunScanBudget $budget): void
	{
		if ($this->budget === $budget)
		{
			return;
		}

		$this->budget = $budget;
		$this->classifications = [];
		$this->classifier->readTasksAhead([]);
	}

	private static function episodeOf(RunScanCandidate $candidate): string
	{
		return $candidate->workflowId . "\n" . $candidate->episodeKey;
	}
}
