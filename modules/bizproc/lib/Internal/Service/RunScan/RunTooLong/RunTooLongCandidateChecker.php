<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\RunTooLong;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBudget;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanVerdict;
use Bitrix\Bizproc\Internal\Service\RunScan\Stall\WaitClassification;
use Bitrix\Bizproc\Internal\Service\RunScan\Stall\WaitClassifier;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessRunTooLongTrigger;
use Bitrix\Main\Type\DateTime;

/**
 * Decides a run of the node «Процесс выполняется дольше N» that started N ago or earlier: it always fires, with the
 * duration of the run up to the pass and what the run waits for at the pass.
 *
 * The wait is a property of the run: it is told once a pass, whatever the subscriptions, and the tasks in work of
 * a portion of candidates are read at once ({@see self::prepare()}). The pass is the one of the budget the checks are
 * made with.
 */
final class RunTooLongCandidateChecker
{
	private readonly WaitClassifier $classifier;

	/** The budget of the pass the classifications are kept for. */
	private ?RunScanBudget $budget = null;

	/** @var array<string, WaitClassification> by id of the run, without the roots of the runs */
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
			if (!isset($this->classifications[$candidate->workflowId]))
			{
				$workflowIds[$candidate->workflowId] = $candidate->workflowId;
			}
		}

		$this->classifier->readTasksAhead(array_values($workflowIds));
	}

	/**
	 * @param RunScanCandidate $candidate the row of the candidate is the row of b_bp_workflow_instance, its moment is
	 * the start of the run
	 * @param DateTime $now the moment of the pass: of the duration and of the expiry of a lock
	 */
	public function check(RunScanCandidate $candidate, RunScanBudget $budget, DateTime $now): RunScanVerdict
	{
		$this->enterPass($budget);

		$classification = $this->classifications[$candidate->workflowId] ?? null;
		if ($classification === null)
		{
			$instance = ['ID' => $candidate->workflowId] + $candidate->row;
			$classification = $this->classifier->classify($instance, $budget, $now);
			if ($classification === null)
			{
				return RunScanVerdict::exhausted();
			}

			$this->classifications[$candidate->workflowId] = $classification->withoutRoot();
		}

		// no root goes to the verdict: the core reads the marker of the base for the whole portion, and the verdicts
		// are kept up to the end of the read
		return RunScanVerdict::fire(
			[
				ProcessRunTooLongTrigger::FIELD_DURATION_SECONDS => max(
					0,
					$now->getTimestamp() - $candidate->referenceAt->getTimestamp(),
				),
				ProcessRunTooLongTrigger::FIELD_CURRENT_WAIT => $classification->type->value,
			],
		);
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
}
