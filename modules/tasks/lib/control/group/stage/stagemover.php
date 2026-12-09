<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Stage;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Helper\Analytics;
use Bitrix\Tasks\Integration\Bizproc\Listener;
use Bitrix\Tasks\Integration\Pull\PushCommand;
use Bitrix\Tasks\Integration\Pull\PushService;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Internals\Task\SortingTable;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Public\Command\Task\Kanban\AddTaskStageRelationCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Kanban\MoveTaskCommand;
use Bitrix\Tasks\V2\Public\Service\TaskStatusService;

/**
 * Moves board cards to a stage without sorting anchors: the batch semantics shared by the kanban
 * component group branch and the group action controller. A task refused by access or by a failed
 * update never stops the rest of the batch.
 *
 * Board level rights (sorting on the board, stage entity ownership) belong to the caller; here only
 * the stage own TO_UPDATE access and the task level status rights are enforced.
 */
class StageMover
{
	public const ERROR_MOVE_DENIED = 'TASKS_KANBAN_STAGE_MOVE_DENIED';
	public const ERROR_RESULT_REQUIRED = 'TASKS_KANBAN_STAGE_MOVE_RESULT_REQUIRED';

	public function __construct(
		private readonly int $userId,
		private readonly StageBoardContext $context,
		private readonly TaskStatusService $taskStatusService,
		private readonly string $eventGuid = '',
	)
	{
	}

	public static function canApplyStageUpdate(int $userId, int $taskId, array $stage): bool
	{
		if (!isset($stage['TO_UPDATE']) || empty($stage['TO_UPDATE_ACCESS']))
		{
			return true;
		}

		return \CTaskItem::getInstance($taskId, $userId)->checkAccess(
			ActionDictionary::getActionByLegacyId($stage['TO_UPDATE_ACCESS']),
			$stage['TO_UPDATE'],
		);
	}

	/**
	 * @return array<int, Result> task id => result of its own move
	 */
	public function moveBatch(
		BoardSnapshot $snapshot,
		int $stageId,
		bool $completeWithChecklist = false,
	): array
	{
		if (!$this->context->usesStageRelations())
		{
			return $this->moveBatchIndividually($snapshot, $stageId, $completeWithChecklist);
		}

		$this->context->applyStagesWorkMode();
		$results = [];
		$plans = [];
		$relationsByTask = [];

		foreach ($snapshot->tasks as $task)
		{
			$result = new Result();
			$results[$task->taskId] = $result;
			$plan = $this->prepareMove(
				$task,
				$stageId,
				$snapshot->stages,
				$snapshot->relations[$task->taskId] ?? [],
				$snapshot->members[$task->taskId] ?? null,
				$completeWithChecklist,
				$result,
			);
			if ($plan === null)
			{
				continue;
			}

			$plans[$task->taskId] = $plan;
			$relationsByTask[$task->taskId] = array_values(array_filter(
				$plan['relations'],
				static fn (array $relation): bool => (int)$relation['STAGE_ID'] !== $stageId,
			));
		}

		$relationIds = [];
		foreach ($relationsByTask as $relations)
		{
			array_push($relationIds, ...array_column($relations, 'ID'));
		}
		$relationIds = array_values(array_unique(array_map('intval', $relationIds)));
		$batchResult = new Result();
		if ($relationIds !== [])
		{
			StagesTable::setWorkMode($this->context->getStageRelationWorkMode());
			$batchResult = $this->moveTaskStageRelations(
				$relationIds,
				$stageId,
				function (array $deferredRelationIds) use ($plans, $relationsByTask, $results, $stageId): array {
					$deferredRelationIds = array_fill_keys(array_map('intval', $deferredRelationIds), true);
					$deleteRelationIds = [];
					foreach ($plans as $taskId => $plan)
					{
						$movedRelations = $relationsByTask[$taskId];
						if ($movedRelations !== [])
						{
							$this->completePreparedMove(
								$taskId,
								$stageId,
								$plan,
								$movedRelations,
								$results[$taskId],
								true,
							);
							if ($results[$taskId]->isSuccess())
							{
								foreach ($movedRelations as $relation)
								{
									$relationId = (int)$relation['ID'];
									if (isset($deferredRelationIds[$relationId]))
									{
										$deleteRelationIds[] = $relationId;
									}
								}
							}
						}
					}

					return $deleteRelationIds;
				},
			);
		}

		foreach ($plans as $taskId => $plan)
		{
			$movedRelations = $relationsByTask[$taskId];
			if ($movedRelations !== [])
			{
				if (!$batchResult->isSuccess())
				{
					$results[$taskId]->addErrors($batchResult->getErrors());
				}
				elseif ($results[$taskId]->isSuccess())
				{
					$this->publishPreparedMove($taskId, $stageId, $plan, $movedRelations);
				}

				continue;
			}

			$this->completePreparedMove($taskId, $stageId, $plan, [], $results[$taskId]);
			if ($results[$taskId]->isSuccess())
			{
				$this->publishPreparedMove($taskId, $stageId, $plan, []);
			}
		}

		return $results;
	}

	public function move(
		BoardTask $task,
		int $stageId,
		array $stages,
		array $relations = [],
		?array $members = null,
		bool $completeWithChecklist = false,
	): Result
	{
		$result = new Result();
		$this->context->applyStagesWorkMode();
		$plan = $this->prepareMove(
			$task,
			$stageId,
			$stages,
			$relations,
			$members,
			$completeWithChecklist,
			$result,
		);
		if ($plan === null)
		{
			return $result;
		}

		StagesTable::setWorkMode($this->context->getStageRelationWorkMode());
		$movedRelations = $this->moveStageRelations(
			$task->taskId,
			$plan['relations'],
			$stageId,
			$result,
		);
		if ($movedRelations === null)
		{
			return $result;
		}

		$this->completeStageRelationMove($plan, $movedRelations, $result);
		if ($result->isSuccess())
		{
			$this->publishPreparedMove($task->taskId, $stageId, $plan, $movedRelations);
		}

		return $result;
	}

	private function prepareMove(
		BoardTask $task,
		int $stageId,
		array $stages,
		array $relations,
		?array $members,
		bool $completeWithChecklist,
		Result $result,
	): ?array
	{
		if (!isset($stages[$stageId]))
		{
			$result->addError($this->getDeniedError());

			return null;
		}

		$targetStage = $stages[$stageId];
		if (!self::canApplyStageUpdate($this->userId, $task->taskId, $targetStage))
		{
			$result->addError($this->getDeniedError());

			return null;
		}

		$statusTransition = $this->resolveStatusTransition($task, $targetStage);
		if (!$this->canApplyStatusTransition($task->taskId, $statusTransition, $result))
		{
			return null;
		}

		$hasRelationOutsideTarget = false;
		if ($this->context->usesStageRelations())
		{
			foreach ($relations as $relation)
			{
				if ((int)$relation['STAGE_ID'] !== $stageId)
				{
					$hasRelationOutsideTarget = true;

					break;
				}
			}
		}

		// The column may already be final while the task has been reopened. The board position is a no-op,
		// but the status transition is still required to keep Scrum state consistent.
		if ($task->columnId === $stageId && !$hasRelationOutsideTarget)
		{
			$this->applyStatusTransition($task->taskId, $statusTransition, $completeWithChecklist, $result);
			if ($result->isSuccess() && $statusTransition === 'complete')
			{
				$this->publishPostCommitEffect(fn () => $this->sendCompleteAnalytics());
			}

			return null;
		}

		$updateParameters = $this->getUpdateParameters();
		$legacyTask = new \CTasks();
		if (
			!$this->context->usesStageRelations()
			&& isset($targetStage['TO_UPDATE'])
			&& !$legacyTask->update($task->taskId, $targetStage['TO_UPDATE'], $updateParameters)
		)
		{
			$result->addError($this->getDeniedError());

			return null;
		}

		if ($this->context->isTimeline())
		{
			SortingTable::deleteByTaskId($task->taskId);

			return null;
		}

		if (!$this->materializePersonalStageRelation($task, $stageId, $relations, $result))
		{
			return null;
		}

		if (!$this->context->usesStageRelations())
		{
			if (!$legacyTask->update($task->taskId, ['STAGE_ID' => $stageId], $updateParameters))
			{
				$result->addError($this->getDeniedError());

				return null;
			}

			$this->sendTaskStageUpdatedEvent($task, $members);
			SortingTable::deleteByTaskId($task->taskId);

			return null;
		}

		if ($this->context->isActiveSprint() && $relations === [])
		{
			$result->addError($this->getDeniedError());

			return null;
		}

		return [
			'task' => $task,
			'relations' => $relations,
			'members' => $members,
			'legacyTask' => $legacyTask,
			'updateParameters' => $updateParameters,
			'targetUpdate' => $targetStage['TO_UPDATE'] ?? null,
			'statusTransition' => $statusTransition,
			'completeWithChecklist' => $completeWithChecklist,
			'stageId' => $stageId,
		];
	}

	protected function completeStageRelationMove(
		array $plan,
		array $movedRelations,
		Result $result,
		bool $throwOnRollbackFailure = false,
	): void
	{
		/** @var BoardTask $task */
		$task = $plan['task'];
		if (
			$plan['targetUpdate'] !== null
			&& !$plan['legacyTask']->update($task->taskId, $plan['targetUpdate'], $plan['updateParameters'])
		)
		{
			$result->addError($this->getDeniedError());
			$relationsRolledBack = $this->rollbackStageRelations($movedRelations, $result);
			if ($throwOnRollbackFailure && !$relationsRolledBack)
			{
				throw new \RuntimeException('Failed to roll back task stage relations.');
			}

			return;
		}

		if (!$this->context->isActiveSprint())
		{
			SortingTable::deleteByTaskId($task->taskId);

			return;
		}

		StagesTable::setWorkMode(StagesTable::WORK_MODE_ACTIVE_SPRINT);
		if (!$plan['legacyTask']->update(
			$task->taskId,
			['STAGE_ID' => $plan['stageId']],
			$plan['updateParameters'],
		))
		{
			$result->addError($this->getDeniedError());
			$relationsRolledBack = $this->rollbackStageRelations($movedRelations, $result);
			if ($throwOnRollbackFailure && !$relationsRolledBack)
			{
				throw new \RuntimeException('Failed to roll back task stage relations.');
			}

			return;
		}

		$this->applyStatusTransition(
			$task->taskId,
			$plan['statusTransition'],
			$plan['completeWithChecklist'],
			$result,
			$throwOnRollbackFailure,
		);
		if (!$result->isSuccess())
		{
			$taskStageRolledBack = $this->rollbackTaskStage(
				$plan['legacyTask'],
				$task,
				$plan['updateParameters'],
				$result,
			);
			$relationsRolledBack = $this->rollbackStageRelations($movedRelations, $result);
			if ($throwOnRollbackFailure && (!$taskStageRolledBack || !$relationsRolledBack))
			{
				throw new \RuntimeException('Failed to roll back an active sprint stage move.');
			}

			return;
		}

		SortingTable::deleteByTaskId($task->taskId);
	}

	private function moveBatchIndividually(
		BoardSnapshot $snapshot,
		int $stageId,
		bool $completeWithChecklist,
	): array
	{
		$results = [];
		foreach ($snapshot->tasks as $task)
		{
			$results[$task->taskId] = $this->move(
				$task,
				$stageId,
				$snapshot->stages,
				$snapshot->relations[$task->taskId] ?? [],
				$snapshot->members[$task->taskId] ?? null,
				$completeWithChecklist,
			);
		}

		return $results;
	}

	protected function sendTaskStageUpdatedEvent(BoardTask $task, ?array $members = null): void
	{
		$params = [
			'taskId' => $task->taskId,
			'USER_ID' => $this->userId,
		];
		if ($this->eventGuid !== '')
		{
			$params['event_GUID'] = $this->eventGuid;
		}

		PushService::addEvent($members ?? $this->resolveTaskMembers($task), [
			'module_id' => 'tasks',
			'command' => PushCommand::TASK_STAGE_UPDATED,
			'params' => $params,
		]);
	}

	protected function moveTaskStageRelation(int $relationId, int $stageId): Result
	{
		return (new MoveTaskCommand(
			relationId: $relationId,
			stageId: $stageId,
		))->run();
	}

	protected function moveTaskStageRelations(
		array $relationIds,
		int $stageId,
		?callable $afterMove = null,
	): Result
	{
		$result = new Result();
		try
		{
			Container::getInstance()->getTaskStageService()->moveBatch($relationIds, $stageId, $afterMove);
		}
		catch (\Throwable $exception)
		{
			$result->addError(new Error($exception->getMessage()));
		}

		return $result;
	}

	private function completePreparedMove(
		int $taskId,
		int $stageId,
		array $plan,
		array $movedRelations,
		Result $result,
		bool $throwOnUnexpectedFailure = false,
	): void
	{
		try
		{
			$this->completeStageRelationMove(
				$plan,
				$movedRelations,
				$result,
				$throwOnUnexpectedFailure,
			);
		}
		catch (\Throwable $exception)
		{
			if ($throwOnUnexpectedFailure)
			{
				throw $exception;
			}

			if ($this->context->isActiveSprint())
			{
				$this->rollbackTaskStage(
					$plan['legacyTask'],
					$plan['task'],
					$plan['updateParameters'],
					$result,
				);
			}
			$this->rollbackStageRelations($movedRelations, $result);
			$result->addError(new Error($exception->getMessage()));
		}
	}

	private function publishPreparedMove(
		int $taskId,
		int $stageId,
		array $plan,
		array $movedRelations,
	): void
	{
		$this->publishPostCommitEffect(
			fn () => $this->notifyPersonalStageMoves($taskId, $stageId, $movedRelations),
		);

		/** @var BoardTask $task */
		$task = $plan['task'];
		$members = $this->context->isActiveSprint() ? $plan['members'] : [$this->context->ownerId];
		$this->publishPostCommitEffect(fn () => $this->sendTaskStageUpdatedEvent($task, $members));

		if ($plan['statusTransition'] === 'complete')
		{
			$this->publishPostCommitEffect(fn () => $this->sendCompleteAnalytics());
		}
	}

	private function publishPostCommitEffect(callable $effect): void
	{
		try
		{
			$effect();
		}
		catch (\Throwable $exception)
		{
			LogFacade::logThrowable($exception, 'TASKS_KANBAN_STAGE_MOVE');
		}
	}

	private function notifyPersonalStageMoves(int $taskId, int $stageId, array $relations): void
	{
		if (!$this->context->isPersonal())
		{
			return;
		}

		foreach ($relations as $relation)
		{
			Listener::onPlanTaskStageUpdate(
				$this->context->stagesEntityId,
				$taskId,
				$stageId,
			);
		}
	}

	private function moveStageRelations(int $taskId, array $relations, int $stageId, Result $result): ?array
	{
		if ($this->context->isActiveSprint() && $relations === [])
		{
			$result->addError($this->getDeniedError());

			return null;
		}

		$movedRelations = [];
		try
		{
			foreach ($relations as $relation)
			{
				$moveResult = $this->moveTaskStageRelation((int)$relation['ID'], $stageId);
				if (!$moveResult->isSuccess())
				{
					$result->addErrors($moveResult->getErrors());
					$this->rollbackStageRelations($movedRelations, $result);

					return null;
				}

				$movedRelations[] = $relation;
				if ($this->context->isPersonal() && $stageId !== (int)$relation['STAGE_ID'])
				{
					Listener::onPlanTaskStageUpdate(
						$this->context->stagesEntityId,
						$taskId,
						$stageId,
					);
				}
			}
		}
		catch (\Throwable $exception)
		{
			$result->addError(new Error($exception->getMessage()));
			$this->rollbackStageRelations($movedRelations, $result);

			return null;
		}

		return $movedRelations;
	}

	private function rollbackStageRelations(array $relations, Result $result): bool
	{
		$isSuccess = true;
		foreach (array_reverse($relations) as $relation)
		{
			try
			{
				$rollbackResult = $this->moveTaskStageRelation(
					(int)$relation['ID'],
					(int)$relation['STAGE_ID'],
				);
				if (!$rollbackResult->isSuccess())
				{
					$isSuccess = false;
					$result->addErrors($rollbackResult->getErrors());
				}
			}
			catch (\Throwable)
			{
				$isSuccess = false;
				$result->addError($this->getDeniedError());
			}
		}

		return $isSuccess;
	}

	private function resolveStatusTransition(BoardTask $task, array $targetStage): ?string
	{
		if (!$this->context->isActiveSprint())
		{
			return null;
		}

		$isFinalStatus = in_array($task->status, Status::getCompletedStatuses(), true);
		if (($targetStage['SYSTEM_TYPE'] ?? '') === StagesTable::SYS_TYPE_FINISH)
		{
			return $isFinalStatus ? null : 'complete';
		}

		if (!$isFinalStatus)
		{
			return null;
		}

		return $task->status === Status::SUPPOSEDLY_COMPLETED ? 'disapprove' : 'renew';
	}

	private function canApplyStatusTransition(int $taskId, ?string $transition, Result $result): bool
	{
		if ($transition === null)
		{
			return true;
		}

		try
		{
			$task = \CTaskItem::getInstance($taskId, $this->userId);
			if ($transition === 'complete')
			{
				if (!$task->checkAccess(ActionDictionary::ACTION_TASK_COMPLETE_RESULT))
				{
					$result->addError(
						new Error(
							(string)Loc::getMessage(self::ERROR_RESULT_REQUIRED),
							self::ERROR_RESULT_REQUIRED,
						),
					);

					return false;
				}

				if (
					!$task->checkAccess(ActionDictionary::ACTION_TASK_COMPLETE)
					&& !$task->checkAccess(ActionDictionary::ACTION_TASK_APPROVE)
				)
				{
					$result->addError($this->getDeniedError());

					return false;
				}
			}
			elseif (
				$transition === 'renew'
				&& !$task->checkAccess(ActionDictionary::ACTION_TASK_RENEW)
			)
			{
				$result->addError($this->getDeniedError());

				return false;
			}
			elseif (
				$transition === 'disapprove'
				&& !$task->checkAccess(ActionDictionary::ACTION_TASK_DISAPPROVE)
			)
			{
				$result->addError($this->getDeniedError());

				return false;
			}
		}
		catch (\Throwable $exception)
		{
			$result->addError(new Error($exception->getMessage()));

			return false;
		}

		return true;
	}

	private function applyStatusTransition(
		int $taskId,
		?string $transition,
		bool $completeWithChecklist,
		Result $result,
		bool $throwOnUnexpectedFailure = false,
	): void
	{
		if ($transition === null)
		{
			return;
		}

		try
		{
			if ($transition === 'complete')
			{
				$transitionResult = $this->taskStatusService->complete(
					$taskId,
					$this->userId,
					$this->eventGuid,
					$completeWithChecklist,
				);
			}
			elseif ($transition === 'disapprove')
			{
				$transitionResult = $this->taskStatusService->disapprove($taskId, $this->userId, $this->eventGuid);
			}
			else
			{
				$transitionResult = $this->taskStatusService->renew($taskId, $this->userId, $this->eventGuid);
			}

			if (!$transitionResult->isSuccess())
			{
				$result->addErrors($transitionResult->getErrors());

				return;
			}

		}
		catch (\Throwable $exception)
		{
			if ($throwOnUnexpectedFailure)
			{
				throw $exception;
			}

			$result->addError(new Error($exception->getMessage()));
		}
	}

	private function rollbackTaskStage(
		\CTasks $legacyTask,
		BoardTask $task,
		array $updateParameters,
		Result $result,
	): bool
	{
		try
		{
			StagesTable::setWorkMode(StagesTable::WORK_MODE_ACTIVE_SPRINT);
			if (!$legacyTask->update($task->taskId, ['STAGE_ID' => $task->columnId], $updateParameters))
			{
				$result->addError($this->getDeniedError());

				return false;
			}
		}
		catch (\Throwable)
		{
			$result->addError($this->getDeniedError());

			return false;
		}

		return true;
	}

	private function materializePersonalStageRelation(
		BoardTask $task,
		int $stageId,
		array &$relations,
		Result $moveResult,
	): bool
	{
		if (
			!$this->context->isPersonal()
			|| $this->context->isTimeline()
			|| $task->columnId === $stageId
			|| !empty($relations)
		)
		{
			return true;
		}

		$result = (new AddTaskStageRelationCommand(
			taskId: $task->taskId,
			stageId: $stageId,
		))->run();
		if (!$result->isSuccess())
		{
			$moveResult->addErrors($result->getErrors());

			return false;
		}

		$relations[] = [
			'ID' => (int)$result->getId(),
			'TASK_ID' => $task->taskId,
			'STAGE_ID' => $stageId,
		];

		Listener::onPlanTaskStageUpdate(
			$this->context->stagesEntityId,
			$task->taskId,
			$stageId,
		);

		return true;
	}

	private function resolveTaskMembers(BoardTask $task): array
	{
		return (new BoardTaskResolver($this->userId, $this->context))
			->resolveMembers([$task])[$task->taskId] ?? []
		;
	}

	private function sendCompleteAnalytics(): void
	{
		if (!$this->context->isActiveSprint())
		{
			return;
		}

		Analytics::getInstance($this->userId)->onTaskComplete(
			Analytics::SECTION['scrum'],
			Analytics::SUB_SECTION['kanban'],
			Analytics::ELEMENT['complete_button'],
		);
	}

	private function getUpdateParameters(): array
	{
		return $this->eventGuid === '' ? [] : ['META::EVENT_GUID' => $this->eventGuid];
	}

	private function getDeniedError(): Error
	{
		return new Error(
			(string)Loc::getMessage(self::ERROR_MOVE_DENIED),
			self::ERROR_MOVE_DENIED,
		);
	}
}
