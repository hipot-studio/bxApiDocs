<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

use Bitrix\Mail\Helper\MessageConversationStepper;
use Bitrix\Mail\Internal\Repository\HistoryBackfillScheduleRepository;
use Bitrix\Main\Config\Option;

/**
 * Runs one agent call of a history stepper: the barrier (flag, stop, moment of start of the portal), one step
 * within the limits, and the pause before the next call through `$pPERIOD`.
 *
 * The state of the stepper in `main.stepper.mail` keeps the cursor of the stepper and the status of the pass;
 * it is written only when it changed. While the barrier is closed nothing but the status is touched, so the
 * cursor survives, and the agent comes back not later than in an hour.
 */
class StepperRunner
{
	public const STATUS_STOPPED = 'stopped';
	public const STATUS_DISABLED = 'disabled';
	public const STATUS_WAITING = 'waiting';
	public const STATUS_RUNNING = StepReport::STATUS_RUNNING;
	public const STATUS_FINISHED = StepReport::STATUS_FINISHED;

	private const STATE_MODULE = 'main.stepper.mail';
	private const CHECK_INTERVAL = 3600;
	private const CLOSED_STATUSES = [self::STATUS_STOPPED, self::STATUS_DISABLED, self::STATUS_WAITING];
	/** Key of the stepper state: the moment before which the pause after the last step keeps the agent away. */
	public const NOT_BEFORE = 'notBefore';

	private readonly HistoryBackfillScheduleRepository $scheduleRepository;

	/**
	 * @param string $scheduleOwner the only stepper whose agent writes the history of the schedule
	 * @param \Closure(): int|null $clock current Unix time
	 */
	public function __construct(
		private readonly ?BackfillSettings $settings = null,
		?HistoryBackfillScheduleRepository $scheduleRepository = null,
		private readonly ScheduleService $scheduleService = new ScheduleService(),
		private readonly BackfillLog $log = new BackfillLog(),
		private readonly string $scheduleOwner = MessageConversationStepper::class,
		private readonly ?\Closure $clock = null,
	)
	{
		$this->scheduleRepository = $scheduleRepository ?? new HistoryBackfillScheduleRepository();
	}

	/**
	 * @param callable(int, int, array): StepReport $step called as `$step($rowLimit, $readLimit, $state)` with the
	 *     saved state by reference; the step moves its cursor in the state and reports what it did
	 * @return string the agent to keep, or an empty string when the pass is done for good
	 */
	public function runAgent(string $stepperClass, callable $step): string
	{
		$stepperClass = ltrim($stepperClass, '\\');
		$settings = $this->settings ?? BackfillSettings::read();
		$saved = self::loadState($stepperClass);
		$state = $saved;
		$now = $this->now();

		$closed = $this->closedGate($stepperClass, $settings, $now);
		if ($closed !== null)
		{
			// The pause after the last step is kept: lifting the barrier must not cut it short.
			[$state['status'], $delay] = $closed;
			$this->saveStateIfChanged($stepperClass, $saved, $state);
			$this->setPeriod($delay);

			return $this->agentName($stepperClass);
		}

		$pauseLeft = (int)($state[self::NOT_BEFORE] ?? 0) - $now;
		if ($pauseLeft > 0 && in_array($state['status'] ?? null, self::CLOSED_STATUSES, true))
		{
			// The barrier was lifted while the pause after the last step still lasts: the pass sleeps it out.
			$state['status'] = self::STATUS_RUNNING;
			$this->saveStateIfChanged($stepperClass, $saved, $state);
			$this->setPeriod($pauseLeft);

			return $this->agentName($stepperClass);
		}

		$pacer = new StepPacer($settings);
		[$rowLimit, $readLimit] = $this->limits($settings, $pacer);

		$startedAt = microtime(true);
		try
		{
			$report = $step($rowLimit, $readLimit, $state);
		}
		catch (\Throwable $error)
		{
			// The cursor stays where the last whole step left it; the pass comes back after the error pause.
			$state = $saved;
			$status = ($saved['status'] ?? null) === StepReport::STATUS_FINISHED
				? StepReport::STATUS_FINISHED
				: StepReport::STATUS_RUNNING
			;
			$report = new StepReport(status: $status, error: StepReport::describeError($error));
		}
		$report = $report->withDuration(microtime(true) - $startedAt);

		if ($report->status === StepReport::STATUS_DONE)
		{
			$this->log->step($stepperClass, $report, (int)($state['mailboxId'] ?? 0));
			$this->deleteState($stepperClass);

			return '';
		}

		$delay = $this->delayAfter($report, $pacer);
		if ($this->isIdleCheck($saved, $report))
		{
			// The hourly check of a finished pass that found nothing: no record and no write of progress.
			unset($state[self::NOT_BEFORE]);
			$this->saveStateIfChanged($stepperClass, $saved, $state);
			$this->setPeriod($delay);

			return $this->agentName($stepperClass);
		}

		$this->log->step($stepperClass, $report, (int)($state['mailboxId'] ?? 0));
		$state = $this->withProgress($state, $report);
		if ($report->status === StepReport::STATUS_FINISHED && $report->error === null)
		{
			unset($state[self::NOT_BEFORE]);
		}
		else
		{
			// A bind of the pass must not cut the pause short: it may hurry only the hourly check.
			$state[self::NOT_BEFORE] = $this->now() + $delay;
		}
		$this->saveStateIfChanged($stepperClass, $saved, $state);
		$this->setPeriod($delay);

		return $this->agentName($stepperClass);
	}

	/** End of the pause after the last step of the stepper, 0 when it waits for its hourly check. */
	public static function pauseEndsAt(string $stepperClass): int
	{
		return (int)(self::loadState(ltrim($stepperClass, '\\'))[self::NOT_BEFORE] ?? 0);
	}

	/**
	 * The saved state of the stepper.
	 *
	 * @return array<string, mixed>
	 */
	public static function loadState(string $stepperClass): array
	{
		$value = (string)Option::get(self::STATE_MODULE, $stepperClass, '');
		$state = $value === '' ? [] : unserialize($value, ['allowed_classes' => false]);

		return is_array($state) ? $state : [];
	}

	/** Whether the step is the hourly check of a finished pass that found nothing to do. */
	private function isIdleCheck(array $saved, StepReport $report): bool
	{
		return ($saved['status'] ?? null) === StepReport::STATUS_FINISHED
			&& $report->status === StepReport::STATUS_FINISHED
			&& $report->error === null
			&& $report->rows === 0
			&& $report->read === 0
			&& $report->failed === 0
		;
	}

	/**
	 * Reads the flag, the stop and the schedule once; only the owner stepper stores what it observed.
	 *
	 * @return array{0: string, 1: int}|null status and delay of a closed barrier, null when the step may run
	 */
	private function closedGate(string $stepperClass, BackfillSettings $settings, int $now): ?array
	{
		$stopped = $settings->isStopped();
		$enabled = $settings->isFeatureEnabled();
		$windowSeconds = $settings->windowSeconds();

		$isOwner = $this->isScheduleOwner($stepperClass);
		$observe = fn(ScheduleState $schedule): ?ScheduleState =>
			$this->scheduleService->observe($schedule, $now, $enabled && !$stopped, $windowSeconds)
		;
		$schedule =
			$this->scheduleRepository->load()
			?? $this->scheduleRepository->fixAnchorIfAbsent(
				$now,
				$windowSeconds,
				// The anchor fixed by the owner carries its first observation: one write of the schedule.
				$isOwner ? static fn(ScheduleState $fixed): ScheduleState => $observe($fixed) ?? $fixed : null,
			)
		;
		$observed = $observe($schedule);
		if ($observed !== null)
		{
			if ($isOwner)
			{
				$this->scheduleRepository->save($observed);
			}
			$schedule = $observed;
		}

		if ($stopped)
		{
			return [self::STATUS_STOPPED, self::CHECK_INTERVAL];
		}

		if (!$enabled)
		{
			return [self::STATUS_DISABLED, self::CHECK_INTERVAL];
		}

		if ($schedule->started)
		{
			return null;
		}

		$untilStart = $this->scheduleService->startAt($schedule, $this->scheduleService->portalId()) - $now;
		if ($untilStart <= 0)
		{
			return null;
		}

		return [self::STATUS_WAITING, min($untilStart, self::CHECK_INTERVAL)];
	}

	/** @return array{0: int, 1: int} rows and letters one step may use */
	private function limits(BackfillSettings $settings, StepPacer $pacer): array
	{
		return [
			$pacer->effectiveLimit($settings->projectionStepRows, $settings->projectionWindowRows),
			$settings->projectionStepMessages,
		];
	}

	private function delayAfter(StepReport $report, StepPacer $pacer): int
	{
		if ($report->status === StepReport::STATUS_FINISHED)
		{
			return self::CHECK_INTERVAL;
		}

		$delay = $pacer->nextDelay($report->duration, $report->rows, $report->oversized);

		// A step broken off by an error is not repeated sooner than in an hour.
		return $report->error === null ? $delay : max($delay, self::CHECK_INTERVAL);
	}

	private function withProgress(array $state, StepReport $report): array
	{
		$state['status'] = $report->status;
		if ($report->stage !== null)
		{
			$state['stage'] = $report->stage;
		}
		$state['steps'] = (int)($state['steps'] ?? 0);
		$state['count'] = (int)($state['count'] ?? 0);
		$state['lastRows'] = $report->rows;
		$state['lastRead'] = $report->read;
		$state['lastFailed'] = $report->failed;
		$state['lastDuration'] = round($report->duration, 3);

		return $state;
	}

	private function isScheduleOwner(string $stepperClass): bool
	{
		return strcasecmp($stepperClass, ltrim($this->scheduleOwner, '\\')) === 0;
	}

	private function saveStateIfChanged(string $stepperClass, array $saved, array $state): void
	{
		if (serialize($saved) !== serialize($state))
		{
			Option::set(self::STATE_MODULE, $stepperClass, serialize($state));
		}
	}

	private function deleteState(string $stepperClass): void
	{
		Option::delete(self::STATE_MODULE, ['name' => $stepperClass]);
		Option::delete(self::STATE_MODULE, ['name' => '\\' . $stepperClass]);
	}

	private function setPeriod(int $seconds): void
	{
		// CAgent reads the delay of the next run from this global, as Main\Update\Stepper does.
		$GLOBALS['pPERIOD'] = $seconds;
	}

	private function agentName(string $stepperClass): string
	{
		return $stepperClass . '::execAgent();';
	}

	private function now(): int
	{
		return $this->clock === null ? time() : ($this->clock)();
	}
}
