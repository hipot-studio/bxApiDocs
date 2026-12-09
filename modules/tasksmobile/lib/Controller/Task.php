<?php

namespace Bitrix\TasksMobile\Controller;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Mobile\Provider\ViewersProvider;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Task\Completion\TaskCompletionService;
use Bitrix\Tasks\V2\Public\Command\Task\Deadline\UpdateDeadlineCommand;
use Bitrix\TasksMobile\Dto\DiskFileDto;
use Bitrix\TasksMobile\Dto\TaskDto;
use Bitrix\TasksMobile\Dto\TaskRequestFilter;
use Bitrix\TasksMobile\Provider\ChecklistProvider;
use Bitrix\TasksMobile\Provider\KanbanFieldsProvider;
use Bitrix\TasksMobile\Provider\StageProvider;
use Bitrix\TasksMobile\Provider\TaskProvider;
use Bitrix\TasksMobile\Provider\TasksMoveStageProvider;
use Bitrix\TasksMobile\Settings;
use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\TasksMobile\Provider\AhaMomentProvider;
use Bitrix\TasksMobile\Feature\ChatFeature;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepository;
use Bitrix\Main\Localization\Loc;

class Task extends Base
{
	private const READ_ACTIONS = [
		'get',
		'getUserListTasks',
		'getUserPlannerTasks',
		'getUserDeadlineTasks',
		'getProjectListTasks',
		'getProjectPlannerTasks',
		'getProjectDeadlineTasks',
		'getProjectKanbanTasks',
		'getDashboardSettings',
	];

	/** these write, and they close the session all the same: dragging a task across the board needs none of it */
	private const STAGE_MOVE_ACTIONS = [
		'updateUserPlannerTaskStage',
		'updateUserDeadlineTaskStage',
		'updateProjectPlannerTaskStage',
		'updateProjectDeadlineTaskStage',
		'updateProjectKanbanTaskStage',
	];

	protected function getQueryActionNames(): array
	{
		return [...self::READ_ACTIONS, ...self::STAGE_MOVE_ACTIONS];
	}

	protected function getReadActionNames(): array
	{
		return self::READ_ACTIONS;
	}

	/**
	 * @param string $order
	 * @param array $extra
	 * @param TaskRequestFilter $searchParams
	 * @param PageNavigation|null $pageNavigation
	 * @return array
	 */
	public function getUserListTasksAction(
		TaskRequestFilter $searchParams,
		string $order = TaskProvider::ORDER_ACTIVITY,
		?bool $isASC = null,
		array $extra = [],
		PageNavigation $pageNavigation = null,
	): array
	{
		$result = (new TaskProvider(
			$this->getCurrentUser()?->getId(),
			$order,
			$isASC,
			$extra,
			$searchParams,
			$pageNavigation,
		))->getUserListTasks();

		return $this->convertKeysToCamelCase($result);
	}

	/**
	 * @param int|null $stageId
	 * @param string $order
	 * @param array $extra
	 * @param TaskRequestFilter $searchParams
	 * @param PageNavigation|null $pageNavigation
	 * @return array
	 */
	public function getUserPlannerTasksAction(
		TaskRequestFilter $searchParams,
		?int $stageId = null,
		string $order = TaskProvider::ORDER_ACTIVITY,
		?bool $isASC = null,
		array $extra = [],
		PageNavigation $pageNavigation = null,
	): array
	{
		$result = (new TaskProvider(
			$this->getCurrentUser()?->getId(),
			$order,
			$isASC,
			$extra,
			$searchParams,
			$pageNavigation,
		))->getUserPlannerTasks($stageId);

		return $this->convertKeysToCamelCase($result);
	}

	/**
	 * @param int|null $stageId
	 * @param string $order
	 * @param array $extra
	 * @param TaskRequestFilter $searchParams
	 * @param PageNavigation|null $pageNavigation
	 * @return array
	 */
	public function getUserDeadlineTasksAction(
		TaskRequestFilter $searchParams,
		?int $stageId = null,
		string $order = TaskProvider::ORDER_ACTIVITY,
		?bool $isASC = null,
		array $extra = [],
		PageNavigation $pageNavigation = null,
	): array
	{
		$result = (new TaskProvider(
			$this->getCurrentUser()?->getId(),
			$order,
			$isASC,
			$extra,
			$searchParams,
			$pageNavigation,
		))->getUserDeadlineTasks($stageId);

		return $this->convertKeysToCamelCase($result);
	}

	/**
	 * @param int $projectId
	 * @param string $order
	 * @param array $extra
	 * @param TaskRequestFilter $searchParams
	 * @param PageNavigation|null $pageNavigation
	 * @return array
	 */
	public function getProjectListTasksAction(
		TaskRequestFilter $searchParams,
		int $projectId,
		string $order = TaskProvider::ORDER_ACTIVITY,
		?bool $isASC = null,
		array $extra = [],
		PageNavigation $pageNavigation = null,
	): array
	{
		$result = (new TaskProvider(
			$this->getCurrentUser()?->getId(),
			$order,
			$isASC,
			$extra,
			$searchParams,
			$pageNavigation,
		))->getProjectListTasks($projectId);

		return $this->convertKeysToCamelCase($result);
	}

	/**
	 * @param int $projectId
	 * @param int|null $stageId
	 * @param string $order
	 * @param array $extra
	 * @param TaskRequestFilter $searchParams
	 * @param PageNavigation|null $pageNavigation
	 * @return array
	 */
	public function getProjectPlannerTasksAction(
		TaskRequestFilter $searchParams,
		int $projectId,
		?int $stageId = null,
		string $order = TaskProvider::ORDER_ACTIVITY,
		?bool $isASC = null,
		array $extra = [],
		PageNavigation $pageNavigation = null,
	): array
	{
		$result = (new TaskProvider(
			$this->getCurrentUser()?->getId(),
			$order,
			$isASC,
			$extra,
			$searchParams,
			$pageNavigation,
		))->getProjectPlannerTasks($projectId, $stageId);

		return $this->convertKeysToCamelCase($result);
	}

	/**
	 * @param int $projectId
	 * @param int|null $stageId
	 * @param string $order
	 * @param array $extra
	 * @param TaskRequestFilter $searchParams
	 * @param PageNavigation|null $pageNavigation
	 * @return array
	 */
	public function getProjectDeadlineTasksAction(
		TaskRequestFilter $searchParams,
		int $projectId,
		?int $stageId = null,
		string $order = TaskProvider::ORDER_ACTIVITY,
		?bool $isASC = null,
		array $extra = [],
		PageNavigation $pageNavigation = null,
	): array
	{
		$result = (new TaskProvider(
			$this->getCurrentUser()?->getId(),
			$order,
			$isASC,
			$extra,
			$searchParams,
			$pageNavigation,
		))->getProjectDeadlineTasks($projectId, $stageId);

		return $this->convertKeysToCamelCase($result);
	}

	/**
	 * @param int $projectId
	 * @param int|null $stageId
	 * @param string $order
	 * @param array $extra
	 * @param TaskRequestFilter $searchParams
	 * @param PageNavigation|null $pageNavigation
	 * @return array
	 */
	public function getProjectKanbanTasksAction(
		TaskRequestFilter $searchParams,
		int $projectId,
		?int $stageId = null,
		string $order = TaskProvider::ORDER_ACTIVITY,
		?bool $isASC = null,
		array $extra = [],
		PageNavigation $pageNavigation = null,
	): array
	{
		$result = (new TaskProvider(
			$this->getCurrentUser()?->getId(),
			$order,
			$isASC,
			$extra,
			$searchParams,
			$pageNavigation,
		))->getProjectKanbanTasks($projectId, $stageId);

		return $this->convertKeysToCamelCase($result);
	}

	public function getDashboardSettingsAction(Settings $settings, int $projectId = 0, int $ownerId = 0): array
	{
		return [
			'view' => 'LIST',
			'displayFields' => KanbanFieldsProvider::getFullState($this->getCurrentUser()?->getId() ?? 0),
			'calendarSettings' => \Bitrix\Tasks\Util\Calendar::getSettings(),
		];
	}

	public function getAction(int $taskId, $params = []): array|TaskDto
	{
		try
		{
			$userId = $this->getCurrentUser()?->getId();

			$provider = new TaskProvider($userId);
			$workMode = is_string($params['WORK_MODE']) && StagesTable::checkWorkMode($params['WORK_MODE'])
				? $params['WORK_MODE']
				: StagesTable::WORK_MODE_GROUP;
			$kanbanOwnerId = isset($params['KANBAN_OWNER_ID']) && (int)$params['KANBAN_OWNER_ID'] !== 0
				? (int)$params['KANBAN_OWNER_ID']
				: null;

			if (($params['MARKED_AS_VIEWED'] ?? 'Y') === 'Y')
			{
				if (TaskAccessController::can($userId, ActionDictionary::ACTION_TASK_READ, $taskId))
				{
					ViewersProvider::setUserContentView('TASK', $taskId, $userId);
				}
			}

			$getResult = $provider->getFullTask($taskId, $workMode, $kanbanOwnerId);

			if (($params['WITH_RESULT_DATA'] ?? 'Y') === 'Y')
			{
				$taskResultResult = $this->forward(new Result(), 'list', ['taskId' => $taskId]);
				$getResult = [
					...$getResult,
					'results' => $taskResultResult['results'],
					'users' => [...$getResult['users'], ...($taskResultResult['users'] ?? [])],
				];
			}

			if (($params['WITH_CHECKLIST_DATA'] ?? 'Y') === 'Y')
			{
				$checklistProvider = new ChecklistProvider($userId);
				$getResult = [
					...$getResult,
					'checklist' => [
						'CAN_ADD' => $checklistProvider->canAdd($taskId),
						'TREE' => $checklistProvider->getChecklistTree($taskId),
					],
				];
			}

			$ahaMomentAlreadyShown = (new AhaMomentProvider())?->isAhaMomentAlreadyShown('chat_button_moment_enabled');
			if (!$ahaMomentAlreadyShown)
			{
				$getResult['aha_moments'] = ['chat_button_moment_enabled'];
			}

			$this->subscribeUserToViewPush($taskId);

			return $this->convertKeysToCamelCase($getResult);
		}
		catch (\Exception $exception)
		{
			if (
				$exception instanceof \TasksException
				&& $exception->checkOfType(\TasksException::TE_TASK_NOT_FOUND_OR_NOT_ACCESSIBLE)
			)
			{
				$isTaskExists = Container::getInstance()->get(TaskRepository::class)->isExists($taskId);
				if (
					$isTaskExists
					&& !TaskAccessController::can($userId, ActionDictionary::ACTION_TASK_READ, $taskId)
				)
				{
					$this->addError(new Error(Loc::getMessage('M_TASK_ACCESS_ERROR_DEFAULT'),'access_denied'));

					return [];
				}

				return [];
			}

			// special case for mobile
			return [];
		}
	}

	public function addAction(array $fields): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$taskId = $provider->add($fields);

			return $this->prepareActionResult($taskId > 0, $taskId);
		}
		catch (\Exception $exception)
		{
			if ($errors = unserialize($exception->getMessage(), ['allowed_classes' => false]))
			{
				$error = $errors[0];
				$this->addError(new Error($error['text'], $error['id']));
			}
			else
			{
				$this->addError(Error::createFromThrowable($exception));
			}

			return null;
		}
	}

	public function updateAction(int $taskId, array $fields, ?string $withStageData): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$updateResult = $provider->update($taskId, $fields);

			return $this->prepareUpdateActionResult($updateResult, $taskId, $withStageData === 'Y');
		}
		catch (\Exception $exception)
		{
			if ($errors = unserialize($exception->getMessage(), ['allowed_classes' => false]))
			{
				$error = $errors[0];
				$this->addError(new Error($error['text'], $error['id']));
			}
			else
			{
				$this->addError(new Error($exception->getMessage()));
			}

			return null;
		}
	}

	public function attachUploadedFilesAction(int $taskId, string $fileId): ?DiskFileDto
	{
		try
		{
			$userId = $this->getCurrentUser()?->getId();
			return (new TaskProvider($userId))->attachUploadedFiles($taskId, $fileId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function removeAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$removeResult = $provider->remove($taskId);

			return $this->prepareActionResult($removeResult);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function updateDeadlineAction(int $taskId, ?string $deadline = null, ?string $reason = null): ?array
	{
		try
		{
			$userId = $this->getCurrentUser()?->getId();

			if (!TaskAccessController::can($userId, ActionDictionary::ACTION_TASK_DEADLINE, $taskId))
			{
				$this->addError(new Error(Loc::getMessage('M_TASK_ACCESS_ERROR_DEFAULT'), 'access_denied'));

				return null;
			}

			$deadlineTs = $deadline ? (new \DateTime($deadline))->getTimestamp() : 0;

			$result = (new UpdateDeadlineCommand(
				taskId: $taskId,
				deadlineTs: $deadlineTs,
				updateConfig: new UpdateConfig($userId),
			    reason: $reason,
			))->run();

			return $this->prepareActionResult($result->isSuccess(), $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function attachFilesAction(int $taskId, array $ids): ?array
	{
		if (empty($ids) || !$taskId)
		{
			return null;
		}

		try
		{
			$result = $this->taskProvider()->attachFiles($taskId, $ids);

			return $this->handleResultOrNull($result, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function detachFilesAction(int $taskId, array $ids): ?array
	{
		if (empty($ids) || !$taskId)
		{
			return null;
		}

		try
		{
			$result = $this->taskProvider()->detachFiles($taskId, $ids);

			return $this->handleResultOrNull($result, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function followAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$followResult = $provider->follow($taskId);

			return $this->prepareActionResult($followResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function unfollowAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$unfollowResult = $provider->unfollow($taskId);

			return $this->prepareActionResult($unfollowResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function startTimerAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$startTimerResult = $provider->startTimer($taskId);

			return $this->prepareActionResult($startTimerResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function pauseTimerAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$pauseTimerResult = $provider->pauseTimer($taskId);

			return $this->prepareActionResult($pauseTimerResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function startAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$startResult = $provider->start($taskId);

			return $this->prepareActionResult($startResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function addAuditorsAction(int $taskId, array $auditorIds): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$addResult = $provider->addAuditors($taskId, $auditorIds);

			return $this->prepareActionResult($addResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function deleteAuditorsAction(int $taskId, array $auditorIds): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$deleteResult = $provider->deleteAuditors($taskId, $auditorIds);

			return $this->prepareActionResult($deleteResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function takeAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$takeResult = $provider->take($taskId);

			return $this->prepareActionResult($takeResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function pauseAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$pauseResult = $provider->pause($taskId);

			return $this->prepareActionResult($pauseResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function completeAction(
		int $taskId,
		TaskCompletionService $taskCompletionService,
		bool $completeWithChecklist = false,
	): ?array
	{
		try
		{
			if ($completeWithChecklist)
			{
				$config = new UpdateConfig(
					userId: $this->getCurrentUser()?->getId(),
					useConsistency: true,
				);
				$completeResult = $taskCompletionService->complete($taskId, $config, withCheckList: true);
				if (!$completeResult->isSuccess())
				{
					$this->addErrors($completeResult->getErrors());

					return null;
				}

				return $this->prepareCompleteActionResult(true, $taskId);
			}

			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$completeResult = $provider->complete($taskId);

			return $this->prepareCompleteActionResult($completeResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function renewAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$renewResult = $provider->renew($taskId);

			return $this->prepareRenewActionResult($renewResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function deferAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$deferResult = $provider->defer($taskId);

			return $this->prepareActionResult($deferResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function delegateAction(int $taskId, int $userId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$deferResult = $provider->delegate($taskId, $userId);

			return $this->prepareActionResult($deferResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function approveAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$approveResult = $provider->approve($taskId);

			return $this->prepareActionResult($approveResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function disapproveAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$disapproveResult = $provider->disapprove($taskId);

			return $this->prepareActionResult($disapproveResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function pingAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$pingResult = $provider->ping($taskId);

			return $this->prepareActionResult($pingResult);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function pinAction(int $taskId, ?int $projectId = null): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$pinResult = $provider->pin($taskId, $projectId);

			return $this->prepareActionResult($pinResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function unpinAction(int $taskId, ?int $projectId = null): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$unpinResult = $provider->unpin($taskId, $projectId);

			return $this->prepareActionResult($unpinResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function muteAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$muteResult = $provider->mute($taskId);

			return $this->prepareActionResult($muteResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function unmuteAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$unmuteResult = $provider->unmute($taskId);

			return $this->prepareActionResult($unmuteResult, $taskId);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	public function readAction(int $taskId): ?array
	{
		try
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$readResult = $provider->read($taskId);

			return $this->prepareActionResult($readResult);
		}
		catch (\Exception $exception)
		{
			$this->addError(Error::createFromThrowable($exception));

			return null;
		}
	}

	private function prepareActionResult(bool $isSuccess, int $taskId = null): array
	{
		$result = ['isSuccess' => $isSuccess];

		if ($taskId)
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$result['task'] = $provider->getTask($taskId);
		}

		return $result;
	}

	private function prepareCompleteActionResult(bool $isSuccess, int $taskId = null): array
	{
		$result = ['isSuccess' => $isSuccess];

		if ($taskId)
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$task = $provider->getTask($taskId);
			$result['task'] = $provider->getTask($taskId);

			$parentId = $task->parentId ?? 0;
			if ($parentId > 0)
			{
				$parentTask = $provider->getTask($parentId);
				$result['parentTask'] = $parentTask;

				if (
					$task->status === Status::COMPLETED
					&& $parentTask->status !== Status::COMPLETED
					&& (
						(
							$parentTask->isResultRequired
							&& (
								$parentTask->isOpenResultExists
								|| $parentTask->creator === $this->getCurrentUser()?->getId()
							)
						)
						|| !$parentTask->isResultRequired
					)
				)
				{
					$groupId = $task->groupId ?? 0;
					$result['areAllSubtasksCompleted'] = $provider->areAllScrumSubtasksCompleted($parentId, $groupId);
				}
			}
		}

		return $result;
	}

	private function prepareRenewActionResult(bool $isSuccess, int $taskId = null): array
	{
		$result = ['isSuccess' => $isSuccess];

		if ($taskId)
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$task = $provider->getTask($taskId);
			$result['task'] = $provider->getTask($taskId);

			$parentId = $task->parentId ?? 0;
			if ($parentId > 0)
			{
				$parentTask = $provider->getTask($parentId);
				$result['parentTask'] = $parentTask;

				if ($parentTask->status === Status::COMPLETED)
				{
					$groupId = $task->groupId ?? 0;
					$result['allSubtasksWereCompleted'] = $provider->areAllScrumSubtasksCompleted($parentId, $groupId, $taskId);
					$result['parentTask'] = $parentTask;
				}
			}
		}

		return $result;
	}

	private function prepareUpdateActionResult(bool $isSuccess, int $taskId = null, bool $withStageData = false): array
	{
		$result = ['isSuccess' => $isSuccess];

		if ($taskId)
		{
			$provider = new TaskProvider($this->getCurrentUser()?->getId());
			$result['task'] = $provider->getTask($taskId);

			$projectId = !empty($result['task']->groupId) ? (int)$result['task']->groupId : 0;
			if ($projectId !== 0 && $withStageData)
			{
				// same as the card read: the client drops the stage counters, so they are not asked for
				$stagesProvider = new StageProvider($this->getCurrentUser()?->getId());
				$result['stageId'] = $stagesProvider->getProjectTaskStageId($taskId, $projectId);
				$result['kanban'] = $stagesProvider
					->getProjectStages($projectId, $taskId, withCounters: false)
					->getData()
				;
			}
		}

		return $result;
	}

	private function subscribeUserToViewPush($taskId): void
	{
		if (Loader::includeModule('pull'))
		{
			$tag = "CONTENTVIEWTASK-$taskId";
			\CPullWatch::Add($this->getCurrentUser()?->getId(), $tag);
		}
	}

	public function updateUserPlannerTaskStageAction(
		int $id,
		int $stageId,
	): bool
	{
		return (new TasksMoveStageProvider(
			$this->getCurrentUser()?->getId(),
		))->updateUserPlannerTaskStage($id, $stageId);
	}

	public function updateProjectPlannerTaskStageAction(
		int $projectId,
		int $id,
		int $stageId,
	): bool
	{
		return (new TasksMoveStageProvider(
			$this->getCurrentUser()?->getId(),
		))->updateProjectPlannerTaskStage($id, $stageId, $projectId);
	}

	public function updateUserDeadlineTaskStageAction(
		int $id,
		int $stageId,
	): bool
	{
		return (new TasksMoveStageProvider(
			$this->getCurrentUser()?->getId(),
		))->updateUserDeadlineTaskStage($id, $stageId);
	}

	public function updateProjectDeadlineTaskStageAction(
		int $projectId,
		int $id,
		int $stageId,
	): bool
	{
		return (new TasksMoveStageProvider(
			$this->getCurrentUser()?->getId(),
		))->updateProjectDeadlineTaskStage($id, $stageId, $projectId);
	}

	public function updateProjectKanbanTaskStageAction(
		int $projectId,
		int $id,
		int $stageId,
	): bool
	{
		return (new TasksMoveStageProvider(
			$this->getCurrentUser()?->getId(),
		))->updateProjectKanbanTaskStage($id, $stageId, $projectId);
	}

	public function updateParentIdToTaskIdsAction(
		int $parentId,
		array $newSubTasks = [],
		array $deletedSubTasks = [],
	): array
	{
		return (new TaskProvider($this->getCurrentUser()?->getId()
		))->updateParentIdToTaskIds($parentId, $newSubTasks, $deletedSubTasks);
	}

	public function updateRelatedTasksAction(
		int $taskId,
		array $newRelatedTasks = [],
		array $deletedRelatedTasks = [],
	): array
	{
		return (new TaskProvider($this->getCurrentUser()?->getId()
		))->updateRelatedTasks($taskId, $newRelatedTasks, $deletedRelatedTasks);
	}

	private function handleResultOrNull(?\Bitrix\Tasks\V2\Internal\Result\Result $result, int $taskId): ?array
	{
		if ($result === null)
		{
			return null;
		}

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->prepareActionResult(true, $taskId);
	}

	private function taskProvider(): TaskProvider
	{
		return new TaskProvider($this->getCurrentUser()?->getId());
	}
}
