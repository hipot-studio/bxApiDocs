<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\Core\Enum\ErrorMessage;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\ScheduledTask\Async\ScheduledTaskMessage;
use Bitrix\AiAssistant\ScheduledTask\Enum\RunStatus;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRepository;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRunRepository;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;

class ScheduledTaskRecoveryService
{
	public const DEFAULT_BATCH_SIZE = 50;
	public const QUEUED_STALE_SECONDS = 300;
	public const SENDING_STALE_SECONDS = 300;
	public const COMPLETING_STALE_SECONDS = 300;
	public const TERMINAL_RETENTION_DAYS = 30;
	public const ERROR_SENDING_TIMEOUT = 'SENDING_TIMEOUT_AMBIGUOUS';
	public const ERROR_CALLBACK_TIMEOUT = 'CALLBACK_TIMEOUT';
	public const ERROR_COMPLETING_TIMEOUT = 'COMPLETING_TIMEOUT_RESULT_LOST';

	public function __construct(
		private readonly ScheduledTaskRunRepository $runRepository = new ScheduledTaskRunRepository(),
		private readonly ScheduledTaskRepository $taskRepository = new ScheduledTaskRepository(),
		private readonly SessionRepository $sessionRepository = new SessionRepository(),
		private readonly ScheduledTaskCallbackService $callbackService = new ScheduledTaskCallbackService(),
		private ?TracedLogger $logger = null,
	)
	{
	}

	public function recover(?DateTime $now = null, int $limit = self::DEFAULT_BATCH_SIZE): int
	{
		if ($limit < 1)
		{
			return 0;
		}

		$now ??= DateTime::createFromTimestamp(time());
		$remaining = $limit;

		$callbackTimeouts = $this->recoverPhase(
			$remaining,
			7,
			fn(int &$phaseRemaining): int => $this->recoverTimeouts(
				RunStatus::WaitingCallback,
				SessionRepository::getExpirationMinutes() * 60,
				self::ERROR_CALLBACK_TIMEOUT,
				$this->getDiagnosticMessage(
					ErrorMessage::TimeoutError->value,
					self::ERROR_CALLBACK_TIMEOUT,
				),
				$now,
				$phaseRemaining,
			),
		);
		$sendingTimeouts = $this->recoverPhase(
			$remaining,
			6,
			fn(int &$phaseRemaining): int => $this->recoverTimeouts(
				RunStatus::Sending,
				self::SENDING_STALE_SECONDS,
				self::ERROR_SENDING_TIMEOUT,
				$this->getDiagnosticMessage(
					'AIASSISTANT_SCHEDULED_TASK_SENDING_TIMEOUT',
					self::ERROR_SENDING_TIMEOUT,
				),
				$now,
				$phaseRemaining,
			),
		);
		$completingTimeouts = $this->recoverPhase(
			$remaining,
			5,
			fn(int &$phaseRemaining): int => $this->recoverTimeouts(
				RunStatus::Completing,
				self::COMPLETING_STALE_SECONDS,
				self::ERROR_COMPLETING_TIMEOUT,
				$this->getDiagnosticMessage(
					'AIASSISTANT_SCHEDULED_TASK_COMPLETING_TIMEOUT',
					self::ERROR_COMPLETING_TIMEOUT,
				),
				$now,
				$phaseRemaining,
			),
		);
		$unknownProcessed = $this->recoverPhase(
			$remaining,
			4,
			fn(int &$phaseRemaining): int => $this->recoverUnknown($now, $phaseRemaining),
		);
		$retriesReleased = $this->recoverPhase(
			$remaining,
			3,
			fn(int &$phaseRemaining): int => $this->releaseRetryWait($now, $phaseRemaining),
		);
		$requeued = $this->recoverPhase(
			$remaining,
			2,
			fn(int &$phaseRemaining): int => $this->requeueLostRuns($now, $phaseRemaining),
		);
		$cleaned = $this->recoverPhase(
			$remaining,
			1,
			fn(int &$phaseRemaining): int => $this->cleanupTerminal($now, $phaseRemaining),
		);

		$handled = $callbackTimeouts + $sendingTimeouts + $completingTimeouts + $unknownProcessed
			+ $retriesReleased + $requeued + $cleaned;
		if ($handled > 0)
		{
			$context = compact(
				'callbackTimeouts',
				'sendingTimeouts',
				'completingTimeouts',
				'unknownProcessed',
				'retriesReleased',
				'requeued',
				'cleaned',
			);
			if ($callbackTimeouts + $sendingTimeouts + $completingTimeouts + $unknownProcessed + $requeued > 0)
			{
				$this->getTracedLogger()->warning('Scheduled task recovery cycle', $context);
			}
			else
			{
				$this->getTracedLogger()->info('Scheduled task recovery cycle', $context);
			}
		}

		return $handled;
	}

	private function getTracedLogger(): TracedLogger
	{
		return $this->logger ??= ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function sendRunMessage(int $runId): void
	{
		(new ScheduledTaskMessage($runId))->sendToQueue();
	}

	private function recoverTimeouts(
		RunStatus $status,
		int $timeoutSeconds,
		string $errorCode,
		string $errorMessage,
		DateTime $now,
		int &$remaining,
	): int
	{
		if ($remaining < 1)
		{
			return 0;
		}

		$runs = $this->runRepository->findForRecovery(
			[$status],
			$now,
			$this->before($now, $timeoutSeconds),
			$remaining,
		);
		$remaining -= count($runs);
		$handled = 0;
		foreach ($runs as $run)
		{
			$runId = (int)($run['ID'] ?? 0);
			if ($runId > 0 && $this->tryProcessTimeout($runId, $status, $errorCode, $errorMessage))
			{
				$handled++;
			}
		}

		return $handled;
	}

	private function releaseRetryWait(DateTime $now, int &$remaining): int
	{
		if ($remaining < 1)
		{
			return 0;
		}

		$runs = $this->runRepository->findForRecovery(
			[RunStatus::RetryWait],
			$now,
			$now,
			$remaining,
		);
		$remaining -= count($runs);
		$handled = 0;
		foreach ($runs as $run)
		{
			$runId = (int)($run['ID'] ?? 0);
			if (
				$runId < 1
				|| !$this->runRepository->transitionStatus(
					$runId,
					RunStatus::RetryWait,
					RunStatus::Queued,
					[
						'AVAILABLE_AT' => null,
						'ATTEMPT' => (int)($run['ATTEMPT'] ?? 0) + 1,
					],
				)
			)
			{
				continue;
			}

			if ($this->trySendRunMessage($runId))
			{
				$handled++;
			}
		}

		return $handled;
	}

	private function recoverUnknown(DateTime $now, int &$remaining): int
	{
		if ($remaining < 1)
		{
			return 0;
		}

		$runs = $this->runRepository->findForRecovery(
			[RunStatus::Unknown],
			$now,
			$now,
			$remaining,
		);
		$remaining -= count($runs);
		$handled = 0;
		foreach ($runs as $run)
		{
			$runId = (int)($run['ID'] ?? 0);
			if ($runId > 0 && $this->tryProcessUnknown($runId, $now))
			{
				$handled++;
			}
		}

		return $handled;
	}

	private function requeueLostRuns(DateTime $now, int &$remaining): int
	{
		if ($remaining < 1)
		{
			return 0;
		}

		$runs = $this->runRepository->findForRecovery(
			[RunStatus::Queued],
			$now,
			$updatedBefore = $this->before($now, self::QUEUED_STALE_SECONDS),
			$remaining,
		);
		$remaining -= count($runs);
		$handled = 0;
		foreach ($runs as $run)
		{
			$runId = (int)($run['ID'] ?? 0);
			if (
				$runId > 0
				&& $this->runRepository->claimQueuedForRecovery(
					$runId,
					$updatedBefore,
					$now,
				)
				&& $this->trySendRunMessage($runId)
			)
			{
				$handled++;
			}
		}

		return $handled;
	}

	private function cleanupTerminal(DateTime $now, int &$remaining): int
	{
		if ($remaining < 1)
		{
			return 0;
		}

		$cutoff = $this->before($now, self::TERMINAL_RETENTION_DAYS * 86400);
		$handled = 0;

		$runs = $this->runRepository->findTerminalForCleanup($cutoff, $remaining);
		$remaining -= count($runs);
		$runIds = [];
		foreach ($runs as $run)
		{
			$runId = (int)($run['ID'] ?? 0);
			if ($runId > 0)
			{
				$runIds[] = $runId;
			}
		}
		$handled += $this->tryCleanupRuns($runIds, $cutoff);

		if ($remaining < 1)
		{
			return $handled;
		}

		$tasks = $this->taskRepository->findTerminalForCleanup($cutoff, $remaining);
		$remaining -= count($tasks);
		$taskIds = [];
		foreach ($tasks as $task)
		{
			$taskId = (int)($task['ID'] ?? 0);
			if ($taskId > 0)
			{
				$taskIds[] = $taskId;
			}
		}
		$handled += $this->tryCleanupTasks($taskIds, $cutoff);

		return $handled;
	}

	private function tryProcessTimeout(
		int $runId,
		RunStatus $status,
		string $errorCode,
		string $errorMessage,
	): bool
	{
		try
		{
			return $this->callbackService->processTimeout($runId, $status, $errorCode, $errorMessage);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function tryProcessUnknown(int $runId, DateTime $now): bool
	{
		try
		{
			return $this->callbackService->processUnknown($runId, $now);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function recoverPhase(int &$remaining, int $phasesLeft, callable $phase): int
	{
		if ($remaining < 1)
		{
			return 0;
		}

		$phaseRemaining = max(1, intdiv($remaining, $phasesLeft));
		$allocated = $phaseRemaining;
		$handled = $phase($phaseRemaining);
		$remaining -= $allocated - $phaseRemaining;

		return $handled;
	}

	private function tryCleanupRuns(array $runIds, DateTime $updatedBefore): int
	{
		if ($runIds === [])
		{
			return 0;
		}

		try
		{
			$this->sessionRepository->deleteScheduledSessionsByRunIds($runIds);

			return $this->runRepository->deleteTerminalForCleanup($runIds, $updatedBefore);
		}
		catch (\Throwable)
		{
			return 0;
		}
	}

	private function tryCleanupTasks(array $taskIds, DateTime $updatedBefore): int
	{
		if ($taskIds === [])
		{
			return 0;
		}

		try
		{
			return $this->taskRepository->deleteTerminalForCleanup($taskIds, $updatedBefore);
		}
		catch (\Throwable)
		{
			return 0;
		}
	}

	private function trySendRunMessage(int $runId): bool
	{
		try
		{
			$this->sendRunMessage($runId);

			return true;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function before(DateTime $now, int $seconds): DateTime
	{
		return DateTime::createFromTimestamp($now->getTimestamp() - $seconds);
	}

	private function getDiagnosticMessage(string $messageId, string $fallback): string
	{
		$message = Loc::getMessage($messageId);

		return is_string($message) && $message !== '' ? $message : $fallback;
	}
}
