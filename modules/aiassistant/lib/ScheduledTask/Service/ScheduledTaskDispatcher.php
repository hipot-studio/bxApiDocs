<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\ScheduledTask\Async\ScheduledTaskMessage;
use Bitrix\AiAssistant\ScheduledTask\Dto\ScheduleSpec;
use Bitrix\AiAssistant\ScheduledTask\Enum\ScheduleType;
use Bitrix\AiAssistant\ScheduledTask\Enum\TaskStatus;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskConflictException;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRepository;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRunRepository;
use Bitrix\Main\Application;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

class ScheduledTaskDispatcher
{
	public const DEFAULT_BATCH_SIZE = 50;

	private ScheduledTaskRepository $taskRepository;
	private ScheduledTaskRunRepository $runRepository;
	private ScheduleCalculator $scheduleCalculator;
	private ScheduledTaskRecoveryService $recoveryService;
	private ?TracedLogger $logger;

	public function __construct(
		?ScheduledTaskRepository $taskRepository = null,
		?ScheduledTaskRunRepository $runRepository = null,
		?ScheduleCalculator $scheduleCalculator = null,
		?ScheduledTaskRecoveryService $recoveryService = null,
		?TracedLogger $logger = null,
	)
	{
		$this->taskRepository = $taskRepository ?? new ScheduledTaskRepository();
		$this->runRepository = $runRepository ?? new ScheduledTaskRunRepository();
		$this->scheduleCalculator = $scheduleCalculator ?? new ScheduleCalculator();
		$this->recoveryService = $recoveryService ?? new ScheduledTaskRecoveryService();
		$this->logger = $logger;
	}

	public function recover(?DateTime $now = null, int $limit = self::DEFAULT_BATCH_SIZE): int
	{
		return $this->recoveryService->recover($now, $limit);
	}

	public function hasStoredTasks(): bool
	{
		return $this->taskRepository->hasAny();
	}

	public function dispatch(?DateTime $cutoff = null, int $limit = self::DEFAULT_BATCH_SIZE): int
	{
		if ($limit < 1)
		{
			return 0;
		}

		$cutoff ??= DateTime::createFromTimestamp(time())->setTimeZone(new \DateTimeZone('UTC'));
		$enqueuedCount = 0;
		$dueCount = 0;
		$maxDelaySeconds = 0;

		foreach ($this->taskRepository->findDue($cutoff, $limit) as $task)
		{
			$dueCount++;
			$scheduledAt = $task['NEXT_EXEC_AT'] ?? null;
			if ($scheduledAt instanceof DateTime)
			{
				$maxDelaySeconds = max($maxDelaySeconds, $cutoff->getTimestamp() - $scheduledAt->getTimestamp());
			}

			try
			{
				$runId = $this->materializeRun((int)$task['ID'], $cutoff);
			}
			catch (DuplicateEntryException|ScheduledTaskConflictException)
			{
				continue;
			}

			if ($runId === null || !$this->queueRun($runId))
			{
				continue;
			}

			$enqueuedCount++;
		}

		if ($dueCount > 0)
		{
			$this->getTracedLogger()->info('Scheduled task dispatch cycle', [
				'dueCount' => $dueCount,
				'enqueuedCount' => $enqueuedCount,
				'limit' => $limit,
				'maxDelaySeconds' => $maxDelaySeconds,
			]);
		}

		return $enqueuedCount;
	}

	private function getTracedLogger(): TracedLogger
	{
		return $this->logger ??= ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function runInTransaction(callable $operation): mixed
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$result = $operation();
			$connection->commitTransaction();

			return $result;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	protected function sendRunMessage(int $runId): void
	{
		(new ScheduledTaskMessage($runId))->sendToQueue();
	}

	private function materializeRun(int $taskId, DateTime $cutoff): ?int
	{
		return $this->runInTransaction(function () use ($taskId, $cutoff): ?int {
			$task = $this->taskRepository->findById($taskId);
			if (!$this->isTaskDue($task, $cutoff))
			{
				return null;
			}

			$scheduledAt = $task['NEXT_EXEC_AT'];
			$taskVersion = (int)$task['VERSION'];
			$runResult = $this->runRepository->create($taskId, $taskVersion, $scheduledAt);
			if (!$runResult->isSuccess())
			{
				throw new SystemException(implode('; ', $runResult->getErrorMessages()));
			}

			$scheduleType = ScheduleType::from((string)$task['SCHEDULE_TYPE']);
			$updateFields = [
				'UPDATED_AT' => clone $cutoff,
			];

			if ($scheduleType === ScheduleType::Once)
			{
				$updateFields['STATUS'] = TaskStatus::Running->value;
				$updateFields['NEXT_EXEC_AT'] = null;
			}
			else
			{
				$nextExecution = $this->scheduleCalculator->calculateNext(
					$this->buildScheduleSpec($task, $scheduleType),
					$cutoff,
				);
				if ($nextExecution === null)
				{
					throw new SystemException('Recurring schedule has no next execution');
				}

				$updateFields['NEXT_EXEC_AT'] = $nextExecution;
			}

			if (!$this->taskRepository->updateIfVersion($taskId, $taskVersion, $updateFields))
			{
				throw new ScheduledTaskConflictException('Scheduled task was changed during materialization');
			}

			return (int)$runResult->getId();
		});
	}

	private function isTaskDue(?array $task, DateTime $cutoff): bool
	{
		return $task !== null
			&& ($task['STATUS'] ?? null) === TaskStatus::Active->value
			&& ($task['NEXT_EXEC_AT'] ?? null) instanceof DateTime
			&& $task['NEXT_EXEC_AT']->getTimestamp() <= $cutoff->getTimestamp();
	}

	private function buildScheduleSpec(array $task, ScheduleType $type): ScheduleSpec
	{
		$data = Json::decode((string)$task['SCHEDULE_DATA']);
		if (!is_array($data))
		{
			throw new \InvalidArgumentException('Schedule data must be a JSON object');
		}

		return new ScheduleSpec(
			type: $type,
			timezone: (string)$task['TIMEZONE'],
			localAt: isset($data['localAt']) ? (string)$data['localAt'] : null,
			time: isset($data['time']) ? (string)$data['time'] : null,
			weekdays: isset($data['weekdays']) && is_array($data['weekdays']) ? $data['weekdays'] : [],
			day: isset($data['day']) ? (int)$data['day'] : null,
		);
	}

	private function queueRun(int $runId): bool
	{
		// The run is already queued by materialization; a lost message is re-sent by recovery.
		try
		{
			$this->sendRunMessage($runId);
		}
		catch (\Throwable)
		{
			return false;
		}

		return true;
	}
}
