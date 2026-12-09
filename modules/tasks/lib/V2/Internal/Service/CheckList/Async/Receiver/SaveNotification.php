<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Async\Receiver;

use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Storage\Db\Model\MessengerMessageTable;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;
use Bitrix\Main\Web\Json;
use Bitrix\Tasks\V2\Internal\Async\QueueId;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Entity\User;
use Bitrix\Tasks\V2\Internal\Integration\Im\ChatNotificationInterface;
use Bitrix\Tasks\V2\Internal\Integration\Im\NotificationType;
use Bitrix\Tasks\V2\Internal\Integration\Pull\Push\CheckListUpdated;
use Bitrix\Tasks\V2\Internal\Integration\Pull\Push\Service as PullService;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Async\Message\SaveNotification as SaveNotificationMessage;
use Bitrix\Tasks\V2\Internal\Service\Esg\Detector\ChecklistOperation;
use Bitrix\Tasks\V2\Internal\Service\Esg\Detector\ChecklistOperationDetector;
use Bitrix\Tasks\V2\Internal\Service\Esg\Detector\ChecklistOperationGrouper;
use Bitrix\Tasks\V2\Internal\Service\Esg\Detector\ChecklistOperationGroup;
use RuntimeException;

class SaveNotification extends AbstractReceiver
{
	public function __construct(
		private readonly ChatNotificationInterface $chatNotification,
		private readonly ChecklistOperationDetector $operationDetector,
		private readonly ChecklistOperationGrouper $operationGrouper,
		private readonly PullService $pullService,
	)
	{
	}

	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof SaveNotificationMessage)
		{
			return;
		}

		$completed = $message->completedEffects;
		$task = Task::mapFromArray($message->taskAfter);

		if (!$message->skipNotification && $message->triggeredUser !== null)
		{
			$this->deliverChat($message, $task, User::mapFromArray($message->triggeredUser), $completed);
		}

		if ($message->sendPull && $message->pushCheckList !== null && !in_array('pull', $completed, true))
		{
			if ($this->deliverPull($message))
			{
				$this->markCompleted($message, 'pull');
			}
		}
	}

	private function deliverChat(SaveNotificationMessage $message, Task $task, User $triggeredUser, array &$completed): void
	{
		$before = array_values($message->taskBefore['checklist'] ?? []);
		$after = array_values($message->taskAfter['checklist'] ?? []);
		$operations = $this->operationDetector->detectOperations($before, $after);
		$groups = $this->operationGrouper->groupOperations($operations);
		$effectIndex = 0;

		foreach ($groups as $group)
		{
			foreach ($this->notificationsForGroup($group) as $operation)
			{
				$key = 'chat:' . $effectIndex++;
				if (in_array($key, $completed, true))
				{
					continue;
				}

				$this->sendIndividualNotification($operation, $task, $triggeredUser);
				$this->markCompleted($message, $key);
				$completed[] = $key;
			}
		}
	}

	private function notificationsForGroup(ChecklistOperationGroup $group): array
	{
		$completed = $group->getOperationsByType(NotificationType::ChecklistCompleted);

		return $completed ?: $group->getOperations();
	}

	private function sendIndividualNotification(ChecklistOperation $operation, Task $task, User $triggeredUser): void
	{
		$args = [
			'triggeredBy' => $triggeredUser,
			'checklistName' => $operation->getChecklistName(),
			'itemCount' => $operation->getItemCount(),
		];

		if ($operation->getType() === NotificationType::ChecklistFilesAdded)
		{
			$args['fileCount'] = $operation->getItemCount();
		}
		if ($operation->getAssigneeName() !== null)
		{
			$args['assignee'] = new User(id: $operation->getAssigneeId(), name: $operation->getAssigneeName());
		}
		if ($operation->getItemName() !== null)
		{
			$args['itemName'] = $operation->getItemName();
		}
		if ($operation->getItemId() !== null)
		{
			$args['itemId'] = $operation->getItemId();
		}
		if ($operation->getItemIds() !== null)
		{
			$args['itemIds'] = $operation->getItemIds();
		}
		if ($operation->getAdditionalData())
		{
			$args['additionalData'] = $operation->getAdditionalData();
		}

		$this->chatNotification->notifyOrFail($operation->getType(), $task, $args);
	}

	private function deliverPull(SaveNotificationMessage $message): bool
	{
		if (!$this->pullService->isEnabled())
		{
			return false;
		}

		$container = Container::getInstance();
		$memberIds = $container->getTaskRepository()->getById($message->taskId)?->getMemberIds() ?? [];
		if (!$memberIds)
		{
			return false;
		}
		$recipients = $container->getTaskAccessService()->filterUsersWithAccess($message->taskId, $memberIds);
		if (!$recipients)
		{
			return false;
		}

		$this->pullService->send(
			$recipients,
			new CheckListUpdated(
				taskId: $message->taskId,
				revision: $message->revision,
				checklist: $message->pushCheckList,
				fromAi: $message->fromAi,
			),
		);

		return true;
	}

	protected function markCompleted(SaveNotificationMessage $message, string $effect): void
	{
		$itemId = $message->operationId . '_' . $message->taskId;
		$row = MessengerMessageTable::getRow([
			'select' => ['ID', 'PAYLOAD'],
			'filter' => [
				'=QUEUE_ID' => QueueId::SaveCheckListNotification->value,
				'=ITEM_ID' => $itemId,
			],
		]);
		if ($row === null)
		{
			throw new RuntimeException('Checklist notification message is missing');
		}

		$data = Json::decode($row['PAYLOAD']);
		$data['completedEffects'][] = $effect;
		$result = MessengerMessageTable::update((int)$row['ID'], ['PAYLOAD' => Json::encode($data)]);
		if (!$result->isSuccess())
		{
			throw new RuntimeException('Unable to mark checklist notification effect as completed');
		}

		$message->completedEffects[] = $effect;
	}
}
