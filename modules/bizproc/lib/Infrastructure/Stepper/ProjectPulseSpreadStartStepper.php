<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Stepper;

use Bitrix\Bizproc\Internal\AiAgent\Scenario\ProjectPulse\SpreadStartBackfillOutcome;
use Bitrix\Bizproc\Internal\AiAgent\Scenario\ProjectPulse\SpreadStartBackfillService;
use Bitrix\Main\Application;
use Bitrix\Main\Update\Stepper;

/**
 * Turns on the spread start of the collection trigger in the copies of the project pulse agent already stored
 * on a portal: the reference got the flag, the copies made from it before did not.
 *
 * The cursor walks copy ids and does not stop at a copy that failed: coming back to it in every next selection
 * would stop the pass. Such a copy is kept in the state of the stepper and tried again in deferred rounds after
 * the walk, a limited number of times in all, so that a failure that is over on its own does not lose the copy.
 * A copy with a run due is left by the backfill untouched and is tried again in the same rounds; such a round does
 * not count as a failed attempt and has its own limit.
 */
class ProjectPulseSpreadStartStepper extends Stepper
{
	protected static $moduleId = 'bizproc';

	private const STEP_COPIES_LIMIT = 20;
	private const RUNTIME_RECHECK_INTERVAL = 3600;
	private const RUNTIME_WAIT_LIMIT = 30 * 86400;
	private const MAX_ATTEMPTS = 3;
	private const MAX_DEFERRALS = 12;
	private const RETRY_INTERVAL = 600;

	private readonly SpreadStartBackfillService $backfillService;

	public function __construct(?SpreadStartBackfillService $backfillService = null)
	{
		$this->backfillService = $backfillService ?? new SpreadStartBackfillService();
	}

	public function execute(array &$option): bool
	{
		if (!isset($option['lastId']))
		{
			if (isset($option['recheckTime']) && time() < (int)$option['recheckTime'])
			{
				$this->deferNextRun((int)$option['recheckTime']);

				return self::CONTINUE_EXECUTION;
			}

			if (!$this->backfillService->isRuntimeReady())
			{
				return $this->waitForRuntime($option);
			}

			unset($option['recheckTime'], $option['waitStartTime']);

			$option['count'] = $this->backfillService->countCopies();
			$option['steps'] = 0;
			$option['lastId'] = 0;
		}

		$copyIds = $this->backfillService->selectCopyIds((int)$option['lastId'], self::STEP_COPIES_LIMIT);
		if (!$copyIds)
		{
			return $this->retryLeftCopies($option);
		}

		foreach ($copyIds as $copyId)
		{
			$outcome = $this->backfillService->backfill($copyId);
			if ($outcome === SpreadStartBackfillOutcome::Failed)
			{
				$option['failed'][$copyId] = 1;
			}
			elseif ($outcome === SpreadStartBackfillOutcome::RunDue)
			{
				$option['deferred'][$copyId] = 1;
			}

			$option['lastId'] = $copyId;
			$option['steps']++;
		}

		// only an empty selection finishes the walk: count is a snapshot taken at its start
		return self::CONTINUE_EXECUTION;
	}

	/**
	 * One round over the copies that failed or had a run due, after the walk is over. A copy that keeps failing or
	 * keeps having a run due is given up after its limit, and the pass finishes once nothing is left to retry.
	 *
	 * A round may take several portions: the copies tried in it are kept in the state, and the next portion goes
	 * to the copies not tried yet at once. The pause is set only when every copy left has been tried in the round.
	 */
	private function retryLeftCopies(array &$option): bool
	{
		// the scheduler adds the period to a run time long gone after an idle, and the agent then comes back at once:
		// the round keeps its own time so that such runs do not use up the limits
		if (isset($option['retryTime']) && time() < (int)$option['retryTime'])
		{
			$this->deferNextRun((int)$option['retryTime']);

			return self::CONTINUE_EXECUTION;
		}

		$failed = $option['failed'] ?? [];
		$deferred = $option['deferred'] ?? [];
		$tried = $option['tried'] ?? [];
		$copyIds = array_unique([...array_keys($failed), ...array_keys($deferred)]);
		$portion = array_slice(
			array_values(array_filter($copyIds, static fn($copyId): bool => !isset($tried[$copyId]))),
			0,
			self::STEP_COPIES_LIMIT,
		);
		foreach ($portion as $copyId)
		{
			$tried[$copyId] = 1;
			$outcome = $this->backfillService->backfill((int)$copyId);
			if ($outcome === SpreadStartBackfillOutcome::Failed)
			{
				$attempts = (int)($failed[$copyId] ?? 0) + 1;
				if ($attempts < self::MAX_ATTEMPTS)
				{
					$failed[$copyId] = $attempts;

					continue;
				}

				$this->giveUp('after ' . $attempts . ' attempts', (int)$copyId);
			}
			elseif ($outcome === SpreadStartBackfillOutcome::RunDue)
			{
				$deferrals = (int)($deferred[$copyId] ?? 0) + 1;
				if ($deferrals < self::MAX_DEFERRALS)
				{
					$deferred[$copyId] = $deferrals;

					continue;
				}

				$this->giveUp('with a run still due after ' . $deferrals . ' rounds', (int)$copyId);
			}

			unset($failed[$copyId], $deferred[$copyId]);
		}

		$option['failed'] = $failed;
		$option['deferred'] = $deferred;
		$left = array_unique([...array_keys($failed), ...array_keys($deferred)]);
		if (!$left)
		{
			unset($option['tried']);

			return self::FINISH_EXECUTION;
		}

		if (array_diff($left, array_keys($tried)))
		{
			$option['tried'] = $tried;

			return self::CONTINUE_EXECUTION;
		}

		// the round is over: the next one starts with every copy untried
		unset($option['tried']);
		$option['retryTime'] = time() + self::RETRY_INTERVAL;
		$this->deferNextRun($option['retryTime']);

		return self::CONTINUE_EXECUTION;
	}

	private function giveUp(string $reason, int $copyId): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog(
			new \RuntimeException(
				'Project pulse spread start backfill gave up on a copy ' . $reason . ', template id: ' . $copyId,
			),
		);
	}

	/**
	 * The stepper may run before the files of the scheduled trigger are updated, and a graph saved through the old
	 * activity loses the flag. So the pass waits for the new activity on a timer instead of finishing, and gives up
	 * after the limit: an agent that can never do its job has to go away on its own.
	 */
	private function waitForRuntime(array &$option): bool
	{
		$now = time();
		$option['waitStartTime'] ??= $now;
		$option['recheckTime'] = $now + self::RUNTIME_RECHECK_INTERVAL;

		if ($now - (int)$option['waitStartTime'] >= self::RUNTIME_WAIT_LIMIT)
		{
			return self::FINISH_EXECUTION;
		}

		$this->deferNextRun($option['recheckTime']);

		return self::CONTINUE_EXECUTION;
	}

	/**
	 * The scheduler takes the next run time from the period the agent leaves behind.
	 *
	 * @see TriggerApplyRulesResyncStepper::deferNextRun()
	 */
	private function deferNextRun(int $recheckTime): void
	{
		global $pPERIOD;

		$pPERIOD = max($recheckTime - time(), 1);
	}
}
