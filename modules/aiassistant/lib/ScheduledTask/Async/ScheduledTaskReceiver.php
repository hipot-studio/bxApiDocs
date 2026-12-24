<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Async;

use Bitrix\AiAssistant\Core\Dto\AiRequestSubmissionResult;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\ScheduledTask\Enum\RunStatus;
use Bitrix\AiAssistant\ScheduledTask\Enum\ScheduleType;
use Bitrix\AiAssistant\ScheduledTask\Enum\TaskStatus;
use Bitrix\AiAssistant\ScheduledTask\Exception\PermanentExecutionException;
use Bitrix\AiAssistant\ScheduledTask\Exception\RecoverableExecutionException;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRepository;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRunRepository;
use Bitrix\AiAssistant\ScheduledTask\Service\ScheduledTaskCallbackService;
use Bitrix\AiAssistant\ScheduledTask\Service\ScheduledTaskExecutionService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;
use Bitrix\Main\Type\DateTime;

class ScheduledTaskReceiver extends AbstractReceiver
{
	public const MAX_ATTEMPTS = 3;
	public const RETRY_BASE_DELAY_SECONDS = 60;

	private ScheduledTaskRepository $taskRepository;
	private ScheduledTaskRunRepository $runRepository;
	private ?TracedLogger $logger;
	private ?ScheduledTaskCallbackService $callbackService;

	public function __construct(
		?ScheduledTaskRepository $taskRepository = null,
		?ScheduledTaskRunRepository $runRepository = null,
		?TracedLogger $logger = null,
		?ScheduledTaskCallbackService $callbackService = null,
	)
	{
		$this->taskRepository = $taskRepository ?? new ScheduledTaskRepository();
		$this->runRepository = $runRepository ?? new ScheduledTaskRunRepository();
		$this->logger = $logger;
		$this->callbackService = $callbackService;
	}

	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof ScheduledTaskMessage)
		{
			throw new UnprocessableMessageException($message);
		}

		$run = $this->runRepository->findById($message->runId);
		if ($run === null || ($run['STATUS'] ?? null) !== RunStatus::Queued->value)
		{
			return;
		}

		if (!$this->runRepository->transitionStatus(
			$message->runId,
			RunStatus::Queued,
			RunStatus::Sending,
			['STARTED_AT' => new DateTime()],
		))
		{
			return;
		}

		$task = $this->taskRepository->findById((int)$run['TASK_ID']);
		if (!$this->isTaskCurrent($task, $run))
		{
			$this->finishRun($message->runId, RunStatus::Skipped, 'TASK_NOT_CURRENT');

			return;
		}

		try
		{
			$result = $this->executeScheduledRun($task, $run);
		}
		catch (RecoverableExecutionException $exception)
		{
			// Do not requeue via messenger: MessageBox::requeue() + reject() cancel each other
			// out on ttl, so messenger-level retries are unbounded. Retries are driven by
			// retry_wait + recovery instead, and the message is always acked here.
			$this->handleRecoverableFailure($message->runId, $run, $task, $exception);

			return;
		}
		catch (PermanentExecutionException $exception)
		{
			$shouldStopTask = $exception->stopTask || $this->isOneTimeTask($task);
			if ($shouldStopTask)
			{
				$this->stopTask($task, $run);
			}
			$this->finishRun($message->runId, RunStatus::Failed, $exception->errorCode);

			$this->getTracedLogger()->warning('Scheduled task run failed pre-submission check', [
				'runId' => $message->runId,
				'errorCode' => $exception->errorCode,
				'stopTask' => $exception->stopTask,
			]);

			return;
		}

		$this->applySubmissionResult($message->runId, $result);
		$this->logSubmissionOutcome($message->runId, $run, $result);
	}

	private function handleRecoverableFailure(
		int $runId,
		array $run,
		array $task,
		RecoverableExecutionException $exception,
	): void
	{
		$attempt = (int)($run['ATTEMPT'] ?? 0);
		if ($attempt >= self::MAX_ATTEMPTS - 1)
		{
			if ($this->isOneTimeTask($task))
			{
				$this->stopTask($task, $run);
			}
			$this->finishRun($runId, RunStatus::Failed, $exception->getMessage());

			$this->getTracedLogger()->warning('Scheduled task run retries exhausted', [
				'runId' => $runId,
				'attempt' => $attempt,
				'reason' => $exception->getMessage(),
			]);

			return;
		}

		$delaySeconds = self::RETRY_BASE_DELAY_SECONDS * (2 ** $attempt);
		$this->runRepository->transitionStatus(
			$runId,
			RunStatus::Sending,
			RunStatus::RetryWait,
			['AVAILABLE_AT' => DateTime::createFromTimestamp(time() + $delaySeconds)],
		);
		$this->getTracedLogger()->warning('Scheduled task run retry scheduled', [
			'runId' => $runId,
			'attempt' => $attempt,
			'delaySeconds' => $delaySeconds,
			'reason' => $exception->getMessage(),
		]);
	}

	private function logSubmissionOutcome(
		int $runId,
		array $run,
		AiRequestSubmissionResult $result,
	): void
	{
		if ($result->isAccepted())
		{
			$scheduledAt = $run['SCHEDULED_AT'] ?? null;
			$this->getTracedLogger()->info('Scheduled task run submitted', [
				'runId' => $runId,
				'attempt' => (int)($run['ATTEMPT'] ?? 0),
				'startDelaySeconds' => $scheduledAt instanceof DateTime
					? max(0, time() - $scheduledAt->getTimestamp())
					: null,
			]);

			return;
		}

		if ($result->status === AiRequestSubmissionResult::STATUS_UNKNOWN)
		{
			$this->getTracedLogger()->error('Scheduled task run submission outcome unknown', [
				'runId' => $runId,
				'errorCode' => $result->errorCode,
			]);

			return;
		}

		$this->getTracedLogger()->warning('Scheduled task run rejected by transport', [
			'runId' => $runId,
			'errorCode' => $result->errorCode,
		]);
	}

	private function getTracedLogger(): TracedLogger
	{
		return $this->logger ??= ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function executeScheduledRun(array $task, array $run): AiRequestSubmissionResult
	{
		return ServiceLocator::getInstance()
			->get(ScheduledTaskExecutionService::class)
			->execute($task, $run)
		;
	}

	private function isTaskCurrent(?array $task, array $run): bool
	{
		if ($task === null || (int)$task['VERSION'] !== (int)$run['TASK_VERSION'])
		{
			return false;
		}

		return in_array(
			$task['STATUS'] ?? null,
			[TaskStatus::Active->value, TaskStatus::Running->value],
			true,
		);
	}

	private function applySubmissionResult(
		int $runId,
		AiRequestSubmissionResult $result,
	): void
	{
		$fields = [];
		if ($result->contextId !== null)
		{
			$fields['CONTEXT_ID'] = $result->contextId;
		}

		switch ($result->status)
		{
			case AiRequestSubmissionResult::STATUS_ACCEPTED:
				$this->runRepository->transitionStatus(
					$runId,
					RunStatus::Sending,
					RunStatus::WaitingCallback,
					$fields,
				);

				break;
			case AiRequestSubmissionResult::STATUS_REJECTED:
				$this->notifySubmissionFailure($runId, $result, keepSessionForLateCallback: false);

				break;
			case AiRequestSubmissionResult::STATUS_UNKNOWN:
				$this->notifySubmissionFailure($runId, $result, keepSessionForLateCallback: true);

				break;
			default:
				throw new \LogicException('Unknown AI submission status');
		}
	}

	private function notifySubmissionFailure(
		int $runId,
		AiRequestSubmissionResult $result,
		bool $keepSessionForLateCallback,
	): void
	{
		try
		{
			$processed = $this->getCallbackService()->processSubmissionFailure(
				$runId,
				$result->contextId,
				(string)$result->errorCode,
				$keepSessionForLateCallback,
			);
			if (!$processed)
			{
				$this->getTracedLogger()->warning('Scheduled task failure notification was deferred', [
					'runId' => $runId,
					'errorCode' => $result->errorCode,
				]);
			}
		}
		catch (\Throwable $exception)
		{
			$this->getTracedLogger()->warning('Scheduled task failure notification was not delivered', [
				'runId' => $runId,
				'errorCode' => $result->errorCode,
				'reason' => $exception->getMessage(),
			]);
		}
	}

	private function getCallbackService(): ScheduledTaskCallbackService
	{
		return $this->callbackService ??= new ScheduledTaskCallbackService();
	}

	private function finishRun(
		int $runId,
		RunStatus $status,
		?string $errorCode = null,
		array $fields = [],
	): void
	{
		$fields['FINISHED_AT'] = new DateTime();
		if ($errorCode !== null && $errorCode !== '')
		{
			$fields['ERROR_CODE'] = $errorCode;
		}

		$this->runRepository->transitionStatus($runId, RunStatus::Sending, $status, $fields);
	}

	private function stopTask(array $task, array $run): bool
	{
		if ((int)($task['VERSION'] ?? 0) !== (int)($run['TASK_VERSION'] ?? 0))
		{
			return true;
		}

		$status = TaskStatus::tryFrom((string)$task['STATUS']);
		if ($status === null)
		{
			return true;
		}

		if (!in_array($status, [TaskStatus::Active, TaskStatus::Running], true))
		{
			return true;
		}

		return $this->taskRepository->transitionStatusIfVersion(
			(int)$task['ID'],
			(int)$run['TASK_VERSION'],
			$status,
			TaskStatus::Failed,
		);
	}

	private function isOneTimeTask(array $task): bool
	{
		return ($task['SCHEDULE_TYPE'] ?? null) === ScheduleType::Once->value;
	}
}
