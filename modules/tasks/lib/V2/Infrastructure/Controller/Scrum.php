<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Controller;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\Integration\SocialNetwork\Group;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Rest\Controllers\Scrum\Epic;
use Bitrix\Tasks\Scrum\Form\EntityForm;
use Bitrix\Tasks\Scrum\Form\ItemForm;
use Bitrix\Tasks\Scrum\Service\BacklogService;
use Bitrix\Tasks\Scrum\Service\EntityService;
use Bitrix\Tasks\Scrum\Service\ItemService;
use Bitrix\Tasks\Scrum\Service\PullService;
use Bitrix\Tasks\Scrum\Service\SprintService;
use Bitrix\Tasks\Scrum\Service\EpicService;
use Bitrix\Tasks\V2\Infrastructure\Controller\Response\Scrum\TaskInfoResponse;
use Bitrix\Tasks\V2\Internal\Access\Task\Permission;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\Scrum\TaskPlacementService;
use Bitrix\Tasks\V2\Public\Provider\Params\Scrum\ScrumPlacementParams;
use Bitrix\Tasks\V2\Public\Provider\Scrum\ScrumPlacementProvider;

class Scrum extends BaseController
{
	/**
	 * The prefix of the phrase of a refused move, completed by the code of the refusal. The code is
	 * part of the answer of both moving actions, the phrase next to it is what the user reads.
	 */
	private const PLACEMENT_ERROR_PHRASE_PREFIX = 'TASKS_V2_SCRUM_PLACEMENT_ERROR_';

	/**
	 * @ajaxAction tasks.V2.Scrum.getTaskInfo
	 */
	#[CloseSession]
	public function getTaskInfoAction(
		int $taskId,
		ScrumPlacementProvider $scrumPlacementProvider,
	): TaskInfoResponse
	{
		$item = $this->getItem($taskId);
		if (!$item)
		{
			return new TaskInfoResponse();
		}

		$epic = null;
		if ($item['epicId'] > 0)
		{
			$epic = $this->getEpic($item['epicId']);
		}

		$groupId = (int)($item['groupId'] ?? 0);
		$canCreateEpic = $groupId > 0 && (new EpicService($this->userId))->canCreateEpic($groupId);
		$canUpdateScrumFields = $groupId > 0
			&& Group::canReadGroupTasks($this->userId, $groupId)
			&& TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_EDIT, $taskId);

		// The placement is asked of its owner and never derived here. A task the question does not
		// apply to is answered with None, the value the card reads as "nowhere".
		//
		// This changes the answer for one state. A task whose scrum item outlived its project, so
		// that the item still stands in an entity while the project of the task itself is no longer
		// a scrum one, used to be given the value of that entity and is now given None. That is the
		// point of asking the owner: the question does not apply to such a task at all.
		$placement = $scrumPlacementProvider->get(ScrumPlacementParams::mapFromId($taskId))
			?? Entity\ScrumPlacement::None
		;

		$this->subscribeToSprintLifecycle($groupId);

		return new TaskInfoResponse(
			storyPoints: $item['storyPoints'],
			epic: $epic ? Entity\Epic::mapFromArray($epic) : null,
			canCreateEpic: $canCreateEpic,
			placement: $placement,
			hasActiveSprint: $this->hasActiveSprint($groupId),
			canUpdateScrumFields: $canUpdateScrumFields,
		);
	}

	/**
	 * @ajaxAction tasks.V2.Scrum.getEpicCreationRight
	 */
	#[CloseSession]
	public function getEpicCreationRightAction(int $groupId): bool
	{
		// A create-mode draft has no real taskId yet, so the create-epic footer cannot resolve its
		// right through getTaskInfo. The right does not depend on the task: it is the same gate used
		// by getTaskInfo above and by Scrum\Epic::createEpic, so it can be answered by groupId alone.
		return $groupId > 0 && (new EpicService($this->userId))->canCreateEpic($groupId);
	}

	/**
	 * @ajaxAction tasks.V2.Scrum.updateTask
	 */
	public function updateTaskAction(Entity\Task $task): void
	{
		$this->forward(
			new \Bitrix\Tasks\Rest\Controllers\Scrum\Task(),
			'update',
			[
				'id' => $task->id,
				'fields' => [
					'epicId' => $task->epicId,
					'storyPoints' => $task->storyPoints,
				],
			],
		);
	}

	/**
	 * @ajaxAction tasks.V2.Scrum.moveTaskToBacklog
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function moveTaskToBacklogAction(
		#[Permission\Read]
		Entity\Task $task,
		TaskPlacementService $taskPlacementService,
	): ?array
	{
		return $this->moveTask(
			$task->getId(),
			Entity\ScrumPlacement::Backlog,
			// The backlog is created lazily, on the first opening of the scrum board, so it may be absent.
			$this->getBacklog(...),
			TaskPlacementService::ERROR_BACKLOG_NOT_FOUND,
			$taskPlacementService->moveTaskToBacklog(...),
		);
	}

	/**
	 * @ajaxAction tasks.V2.Scrum.moveTaskToActiveSprint
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function moveTaskToActiveSprintAction(
		#[Permission\Read]
		Entity\Task $task,
		TaskPlacementService $taskPlacementService,
	): ?array
	{
		return $this->moveTask(
			$task->getId(),
			Entity\ScrumPlacement::ActiveSprint,
			$this->getActiveSprint(...),
			TaskPlacementService::ERROR_ACTIVE_SPRINT_NOT_FOUND,
			$taskPlacementService->moveTaskToActiveSprint(...),
		);
	}

	/**
	 * Neither the placement service nor the scrum services check any right, so both moving actions
	 * check the group right here, next to the read permission of the task argument.
	 */
	protected function canSortGroupTasks(int $groupId): bool
	{
		return Group::can($groupId, Group::ACTION_SORT_TASKS, $this->userId);
	}

	/**
	 * The scrum item of the task is what both moving actions are about, and it is read once here:
	 * the group of its entity carries the right to move, and the placement service checks the move
	 * on the same item.
	 */
	protected function getScrumItem(int $taskId): ItemForm
	{
		return (new ItemService())->getItemBySourceId($taskId);
	}

	protected function getScrumGroupId(ItemForm $item): int
	{
		if ($item->isEmpty())
		{
			return 0;
		}

		return (new EntityService($this->userId))->getEntityById($item->getEntityId())->getGroupId();
	}

	protected function getBacklog(int $groupId): EntityForm
	{
		return (new BacklogService())->getBacklogByGroupId($groupId);
	}

	protected function getActiveSprint(int $groupId): EntityForm
	{
		return (new SprintService($this->userId))->getActiveSprintByGroupId($groupId);
	}

	/**
	 * The body both moving actions share, in the order API-01 and API-02 fix: the scrum item of the
	 * task, read once here and handed over to the placement service; the project of its entity, which
	 * carries the right to sort tasks; then the target entity of the move. The two actions differ
	 * only in the arguments they bring.
	 *
	 * @param callable(int): EntityForm $getTargetEntity the entity of $placement, by group id
	 * @param string $targetNotFoundCode the code of the answer when that entity does not exist
	 * @param callable(int, ItemForm, EntityForm, int): Result $move the move of the placement service
	 */
	private function moveTask(
		int $taskId,
		Entity\ScrumPlacement $placement,
		callable $getTargetEntity,
		string $targetNotFoundCode,
		callable $move,
	): ?array
	{
		$item = $this->getScrumItem($taskId);
		$groupId = $this->getScrumGroupId($item);
		if ($groupId <= 0)
		{
			$this->addError(
				$this->buildPlacementError(TaskPlacementService::ERROR_TASK_NOT_IN_SCRUM)
			);

			return null;
		}

		if (!$this->canSortGroupTasks($groupId))
		{
			$this->addError($this->buildForbiddenError());

			return null;
		}

		$targetEntity = $getTargetEntity($groupId);
		if ($targetEntity->isEmpty())
		{
			$this->addError($this->buildPlacementError($targetNotFoundCode));

			return null;
		}

		$result = $move($taskId, $item, $targetEntity, $this->userId);
		if (!$result->isSuccess())
		{
			$this->addErrors($this->localizePlacementErrors($result->getErrors()));

			return null;
		}

		// The stage always comes from the server: none (0) for the backlog, the system initial stage
		// for a sprint. A second guess on the client would diverge from it.
		return [
			'placement' => $placement->value,
			'stageId' => (int)($result->getData()['stageId'] ?? 0),
		];
	}

	/**
	 * @param Error[] $errors
	 * @return Error[]
	 */
	private function localizePlacementErrors(array $errors): array
	{
		return array_map(
			fn (Error $error): Error => $this->buildPlacementError(
				(string)$error->getCode(),
				(string)$error->getMessage(),
			),
			$errors,
		);
	}

	/**
	 * A refusal of a move answers with its code and with a phrase of the portal next to it. The
	 * messages of the placement service and of the scrum services below it are internal diagnostics:
	 * the scrum services wrap an exception as it is, and the message of a database exception among
	 * them would put the names of tables and columns in front of an ordinary project member. So a
	 * code without a phrase of its own is logged and answered with the common phrase, the way the
	 * scrum board answers outside of its debug mode.
	 */
	private function buildPlacementError(string $code, string $internalMessage = ''): Error
	{
		$message = Loc::getMessage(self::PLACEMENT_ERROR_PHRASE_PREFIX . $code);
		if ($message === null)
		{
			if ($internalMessage !== '')
			{
				LogFacade::log('Scrum placement of a task refused: [' . $code . '] ' . $internalMessage);
			}

			$message = Loc::getMessage(self::PLACEMENT_ERROR_PHRASE_PREFIX . 'DEFAULT') ?? $code;
		}

		return new Error($message, $code);
	}

	/**
	 * Starting and completing a sprint changes the place of a task without touching the task, so no
	 * task push reports it and an open card would keep the frame of the previous sprint state until
	 * it is reopened. Those events travel on the CPullWatch tag of the group, which only the scrum
	 * board subscribes to (tasks.scrum component, subscribeUserToPull), so a card opened from a list
	 * or by a link receives nothing. The card subscribes for itself here, at the point where it asks
	 * for the place of the task.
	 *
	 * Gated by the right to read the tasks of the group, not by the right to read this task: the
	 * looser gate of the action would hand the sprint events of a closed project to an outside
	 * participant of a single task.
	 */
	private function subscribeToSprintLifecycle(int $groupId): void
	{
		if ($groupId <= 0 || !Loader::includeModule('pull'))
		{
			return;
		}

		if (!Group::canReadGroupTasks($this->userId, $groupId))
		{
			return;
		}

		$pullService = new PullService($groupId);
		$pullService->addSubscriber($this->userId);
		$pullService->subscribeToEntityActions();
	}

	private function hasActiveSprint(int $groupId): bool
	{
		if ($groupId <= 0)
		{
			return false;
		}

		return !$this->getActiveSprint($groupId)->isEmpty();
	}

	private function getItem(int $taskId): ?array
	{
		return $this->forward(
			new \Bitrix\Tasks\Rest\Controllers\Scrum\Task(),
			'get',
			[
				'id' => $taskId,
			],
		);
	}

	private function getEpic(int $id): ?array
	{
		$epic = (new EpicService())->getEpic($id);
		if (!$epic->getId())
		{
			return null;
		}

		$isRestricted = !Group::canReadGroupTasks($this->userId, $epic->getGroupId());
		$result = [
			'id' => $epic->getId(),
			'isRestricted' => $isRestricted,
		];

		if (!$isRestricted)
		{
			$result['name'] = $epic->getName();
			$result['color'] = $epic->getColor();
		}

		return $result;
	}
}
