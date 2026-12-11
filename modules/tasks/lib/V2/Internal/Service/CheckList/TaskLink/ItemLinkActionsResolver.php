<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskAccessService;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;

/**
 * Resolves creation by item permissions, unlinking by source task permissions and deletion by derived task rights.
 */
class ItemLinkActionsResolver
{
	public function __construct(
		private readonly TaskAccessService $taskAccessService,
		private readonly TaskRepositoryInterface $taskRepository,
	)
	{
	}

	/**
	 * @param int[] $itemIds items the answer is made of
	 * @param int[] $linkedItemIds those of them that carry a link
	 * @param int[] $rootItemIds those of them that are the checklist itself; a root is never linked, so a caller
	 *                           that only knows linked items has none to name
	 * @param array<int, bool> $canDeleteTaskByItemId itemId => may the task derived from this item be deleted; an
	 *                                                item the caller says nothing about may not
	 *
	 * @return array<int, Entity\CheckList\ItemLinkActions> itemId => actions
	 */
	public function resolve(
		int $sourceTaskId,
		int $userId,
		array $itemIds,
		array $linkedItemIds,
		array $rootItemIds = [],
		array $canDeleteTaskByItemId = [],
	): array
	{
		$itemIds = $this->normalize($itemIds);
		if ($itemIds === [])
		{
			return [];
		}

		$linked = array_flip($this->normalize($linkedItemIds));
		$roots = array_flip($this->normalize($rootItemIds));

		$canEdit = $this->canEditCheckList($sourceTaskId, $userId);
		$canCreate = $sourceTaskId > 0 && $this->canCreateTask($sourceTaskId, $userId);
		$accessModels = $canCreate ? TaskCheckListFacade::getAccessModelsByItemIds($itemIds) : [];

		$actions = [];
		foreach ($itemIds as $itemId)
		{
			$hasLink = isset($linked[$itemId]);
			$model = $accessModels[$itemId] ?? null;
			$canCreateFromItem = $canCreate
				&& !isset($roots[$itemId])
				&& $model !== null
				&& $model->getEntityId() === $sourceTaskId
				&& TaskAccessController::can(
					userId: $userId,
					action: ActionDictionary::ACTION_CHECKLIST_EDIT,
					itemId: $sourceTaskId,
					params: $model,
				)
			;

			$actions[$itemId] = new Entity\CheckList\ItemLinkActions(
				createTask: $canCreateFromItem,
				unlink: $canEdit && $hasLink,
				deleteTask: $hasLink && ($canDeleteTaskByItemId[$itemId] ?? false),
			);
		}

		return $actions;
	}

	/**
	 * Unlinking retains the permission on the source task without an item model.
	 */
	private function canEditCheckList(int $sourceTaskId, int $userId): bool
	{
		return $sourceTaskId > 0
			&& $this->taskAccessService->can($userId, ActionDictionary::ACTION_CHECKLIST_EDIT, $sourceTaskId)
		;
	}

	/**
	 * A derived task is born of the initiator into the project of the source task, and the right to create it
	 * does not depend on the item, so it is decided once for the whole answer.
	 *
	 * The rule of creation answers the same for every item of one checklist, which is why the draft asked here
	 * carries no item at all. Should that rule ever start to read the item itself, this answer has to be asked
	 * per item instead.
	 */
	private function canCreateTask(int $sourceTaskId, int $userId): bool
	{
		if (!TaskLinkFeature::isOn())
		{
			return false;
		}

		$initiator = new Entity\User($userId);

		return $this->taskAccessService->canCreate($userId, new Entity\Task(
			creator: $initiator,
			responsible: $initiator,
			group: $this->taskRepository->getById($sourceTaskId)?->group,
		));
	}

	/**
	 * @param int[] $ids
	 *
	 * @return int[]
	 */
	private function normalize(array $ids): array
	{
		return array_values(array_filter(
			array_unique(array_map('intval', $ids)),
			static fn (int $id): bool => $id > 0,
		));
	}
}
