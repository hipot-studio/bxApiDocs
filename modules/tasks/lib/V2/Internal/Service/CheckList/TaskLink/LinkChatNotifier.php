<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

use Bitrix\Main\Application;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Integration\Im\ChatNotificationInterface;
use Bitrix\Tasks\V2\Internal\Integration\Im\NotificationType;
use Bitrix\Tasks\V2\Internal\Repository\CheckListTaskLinkRepositoryInterface;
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
		private readonly CheckListTaskLinkRepositoryInterface $linkRepository,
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

		$this->send(
			$sourceTaskId,
			$userId,
			NotificationType::CheckListItemTaskCreated,
			[
				'itemName' => $itemTitle,
				'itemId' => $itemId,
				'checkListId' => $checkListId,
				'createdTaskId' => $createdTaskId,
			],
			fn (): bool => $this->isLinkStillThere($itemId, $createdTaskId),
		);
	}

	/**
	 * The message names the task born of the item, so it is true only while the link is: a creation taken back
	 * after the job was queued leaves neither the task nor the row, and the chat must hear nothing of it.
	 */
	private function isLinkStillThere(int $itemId, int $createdTaskId): bool
	{
		$link = $this->linkRepository->getByItemIds([$itemId])->getFirstEntity();

		return $link !== null && (int)$link->taskId === $createdTaskId;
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

	/**
	 * @param callable|null $isStillTrue Asked once the transaction is over, right before the sending.
	 */
	private function send(
		int $taskId,
		int $userId,
		NotificationType $type,
		array $args,
		?callable $isStillTrue = null,
	): void
	{
		$this->schedule(function () use ($taskId, $userId, $type, $args, $isStillTrue): void {
			try
			{
				$task = $this->taskRepository->getById($taskId);
				if ($task === null)
				{
					return;
				}

				if ($isStillTrue !== null && !$isStillTrue())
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
