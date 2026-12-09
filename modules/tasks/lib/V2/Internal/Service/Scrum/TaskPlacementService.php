<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Scrum;

use Bitrix\Main\Error;
use Bitrix\Main\Errorable;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Tasks\Helper\Analytics;
use Bitrix\Tasks\Scrum\Form\EntityForm;
use Bitrix\Tasks\Scrum\Form\ItemForm;
use Bitrix\Tasks\Scrum\Service\EntityService;
use Bitrix\Tasks\Scrum\Service\ItemService;
use Bitrix\Tasks\Scrum\Service\KanbanService;
use Bitrix\Tasks\Scrum\Service\PushService;
use Bitrix\Tasks\Scrum\Service\TaskService;

/**
 * Moves the scrum item of a task between the backlog and the sprints of its project, repeating the
 * order of operations of the scrum board. Access is checked by the caller: neither this service nor
 * the scrum services below it check any right.
 *
 * The scrum item of the task is an argument, not a lookup: the caller has to resolve it anyway to
 * know the project the right is checked against, and reading it twice per move is a waste. Every
 * check of the move is made here, on the item that was handed over, and that item is bound to the
 * task id of the move before anything is written.
 */
class TaskPlacementService
{
	/**
	 * The code of every refusal of a move, one per case, named after its own value. The two codes of
	 * a missing target entity are raised by the caller, which is the side that resolves that entity:
	 * the vocabulary of the move stays in one place.
	 */
	public const ERROR_TASK_NOT_IN_SCRUM = 'TASK_NOT_IN_SCRUM';
	public const ERROR_TASK_ALREADY_PLACED = 'TASK_ALREADY_PLACED';
	public const ERROR_TASK_IN_ANOTHER_SCRUM_PROJECT = 'TASK_IN_ANOTHER_SCRUM_PROJECT';
	public const ERROR_SCRUM_ENTITY_NOT_FOUND = 'SCRUM_ENTITY_NOT_FOUND';
	public const ERROR_BACKLOG_NOT_FOUND = 'BACKLOG_NOT_FOUND';
	public const ERROR_ACTIVE_SPRINT_NOT_FOUND = 'ACTIVE_SPRINT_NOT_FOUND';
	public const ERROR_COMPLETED_SPRINT_IS_CLOSED = 'COMPLETED_SPRINT_IS_CLOSED';
	public const ERROR_COULD_NOT_MOVE_TASK = 'COULD_NOT_MOVE_TASK';

	public function __construct(
		private readonly ItemService $itemService,
		private readonly EntityService $entityService,
		private readonly KanbanService $kanbanService,
		private readonly TaskService $scrumTaskService,
	)
	{
	}

	public function moveTaskToBacklog(
		int $taskId,
		ItemForm $item,
		EntityForm $backlog,
		int $userId,
	): Result
	{
		$result = $this->move($taskId, $item, $backlog, $userId);
		if ($result->isSuccess())
		{
			// A task in the backlog has no stage; the field keeps the two directions symmetric.
			$result->setData(['stageId' => 0]);
		}

		return $result;
	}

	public function moveTaskToActiveSprint(
		int $taskId,
		ItemForm $item,
		EntityForm $activeSprint,
		int $userId,
	): Result
	{
		// The kanban step of the move refuses a sprint without its system initial stage, and it
		// refuses it after moveItems() has already committed the move of the items, with no
		// transaction to roll that back. So the stage is resolved here, ahead of the write: the move
		// does not start when it cannot be answered, and the value resolved is the one the answer
		// carries, so the stages are not read again once the move is done. A sprint that does not
		// exist is refused by move() itself, with its own code, so its stage is not asked for.
		$stageId = 0;
		if (!$activeSprint->isEmpty())
		{
			$stageId = $this->kanbanService->getDefaultStageId($activeSprint->getId());
			if ($stageId <= 0)
			{
				return (new Result())->addError(
					new Error('Failed to move the task', self::ERROR_COULD_NOT_MOVE_TASK)
				);
			}
		}

		$result = $this->move($taskId, $item, $activeSprint, $userId);
		if ($result->isSuccess())
		{
			$result->setData(['stageId' => $stageId]);
		}

		return $result;
	}

	private function move(int $taskId, ItemForm $item, EntityForm $targetEntity, int $userId): Result
	{
		$result = new Result();

		if ($taskId <= 0 || $targetEntity->isEmpty())
		{
			return $result->addError(
				new Error('Scrum entity was not found', self::ERROR_SCRUM_ENTITY_NOT_FOUND)
			);
		}

		if ($item->isEmpty())
		{
			return $result->addError(
				new Error('Task is not in a scrum project', self::ERROR_TASK_NOT_IN_SCRUM)
			);
		}

		if ($item->getEntityId() === $targetEntity->getId())
		{
			return $result->addError(
				new Error('Task is already in the target scrum entity', self::ERROR_TASK_ALREADY_PLACED)
			);
		}

		$sourceEntity = $this->entityService->getEntityById($item->getEntityId());
		if ($sourceEntity->isEmpty() || $sourceEntity->getGroupId() !== $targetEntity->getGroupId())
		{
			return $result->addError(
				new Error('Task belongs to another scrum project', self::ERROR_TASK_IN_ANOTHER_SCRUM_PROJECT)
			);
		}

		// The content of a completed sprint is the base of the sprint statistics and stays as it is.
		if ($sourceEntity->isCompletedSprint())
		{
			return $result->addError(
				new Error('Completed sprint cannot be changed', self::ERROR_COMPLETED_SPRINT_IS_CLOSED)
			);
		}

		return $this->moveItems($result, $taskId, $item, $sourceEntity, $targetEntity, $userId);
	}

	private function moveItems(
		Result $result,
		int $taskId,
		ItemForm $item,
		EntityForm $sourceEntity,
		EntityForm $targetEntity,
		int $userId,
	): Result
	{
		$groupId = $targetEntity->getGroupId();

		$knownTaskServiceErrors = $this->countErrors($this->scrumTaskService);
		$subTaskIds = array_map('intval', $this->scrumTaskService->getSubTaskIds($groupId, $taskId));
		$newErrors = $this->errorsAddedAfter($this->scrumTaskService, $knownTaskServiceErrors);
		if ($newErrors)
		{
			return $result->addErrors($newErrors);
		}

		$idsToMove = array_merge([$taskId], $subTaskIds);

		$knownItemServiceErrors = $this->countErrors($this->itemService);
		$itemIds = array_map('intval', $this->itemService->getItemIdsBySourceIds($idsToMove));

		// The checks of the move are made on the item that was handed over, the move itself is made
		// on the items read back by task id: the two are bound here. Without that binding a pair of
		// arguments that do not belong to each other passes every check and moves the items of
		// another task, and a task whose item is gone answers success having moved nothing - while
		// moveItemsToEntity() renumbers the target entity for an empty list.
		if (!in_array($item->getId(), $itemIds, true))
		{
			return $result->addError(
				new Error('Task is not in a scrum project', self::ERROR_TASK_NOT_IN_SCRUM)
			);
		}

		$this->itemService->moveItemsToEntity($itemIds, $targetEntity->getId(), $this->getPushService());
		$newErrors = $this->errorsAddedAfter($this->itemService, $knownItemServiceErrors);
		if ($newErrors)
		{
			return $result->addErrors($newErrors);
		}

		$knownKanbanServiceErrors = $this->countErrors($this->kanbanService);

		// A refused kanban step leaves the items already moved, so the move is put back before the
		// refusal is answered - the same compensation the board makes at the same point
		// (tasks.scrum class.php, the move between entities). Without it the answer says the move
		// failed while the task has changed its place, and the client rolls its optimistic state
		// back to a place the server no longer holds.
		//
		// The compensation is the one of the board and carries its limits: it puts the entity back,
		// not the sort values the move assigned, and it cannot undo stages already updated inside
		// the per-item kanban loop. Both paths share that residue, and it stays the documented risk.
		if (
			$targetEntity->isActiveSprint()
			&& !$this->kanbanService->addTasksToKanban($targetEntity->getId(), $idsToMove)
		)
		{
			$this->itemService->updateEntityIdToItems($sourceEntity->getId(), $itemIds);
			$result->addErrors($this->errorsAddedAfter($this->itemService, $knownItemServiceErrors));

			return $this->addKanbanErrors($result, $knownKanbanServiceErrors);
		}

		if (
			$sourceEntity->isActiveSprint()
			&& !$this->kanbanService->removeTasksFromKanban($sourceEntity->getId(), $idsToMove)
		)
		{
			$this->itemService->updateEntityIdToItems($sourceEntity->getId(), $itemIds);
			$result->addErrors($this->errorsAddedAfter($this->itemService, $knownItemServiceErrors));

			return $this->addKanbanErrors($result, $knownKanbanServiceErrors);
		}

		// As on the board, only a move between the backlog and a sprint reaches the task history.
		if ($sourceEntity->getEntityType() !== $targetEntity->getEntityType())
		{
			foreach ($idsToMove as $movedTaskId)
			{
				TaskService::addTaskMovingToLog($movedTaskId, $groupId);
			}
		}

		$this->sendAnalytics($userId);

		return $result;
	}

	private function addKanbanErrors(Result $result, int $knownErrorCount): Result
	{
		$errors = $this->errorsAddedAfter($this->kanbanService, $knownErrorCount);
		if (!$errors)
		{
			return $result->addError(new Error('Failed to move the task', self::ERROR_COULD_NOT_MOVE_TASK));
		}

		return $result->addErrors($errors);
	}

	private function countErrors(Errorable $service): int
	{
		return count($service->getErrors());
	}

	/**
	 * The scrum services are shared, so only the errors of this operation belong to its result.
	 *
	 * @return Error[]
	 */
	private function errorsAddedAfter(Errorable $service, int $knownErrorCount): array
	{
		return array_slice($service->getErrors(), $knownErrorCount);
	}

	private function getPushService(): ?PushService
	{
		return Loader::includeModule('pull') ? new PushService() : null;
	}

	private function sendAnalytics(int $userId): void
	{
		$isDemo = (Loader::includeModule('bitrix24') && \CBitrix24::IsDemoLicense()) ? 'Y' : 'N';

		Analytics::getInstance($userId)->onTaskUpdate(
			event: Analytics::EVENT['task_update'],
			subSection: Analytics::SUB_SECTION['task_card'],
			params: [
				'p1' => 'isDemo_' . $isDemo,
			],
		);
	}
}
