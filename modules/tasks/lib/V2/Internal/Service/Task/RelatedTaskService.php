<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\Entity\HistoryLog;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Entity\User;
use Bitrix\Tasks\V2\Internal\Repository\RelatedTaskRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Interaction\InteractionOrigin;
use Bitrix\Tasks\V2\Internal\Service\Interaction\InteractionRecorder;
use Bitrix\Tasks\V2\Internal\Service\Ranking\EventType;
use Bitrix\Tasks\V2\Internal\Service\Ranking\RelationKind;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\UpdateTaskService;

class RelatedTaskService
{
	public function __construct(
		private readonly RelatedTaskRepositoryInterface $relatedTaskRepository,
		private readonly UpdateTaskService $updateService,
		private readonly HistoryService $historyService,
		private readonly InteractionRecorder $interactionRecorder,
		private readonly TaskRightService $taskRightService,
	)
	{
	}

	public function add(
		int $taskId,
		array $relatedTaskIds,
		int $userId,
		InteractionOrigin $origin = InteractionOrigin::System,
	): Task
	{
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);

		if (in_array($taskId, $relatedTaskIds, true))
		{
			foreach ($relatedTaskIds as $i => $relatedTaskId)
			{
				if ($relatedTaskId === $taskId)
				{
					unset($relatedTaskIds[$i]);
				}
			}
		}

		// The link is undirected, so a link to a task the user cannot read would show up on that task too.
		$relatedTaskIds = $this->taskRightService->filterReadable($userId, array_values($relatedTaskIds));

		if (empty($relatedTaskIds))
		{
			return new Task(id: $taskId);
		}

		$previous = $this->relatedTaskRepository->getRelatedTaskIds($taskId);

		$this->relatedTaskRepository->save($taskId, $relatedTaskIds);

		$new = array_unique(array_merge($previous, $relatedTaskIds));

		$this->updateHistory(
			taskId: $taskId,
			userId: $userId,
			previous: $previous,
			new: $new,
		);

		$updatedTask = $this->updateChanges(
			taskId: $taskId,
			userId: $userId,
			dependsOn: $new,
		);

		// Targets = only the links this call created: re-picking an already related
		// task must not add weight again.
		$this->interactionRecorder->recordBatch(
			userId: $userId,
			taskIds: array_values(array_diff($relatedTaskIds, $previous)),
			eventType: EventType::Relation,
			relationKind: RelationKind::Related,
			origin: $origin,
		);

		return $updatedTask->cloneWith(['dependsOn' => $new]);
	}

	public function delete(int $taskId, array $relatedTaskIds, int $userId): Task
	{
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);
		if (empty($relatedTaskIds))
		{
			throw new ArgumentException('Empty related task IDs array provided.', 'relatedTaskIds');
		}

		// Dropping the row would take the link off the task on its other end as well.
		$relatedTaskIds = $this->taskRightService->filterReadable($userId, $relatedTaskIds);

		if (empty($relatedTaskIds))
		{
			return new Task(id: $taskId);
		}

		$previous = $this->relatedTaskRepository->getRelatedTaskIds($taskId);

		$this->relatedTaskRepository->deleteByRelatedTaskIds($taskId, $relatedTaskIds);

		$new =  array_unique(array_diff($previous, $relatedTaskIds));

		$this->updateHistory(
			taskId: $taskId,
			userId: $userId,
			previous: $previous,
			new: $new,
		);

		$updatedTask = $this->updateChanges(
			taskId: $taskId,
			userId: $userId,
			dependsOn: $new,
		);

		return $updatedTask->cloneWith(['dependsOn' => $new]);
	}

	public function set(int $taskId, array $relatedTaskIds, int $userId): Task
	{
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);

		if (in_array($taskId, $relatedTaskIds, true))
		{
			foreach ($relatedTaskIds as $i => $relatedTaskId)
			{
				if ($relatedTaskId === $taskId)
				{
					unset($relatedTaskIds[$i]);
				}
			}
		}

		if (empty($relatedTaskIds))
		{
			return new Task(id: $taskId);
		}

		$previous = $this->relatedTaskRepository->getRelatedTaskIds($taskId);
		$target = array_values($relatedTaskIds);

		// Only the difference is written: the stored direction of a surviving link must not change.
		$removable = array_values(array_diff($previous, $target));
		$addable = array_values(array_diff($target, $previous));

		$readable = $this->taskRightService->filterReadable($userId, array_merge($removable, $addable));
		$removed = array_values(array_intersect($removable, $readable));
		$added = array_values(array_intersect($addable, $readable));

		$this->relatedTaskRepository->deleteByRelatedTaskIds($taskId, $removed);
		$this->relatedTaskRepository->save($taskId, $added);

		// The history and the answer hold the stored set, not the requested one.
		$written = array_values(array_diff(array_merge($previous, $added), $removed));

		$this->updateHistory(
			taskId: $taskId,
			userId: $userId,
			previous: $previous,
			new: $written,
		);

		$updatedTask = $this->updateChanges(
			taskId: $taskId,
			userId: $userId,
			dependsOn: $written,
		);

		return $updatedTask->cloneWith(['dependsOn' => $written]);
	}

	private function updateHistory(int $taskId, int $userId, array $previous, array $new): void
	{
		$log = new HistoryLog(
			createdDateTs: time(),
			userId: $userId,
			taskId: $taskId,
			field: 'DEPENDS_ON',
			fromValue: implode(',', $previous),
			toValue: implode(',',  $new),
		);

		$this->historyService->add($log);
	}

	private function updateChanges(int $taskId, int $userId, array $dependsOn): Task
	{
		$task = new Task(
			id: $taskId,
			changedTs: time(),
			changedBy: new User(id: $userId),
			dependsOn: $dependsOn,
		);

		return $this->updateService->update(
			task: $task,
			config: new UpdateConfig($userId),
		);
	}
}
