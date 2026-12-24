<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyJobStatus;
use Bitrix\Disk\Internal\Repository\TreeCopyJobRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\TreeCopy\TreeCopyJobService;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Looks after the tree copy jobs nobody drives: stops the ones whose workflow is gone, wakes the ones whose
 * workflow lost its wake-up, cleans up the partial copies of the stopped ones nobody steps, and cleans the
 * accounting and the rows of the finished ones.
 *
 * A finished job its activity has not acknowledged may have its result lost: the process that ended the job
 * died before the workflow was saved. The agent wakes the workflow at least once after the end of the job,
 * whatever saved the workflow meanwhile: another event may save it while the activity still waits for the job.
 * The job is acknowledged for its activity once the workflow is saved after a wake-up of the agent, or is gone;
 * until then the workflow is woken again a lost wake-up interval after the last one. A wake-up the activity
 * has no use for any more is dropped by it: a closed activity, or one waiting for another job, does nothing.
 * A workflow is woken through the transport its scheduler uses, as the activity wakes itself: the agent does not
 * run the workflow in its own tick.
 *
 * A stopped job cleans its copy up step by step, each step bounded by the time of a step; a tick takes
 * a few stops alone and takes no new job once its time is spent, and comes back in a minute while copies
 * are left to clean up.
 */
class TreeCopyJobAgent extends BaseDiskAgent
{
	protected const JOBS_PER_TICK = 20;
	protected const ABANDONS_PER_TICK = 2;
	protected const STALE_TIME_LIMIT_SECONDS = 20;
	protected const SCANNED_PER_TICK = 200;
	protected const SCAN_PAGE = 50;
	protected const ABANDONED_AFTER_SECONDS = 3600;
	protected const CLEANUP_PORTION = 1000;
	protected const CLEANUP_JOBS_PAGE = 50;
	protected const CLEANUP_TIME_LIMIT_SECONDS = 20;
	protected const JOB_RETENTION_SECONDS = 7 * 86400;
	protected const CLEANING_IDLE_SECONDS = 60;
	protected const CLEANING_JOBS_PAGE = 20;
	protected const CLEANING_TIME_LIMIT_SECONDS = 20;
	protected const CLEANING_PERIOD_SECONDS = 60;

	private const OUTCOME_SKIPPED = 'skipped';
	private const OUTCOME_WOKEN = 'woken';
	private const OUTCOME_ABANDONED = 'abandoned';

	private TreeCopyJobRepository $repository;
	private TreeCopyJobService $service;
	private LoggerInterface $logger;

	public function __construct(
		?TreeCopyJobRepository $repository = null,
		?TreeCopyJobService $service = null,
		?LoggerInterface $logger = null,
	)
	{
		$this->repository = $repository ?? new TreeCopyJobRepository();
		$this->service = $service ?? new TreeCopyJobService();
		$this->logger = $logger ?? LoggerFactory::create('treeCopy', feature: 'job agent');
	}

	protected function runInternal(): RunResult
	{
		try
		{
			$this->handleStaleJobs();
			$this->handleUnacknowledgedJobs();
			// a copy left half cleaned up waits a minute for the next tick, not an hour
			if ($this->cleanUpStoppedJobs() || $this->repository->hasCleaningJobs())
			{
				$this->comeBackSoon();
			}
			$this->cleanUp();
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Tree copy job agent failed: {message}', [
				'message' => $exception->getMessage(),
				'exception' => $exception,
			]);
		}

		return new RunResult(true);
	}

	private function handleStaleJobs(): void
	{
		$now = time();
		$moment = DateTime::createFromTimestamp($now - static::ABANDONED_AFTER_SECONDS);
		$lostWakeAfter = max(static::ABANDONED_AFTER_SECONDS, 3 * $this->getDelayMinLimit());
		$deadline = microtime(true) + $this->getStaleTimeLimit();
		$scanned = 0;
		$handled = 0;
		$abandoned = 0;
		$afterTouchedAt = null;
		$afterId = 0;

		// Live jobs not due for a wake are skipped without taking a slot of the tick.
		while ($handled < static::JOBS_PER_TICK && $scanned < static::SCANNED_PER_TICK)
		{
			$jobs = $this->repository->findRunningTouchedBefore(
				$moment,
				min(static::SCAN_PAGE, static::SCANNED_PER_TICK - $scanned),
				$afterTouchedAt,
				$afterId,
			);
			if (!$jobs)
			{
				return;
			}

			foreach ($jobs as $job)
			{
				if ($handled >= static::JOBS_PER_TICK || ($handled > 0 && microtime(true) >= $deadline))
				{
					return;
				}

				$scanned++;
				$afterTouchedAt = $job['TOUCHED_AT'];
				$afterId = (int)$job['ID'];
				$outcome = $this->handleJob($job, $now, $lostWakeAfter, $abandoned < static::ABANDONS_PER_TICK);
				$handled += $outcome === self::OUTCOME_SKIPPED ? 0 : 1;
				$abandoned += $outcome === self::OUTCOME_ABANDONED ? 1 : 0;
			}
		}
	}

	/**
	 * @return string One of OUTCOME_*: a skipped job takes no slot of the tick.
	 */
	private function handleJob(array $job, int $now, int $lostWakeAfter, bool $mayAbandon): string
	{
		try
		{
			$jobId = (int)$job['ID'];
			$workflowId = (string)$job['OWNER_WORKFLOW_ID'];
			if (!$this->isWorkflowRunning($workflowId))
			{
				if (!$mayAbandon)
				{
					return self::OUTCOME_SKIPPED;
				}

				$this->service->abandon($jobId);
				// the first step of the cleanup, bounded by the time of a step; the rest by the next ticks
				$this->service->step($jobId);

				return self::OUTCOME_ABANDONED;
			}

			if ($job['TOUCHED_AT']->getTimestamp() >= $now - $lostWakeAfter)
			{
				return self::OUTCOME_SKIPPED;
			}

			$this->repository->touch($jobId);
			$this->wake($workflowId, (string)$job['OWNER_ACTIVITY'], $jobId);

			return self::OUTCOME_WOKEN;
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Tree copy job {jobId} is not handled: {message}', [
				'jobId' => $job['ID'],
				'message' => $exception->getMessage(),
				'exception' => $exception,
			]);

			// a job that fails to be stopped costs the tick as much as a stop
			return self::OUTCOME_ABANDONED;
		}
	}

	/**
	 * Wakes the workflows of the finished jobs nobody has acknowledged, bounded the way the stale jobs are:
	 * the jobs looked at, the wakes and the time of a tick. A job whose workflow waits for it no more is
	 * acknowledged and takes no wake of the tick.
	 */
	private function handleUnacknowledgedJobs(): void
	{
		$now = time();
		$lostWakeAfter = max(static::ABANDONED_AFTER_SECONDS, 3 * $this->getDelayMinLimit());
		$moment = DateTime::createFromTimestamp($now - $lostWakeAfter);
		$deadline = microtime(true) + $this->getStaleTimeLimit();
		$scanned = 0;
		$woken = 0;
		$afterTouchedAt = null;
		$afterId = 0;

		while ($woken < static::JOBS_PER_TICK && $scanned < static::SCANNED_PER_TICK)
		{
			$jobs = $this->repository->findUnacknowledgedFinishedTouchedBefore(
				$moment,
				min(static::SCAN_PAGE, static::SCANNED_PER_TICK - $scanned),
				$afterTouchedAt,
				$afterId,
			);
			if (!$jobs)
			{
				return;
			}

			foreach ($jobs as $job)
			{
				if ($woken >= static::JOBS_PER_TICK || ($woken > 0 && microtime(true) >= $deadline))
				{
					return;
				}

				$scanned++;
				$afterTouchedAt = $job['TOUCHED_AT'];
				$afterId = (int)$job['ID'];
				$woken += $this->handleUnacknowledgedJob($job) ? 1 : 0;
			}
		}
	}

	/**
	 * @return bool Whether the workflow is woken.
	 */
	private function handleUnacknowledgedJob(array $job): bool
	{
		try
		{
			$jobId = (int)$job['ID'];
			$workflowId = (string)$job['OWNER_WORKFLOW_ID'];
			$savedAt = $this->findWorkflowSavedAt($workflowId);
			$isWokenByAgent = (int)$job['ACKNOWLEDGED'] === TreeCopyJobRepository::WOKEN_BY_AGENT;
			// a save in the same second as the wake-up may be before it: one more wake-up settles it
			if (
				$savedAt === null
				|| ($isWokenByAgent && $savedAt->getTimestamp() > $job['TOUCHED_AT']->getTimestamp())
			)
			{
				$this->repository->acknowledge($jobId);

				return false;
			}

			// marked woken only once the wake-up is sent: no save of the workflow acknowledges a job left unmarked.
			// The moment is taken ahead of the wake-up, so a workflow resumed and saved at once is not taken as saved
			// before it: at worst one more wake-up, a lost-wake interval later
			$wokenAt = new DateTime();
			try
			{
				$isSent = $this->wake($workflowId, (string)$job['OWNER_ACTIVITY'], $jobId);
				$failure = $isSent ? null : 'the wake-up is not sent';
			}
			catch (Throwable $exception)
			{
				$isSent = false;
				$failure = $exception->getMessage();
			}
			if (!$isSent)
			{
				$this->logger->warning('Tree copy job {jobId} is not delivered: {message}', [
					'jobId' => $jobId,
					'message' => $failure,
				]);
				// to the back of the queue, unmarked: a wake-up failing for good does not hold the places of a tick
				$this->repository->moveUnacknowledgedToBack($jobId);

				return true;
			}
			$this->repository->markWokenByAgent($jobId, $wokenAt);

			return true;
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Tree copy job {jobId} is not delivered: {message}', [
				'jobId' => $job['ID'],
				'message' => $exception->getMessage(),
				'exception' => $exception,
			]);

			return true;
		}
	}

	/**
	 * Steps the cleaning jobs nobody has stepped for a while, the oldest first, each as far as the time of the tick.
	 *
	 * @return bool Whether a cleaning job may be left for the next tick.
	 */
	private function cleanUpStoppedJobs(): bool
	{
		$deadline = microtime(true) + static::CLEANING_TIME_LIMIT_SECONDS;
		$moment = DateTime::createFromTimestamp(time() - static::CLEANING_IDLE_SECONDS);
		$jobIds = $this->repository->findCleaningTouchedBefore($moment, static::CLEANING_JOBS_PAGE);
		foreach ($jobIds as $index => $jobId)
		{
			if ($index > 0 && microtime(true) >= $deadline)
			{
				return true;
			}

			try
			{
				do
				{
					$result = $this->service->step($jobId);
				}
				while ($result->status === TreeCopyJobStatus::Cleaning && microtime(true) < $deadline);
			}
			catch (Throwable $exception)
			{
				$this->logger->error('Tree copy job {jobId} is not cleaned up: {message}', [
					'jobId' => $jobId,
					'message' => $exception->getMessage(),
					'exception' => $exception,
				]);
			}
		}

		return count($jobIds) >= static::CLEANING_JOBS_PAGE || microtime(true) >= $deadline;
	}

	/**
	 * The next tick comes in a minute instead of an hour, the way the agent tells it to the scheduler of agents.
	 */
	protected function comeBackSoon(): void
	{
		global $pPERIOD;
		$pPERIOD = static::CLEANING_PERIOD_SECONDS;
	}

	/**
	 * Walks the jobs that still have accounting, by job id, and cleans it for the finished ones, job by job;
	 * then deletes the finished jobs older than the retention whose accounting is gone. A job without accounting
	 * is not met again.
	 */
	private function cleanUp(): void
	{
		$deadline = microtime(true) + static::CLEANUP_TIME_LIMIT_SECONDS;

		$afterJobId = 0;
		while (microtime(true) < $deadline)
		{
			$jobIds = $this->repository->findJobIdsWithObjects($afterJobId, static::CLEANUP_JOBS_PAGE);
			if (!$jobIds)
			{
				break;
			}

			$afterJobId = max($jobIds);
			foreach ($this->repository->filterFinished($jobIds) as $jobId)
			{
				do
				{
					$deleted = $this->repository->deleteObjectsOfJob($jobId, static::CLEANUP_PORTION);
				}
				while ($deleted >= static::CLEANUP_PORTION && microtime(true) < $deadline);
				if (microtime(true) >= $deadline)
				{
					break 2;
				}
			}
		}

		$moment = DateTime::createFromTimestamp(time() - static::JOB_RETENTION_SECONDS);
		$afterId = 0;
		while (microtime(true) < $deadline)
		{
			$portion = $this->repository->deleteFinishedJobsTouchedBefore(
				$moment,
				$afterId,
				static::CLEANUP_JOBS_PAGE,
			);
			if ($portion['scanned'] < static::CLEANUP_JOBS_PAGE)
			{
				break;
			}
			$afterId = $portion['lastId'];
		}
	}

	/**
	 * A workflow runs while its instance is stored: a completed or terminated one has none.
	 */
	protected function isWorkflowRunning(string $workflowId): bool
	{
		if ($workflowId === '' || !Loader::includeModule('bizproc'))
		{
			return false;
		}

		return \Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable::getByPrimary(
			$workflowId,
			['select' => ['ID']],
		)->fetch() !== false;
	}

	/**
	 * When the workflow was saved last, the way the instance keeps it.
	 *
	 * @return DateTime|null Null when the workflow does not run: a completed or terminated one has no instance.
	 */
	protected function findWorkflowSavedAt(string $workflowId): ?DateTime
	{
		if ($workflowId === '' || !Loader::includeModule('bizproc'))
		{
			return null;
		}

		$row = \Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable::getByPrimary(
			$workflowId,
			['select' => ['MODIFIED']],
		)->fetch();
		if ($row === false)
		{
			return null;
		}

		// an instance never saved after its start is as old as can be
		return $row['MODIFIED'] instanceof DateTime ? $row['MODIFIED'] : DateTime::createFromTimestamp(0);
	}

	/**
	 * Puts the wake-up to the transport of the scheduler, as the activity does: a message of the delay queue,
	 * or a one-time agent of the scheduler. The workflow goes on after the tick, not in it.
	 *
	 * The message names the job, so the activity waiting for another job by then ignores it. A one-time agent
	 * of the scheduler takes no parameters of an event; it adds no chain of wake-ups either: the activity
	 * deletes the agent it waits for on every wake-up and puts a single one back.
	 *
	 * @return bool Whether the wake-up is sent.
	 */
	protected function wake(string $workflowId, string $activityName, int $jobId): bool
	{
		if (!Loader::includeModule('bizproc'))
		{
			return false;
		}

		$scheduler = $this->getSchedulerService();
		if ($scheduler->useMessengerTransport())
		{
			$scheduler->sendResumeWorkflowMessage(
				$workflowId,
				$activityName,
				1,
				\Bitrix\Bizproc\Activity\Enum\ResumeWorkflowQueue::Delay,
				['jobId' => $jobId],
			);

			return true;
		}

		return (bool)$scheduler->subscribeOnTime($workflowId, $activityName, time() + 1);
	}

	protected function getSchedulerService(): \CBPSchedulerService
	{
		$scheduler = \CBPRuntime::getRuntime()->getService('SchedulerService');

		return $scheduler instanceof \CBPSchedulerService ? $scheduler : new \CBPSchedulerService();
	}

	/**
	 * Seconds a tick takes new stale jobs for; the job taken last may end after it.
	 */
	protected function getStaleTimeLimit(): float
	{
		return (float)static::STALE_TIME_LIMIT_SECONDS;
	}

	/**
	 * Seconds, the way the scheduler service reads it.
	 */
	protected function getDelayMinLimit(): int
	{
		return (int)Option::get('bizproc', 'delay_min_limit', 0);
	}
}
