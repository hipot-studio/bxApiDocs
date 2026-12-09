<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Update;

use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;
use Throwable;

class RunInternalEvent
{
	public function __construct(
		private readonly TaskRepositoryInterface $taskRepository,
		private readonly LoggerInterface $logger,
		private readonly Application $application,
	)
	{
	}

	public function __invoke(Task $before, Task $after): void
	{
		$changedAt = $this->resolveChangedAt($before, $after);

		try
		{
			$this->sendEvent($before, $after, $changedAt);
		}
		catch (Throwable $throwable)
		{
			$this->logError($throwable);
			$this->scheduleRetry($before, $after, $changedAt);
		}
	}

	private function resolveChangedAt(Task $before, Task $after): int
	{
		if ($before->status !== $after->status)
		{
			return $after->statusChangedTs ?? $after->changedTs ?? time();
		}

		return $after->changedTs ?? time();
	}

	private function sendEvent(Task $before, Task $after, int $changedAt): void
	{
		$event = new Event('tasks', 'onTaskUpdateInternal', [
			'before' => $before,
			'after' => $after,
			'changedAt' => $changedAt,
		]);

		$event->send();
	}

	private function scheduleRetry(Task $before, Task $after, int $changedAt): void
	{
		try
		{
			$this->application->addBackgroundJob(
				function () use ($before, $after, $changedAt): void {
					$this->retry($before, $after, $changedAt);
				},
			);
		}
		catch (Throwable $throwable)
		{
			$this->logError($throwable);
		}
	}

	private function retry(Task $before, Task $after, int $changedAt): void
	{
		try
		{
			$current = $this->taskRepository->getById($after->getId());
			if (!$this->isSameState($current, $after))
			{
				return;
			}

			$this->sendEvent($before, $after, $changedAt);
		}
		catch (Throwable $throwable)
		{
			$this->logError($throwable);
		}
	}

	private function isSameState(?Task $current, Task $after): bool
	{
		return
			$current !== null
			&& $current->getId() === $after->getId()
			&& $current->status === $after->status
			&& $current->deadlineTs === $after->deadlineTs;
	}

	private function logError(Throwable $throwable): void
	{
		try
		{
			$this->logger->logError($throwable);
		}
		catch (Throwable)
		{
		}
	}
}
