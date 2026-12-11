<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Controller;

use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Error;
use Bitrix\Tasks\Access\AccessCacheLoader;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\V2\Infrastructure\Controller\Response\CheckList\SaveCheckListResponse;
use Bitrix\Tasks\V2\Public\Command\CheckList\CollapseCheckListCommand;
use Bitrix\Tasks\V2\Public\Command\CheckList\CompleteCheckListItemsCommand;
use Bitrix\Tasks\V2\Public\Command\CheckList\ExpandCheckListCommand;
use Bitrix\Tasks\V2\Public\Command\CheckList\RenewCheckListItemsCommand;
use Bitrix\Tasks\V2\Public\Command\CheckList\SaveCheckListCommand;
use Bitrix\Tasks\V2\Public\Command\CheckList\SetAutonumberingCommand;
use Bitrix\Tasks\V2\Public\Command\CheckList\SetHideCompletedCommand;
use Bitrix\Tasks\V2\Internal\Access\CheckList\Permission;
use Bitrix\Tasks\V2\Internal\Access\CheckList\Validation;
use Bitrix\Tasks\V2\Internal\Access\Task;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListRevisionService;
use Bitrix\Tasks\V2\Internal\Service\Task\Completion\CheckListCompletionSnapshotService;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;

class CheckList extends BaseController
{
	private const BATCH_LIMIT = 50;

	/**
	 * @ajaxAction tasks.V2.CheckList.setAutonumbering
	 */
	#[CloseSession]
	public function setAutonumberingAction(
		#[Permission\Add]
		Entity\Task $task,
	): ?bool
	{
		if ($task->checklistAutonumbering === null)
		{
			$this->addError(new Error('Checklist autonumbering value is required', 'INVALID_ARGUMENT'));

			return null;
		}

		$commandResult = (new SetAutonumberingCommand(
			taskId: $task->id,
			userId: $this->userId,
			enabled: $task->checklistAutonumbering,
			useConsistency: true,
		))->run();

		if (!$commandResult->isSuccess())
		{
			$this->addErrors($commandResult->getErrors());

			return null;
		}

		return true;
	}

	/**
	 * @ajaxAction tasks.V2.CheckList.get
	 */
	#[CloseSession]
	public function getAction(
		#[Task\Permission\Read]
		Entity\Task $task,
		CheckListProvider $checkListProvider,
		CheckListRevisionService $checkListRevisionService,
	): ?array
	{
		$attemptsLeft = 3;

		do
		{
			$revision = $checkListRevisionService->getRevision($task->getId(), Entity\CheckList\Type::Task);

			$checkList = $checkListProvider->getByEntity(
				$task->getId(),
				$this->userId,
				Entity\CheckList\Type::Task,
			);

			$revisionAfter = $checkListRevisionService->getRevision($task->getId(), Entity\CheckList\Type::Task);
		}
		while ($revision !== $revisionAfter && --$attemptsLeft > 0);

		return [
			'status' => 'success',
			'revision' => $revision,
			'checklist' => $checkList->toArray(),
		];
	}

	/**
	 * @ajaxAction tasks.V2.CheckList.getBatch
	 */
	#[CloseSession]
	public function getBatchAction(
		array $taskIds,
		CheckListCompletionSnapshotService $checkListCompletionSnapshotService,
	): array
	{
		$taskIds = array_slice(
			array_values(array_unique(array_filter(array_map('intval', $taskIds)))),
			0,
			self::BATCH_LIMIT,
		);
		if ($taskIds === [])
		{
			return [
				'status' => 'success',
				'checklists' => [],
			];
		}

		(new AccessCacheLoader())->preloadForReadAccess($this->userId, $taskIds);
		$readableTaskIds = array_values(array_filter(
			$taskIds,
			fn(int $taskId): bool => TaskAccessController::can(
				userId: $this->userId,
				action: ActionDictionary::ACTION_TASK_READ,
				itemId: $taskId,
			),
		));
		$checklists = array_fill_keys($readableTaskIds, []);
		if ($readableTaskIds === [])
		{
			return [
				'status' => 'success',
				'checklists' => $checklists,
			];
		}

		foreach ($checkListCompletionSnapshotService->getItemsByTaskIds($readableTaskIds) as $item)
		{
			$taskId = (int)$item['TASK_ID'];
			if (!isset($checklists[$taskId]))
			{
				continue;
			}

			$checklists[$taskId][] = [
				'id' => (int)$item['ID'],
				'parentId' => (int)$item['PARENT_ID'],
				'title' => (string)$item['TITLE'],
				'isComplete' => in_array($item['IS_COMPLETE'], ['Y', true], true),
				'sortIndex' => (int)$item['SORT_INDEX'],
			];
		}

		return [
			'status' => 'success',
			'checklists' => $checklists,
		];
	}

	/**
	 * @ajaxAction tasks.V2.CheckList.save
	 */
	public function saveAction(
		#[Validation\SaveInput]
		#[Permission\Save]
		Entity\Task $task,
		CheckListProvider $checkListProvider,
		bool $skipNotification = false,
		?string $baseRevision = null,
	): ?array
	{
		$result = (new SaveCheckListCommand(
			task: $task,
			updatedBy: $this->userId,
			useConsistency: true,
			skipNotification: $skipNotification,
			baseRevision: $baseRevision,
			strictV2: true,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return (new SaveCheckListResponse(
			result: $result,
			taskId: (int)$task->getId(),
			userId: $this->userId,
			checkListProvider: $checkListProvider,
		))->toArray();
	}

	/**
	 * @ajaxAction tasks.V2.CheckList.complete
	 */
	public function completeAction(
		#[Permission\Toggle]
		Entity\Task $task,
	): ?array
	{
		$result = (new CompleteCheckListItemsCommand(
			ids: array_column($task->checklist, 'id'),
			userId: $this->userId,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [
			'status' => 'success',
		];
	}

	/**
	 * @ajaxAction tasks.V2.CheckList.renew
	 */
	public function renewAction(
		#[Permission\Toggle]
		Entity\Task $task,
	): ?array
	{
		$result = (new RenewCheckListItemsCommand(
			ids: array_column($task->checklist, 'id'),
			userId: $this->userId,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [
			'status' => 'success',
		];
	}

	/**
	 * @ajaxAction tasks.V2.CheckList.collapse
	 */
	public function collapseAction(int $taskId, int $checkListId): bool
	{
		if (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_READ, $taskId))
		{
			$this->addErrors([new Error('Access denied')]);

			return false;
		}

		$result = (new CollapseCheckListCommand(
			checkListId: $checkListId,
			userId: $this->userId,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return false;
		}

		return true;
	}

	/**
	 * @ajaxAction tasks.V2.CheckList.expand
	 */
	public function expandAction(int $taskId, int $checkListId): bool
	{
		if (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_READ, $taskId))
		{
			$this->addErrors([new Error('Access denied')]);

			return false;
		}

		$result = (new ExpandCheckListCommand(
			checkListId: $checkListId,
			userId: $this->userId,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return false;
		}

		return true;
	}

	/**
	 * @ajaxAction tasks.V2.CheckList.setHideCompleted
	 */
	#[CloseSession]
	public function setHideCompletedAction(bool $hide): bool
	{
		$result = (new SetHideCompletedCommand(
			hide: $hide,
			userId: $this->userId,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return false;
		}

		return true;
	}
}
