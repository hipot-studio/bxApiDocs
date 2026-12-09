<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider;

use Bitrix\Tasks\CheckList\CheckListFacade;
use Bitrix\Tasks\CheckList\Node\Nodes;
use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\CheckList\Template\TemplateCheckListFacade;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListMergeException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Repository\CheckListEntityRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\CheckListUserOptionRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\CheckListMapper;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTreeService;
use Bitrix\Tasks\V2\Public\Provider\CheckList\ItemLinkProvider;
use Bitrix\Tasks\V2\Public\Provider\Params\CheckList\ItemLinkParams;

class CheckListProvider
{
	public function __construct(
		private readonly CheckListMapper $checkListMapper,
		private readonly CheckListTreeService $treeService,
		private readonly CheckListUserOptionRepositoryInterface $checkListUserOptionRepository,
		private readonly ItemLinkProvider $itemLinkProvider,
		private readonly CheckListEntityRepositoryInterface $checkListEntityRepository,
		private readonly TaskRightService $taskRightService,
	)
	{
	}

	/**
	 * @param array<int, string> $nodeIdByServerId
	 */
	public function getByEntity(
		int $entityId,
		int $userId,
		Entity\CheckList\Type $type,
		array $nodeIdByServerId = [],
	): Entity\CheckList
	{
		$dataClass = $this->resolveDataClass($type);

		$items = $dataClass::getByEntityId($entityId);

		$items = $dataClass::fillActionsForItems($entityId, $userId, $items);

		$items = $this->fillVisibilityStateForItems($userId, $items);

		$items = $this->fillLinks($entityId, $userId, $type, $items);

		if (!empty($nodeIdByServerId))
		{
			$items = $this->injectNodeIds($items, $nodeIdByServerId);
		}

		$items = $this->treeService->buildTree($items);

		return $this->checkListMapper->mapToEntity($items);
	}

	/**
	 * The checklist of the task an item belongs to, as the asking user may see it. The state of a checklist is the
	 * state of its task, so a caller who may not read that task is answered with nothing at all.
	 *
	 * Only tasks: an item gets a derived task of its own, and templates know no such link.
	 */
	public function getByTaskItem(int $itemId, int $userId, bool $checkAccess = true): ?Entity\CheckList
	{
		$taskId = $this->resolveTaskIdByItem($itemId);
		if ($taskId <= 0)
		{
			return null;
		}

		if ($checkAccess && !$this->taskRightService->canView($userId, $taskId))
		{
			return null;
		}

		return $this->getByEntity($taskId, $userId, Entity\CheckList\Type::Task);
	}

	public function getByEntityWithoutUserState(int $entityId, Entity\CheckList\Type $type): Entity\CheckList
	{
		$dataClass = $this->resolveDataClass($type);

		$items = $dataClass::getByEntityId($entityId);

		$items = $this->treeService->buildTree($items);

		return $this->checkListMapper->mapToEntity($items);
	}

	public function merge(int $entityId, int $userId, array $checkLists, Entity\CheckList\Type $type): ?Nodes
	{
		$dataClass = $this->resolveDataClass($type);

		$result = $dataClass::merge($entityId, $userId, $checkLists);
		if (!$result->isSuccess())
		{
			throw new CheckListMergeException($result->getErrors());
		}

		$traversedItems = $result->getData()['TRAVERSED_ITEMS'] ?? [];

		return Nodes::createFromArray($traversedItems);
	}

	private function resolveTaskIdByItem(int $itemId): int
	{
		if ($itemId <= 0)
		{
			return 0;
		}

		try
		{
			return $this->checkListEntityRepository->getIdByCheckListId($itemId, Entity\CheckList\Type::Task);
		}
		catch (CheckListNotFoundException)
		{
			return 0;
		}
	}

	/**
	 * @return class-string<CheckListFacade>
	 */
	private function resolveDataClass(Entity\CheckList\Type $type): string
	{
		// todo: provider
		return match ($type)
		{
			Entity\CheckList\Type::Task => TaskCheckListFacade::class,
			Entity\CheckList\Type::Template => TemplateCheckListFacade::class,
		};
	}

	/**
	 * @param array<int, string> $nodeIdByServerId
	 */
	private function injectNodeIds(array $items, array $nodeIdByServerId): array
	{
		return array_map(static function (array $item) use ($nodeIdByServerId): array
		{
			$serverId = (int)($item['ID'] ?? 0);
			if (isset($nodeIdByServerId[$serverId]))
			{
				$item['NODE_ID'] = $nodeIdByServerId[$serverId];
			}

			return $item;
		}, $items);
	}

	private function fillVisibilityStateForItems(int $currentUserId, array $items): array
	{
		if (empty($items))
		{
			return $items;
		}

		$itemIds = array_column($items, 'ID');
		$itemIds = array_map('intval', $itemIds);

		$options = $this->checkListUserOptionRepository->isSet(
			$currentUserId,
			$itemIds,
			[
				Entity\CheckList\Option::COLLAPSED,
				Entity\CheckList\Option::EXPANDED,
			],
		);

		return array_map(
			function($item) use ($options)
			{
				$itemId = (int)$item['ID'];

				$item['COLLAPSED'] = isset($options[$itemId][Entity\CheckList\Option::COLLAPSED]);
				$item['EXPANDED'] = isset($options[$itemId][Entity\CheckList\Option::EXPANDED]);

				return $item;
			},
			$items,
		);
	}

	/**
	 * Pours into the rows what an item tells about its derived task: the link itself and the three flags that
	 * follow it. Every flag is the resolver's word, the same one the reread of the links answers with, so a card
	 * and a reread never offer different actions over the same item.
	 *
	 * A checklist of a template carries no links, so nothing is asked about it at all.
	 */
	private function fillLinks(int $entityId, int $userId, Entity\CheckList\Type $type, array $items): array
	{
		if ($type !== Entity\CheckList\Type::Task || $items === [])
		{
			return $items;
		}

		$view = $this->itemLinkProvider->getView(
			new ItemLinkParams(
				taskId: $entityId,
				userId: $userId,
				itemIds: array_map('intval', array_keys($items)),
			),
			rootItemIds: $this->collectRootItemIds($items),
		);

		foreach ($items as $id => $item)
		{
			$itemId = (int)$id;
			$actions = $view->actions[$itemId] ?? null;

			$items[$id]['LINK'] = $view->links[$itemId] ?? null;

			$itemActions = $item['ACTION'] ?? [];
			$itemActions['CREATE_TASK'] = $actions?->createTask === true;
			$itemActions['UNLINK'] = $actions?->unlink === true;
			$itemActions['DELETE_TASK'] = $actions?->deleteTask === true;

			$items[$id]['ACTION'] = $itemActions;
		}

		return $items;
	}

	/**
	 * The root of a tree is the heading of the list and never gets a task of its own.
	 *
	 * @return int[]
	 */
	private function collectRootItemIds(array $items): array
	{
		$rootIds = [];
		foreach ($items as $id => $item)
		{
			if ((int)($item['PARENT_ID'] ?? 0) <= 0)
			{
				$rootIds[] = (int)$id;
			}
		}

		return $rootIds;
	}
}
