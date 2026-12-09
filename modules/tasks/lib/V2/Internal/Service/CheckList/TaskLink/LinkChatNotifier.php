<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

use Bitrix\Main\Application;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Integration\Im\ChatNotificationInterface;
use Bitrix\Tasks\V2\Internal\Integration\Im\NotificationType;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\UserRepositoryInterface;
use Throwable;

/**
 * System messages about the link in the chat of the source task.
 *
 * Both messages leave in a background job: the operations that cause them run inside a transaction, and a message
 * sent from there would tell about a state that may still roll back. A failure of the sending is logged and never
 * reaches the operation itself.
 */
class LinkChatNotifier
{
	public function __construct(
		private readonly ChatNotificationInterface $chatNotification,
		private readonly TaskRepositoryInterface $taskRepository,
		private readonly UserRepositoryInterface $userRepository,
	)
	{
	}

	public function notifyTaskCreated(
		int $sourceTaskId,
		int $itemId,
		int $checkListId,
		string $itemTitle,
		int $createdTaskId,
		int $userId,
	): void
	{
		if ($sourceTaskId <= 0 || $itemId <= 0)
		{
			return;
		}

		$this->send($sourceTaskId, $userId, NotificationType::CheckListItemTaskCreated, [
			'itemName' => $itemTitle,
			'itemId' => $itemId,
			'checkListId' => $checkListId,
			'createdTaskId' => $createdTaskId,
		]);
	}

	public function notifyLinksReleased(int $sourceTaskId, int $userId, int $itemsCount): void
	{
		if ($sourceTaskId <= 0 || $itemsCount <= 0)
		{
			return;
		}

		$this->send($sourceTaskId, $userId, NotificationType::CheckListTaskLinksRemoved, [
			'itemCount' => $itemsCount,
		]);
	}

	protected function schedule(callable $job): void
	{
		Application::getInstance()?->addBackgroundJob($job);
	}

	private function send(int $taskId, int $userId, NotificationType $type, array $args): void
	{
		$this->schedule(function () use ($taskId, $userId, $type, $args): void {
			try
			{
				$task = $this->taskRepository->getById($taskId);
				if ($task === null)
				{
					return;
				}

				$args['triggeredBy'] = $this->userRepository->getByIds([$userId])->findOneById($userId);

				$this->chatNotification->notify(type: $type, task: $task, args: $args);
			}
			catch (Throwable $exception)
			{
				LogFacade::logThrowable($exception);
			}
		});
	}
}
