<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Prepare\Add;

use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Repository\CheckListEntityRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\CheckListRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\CheckListTaskLinkRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkFeature;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Config\AddConfig;

/**
 * The creation that an item cannot give birth to is refused here, before anything is written: a task born
 * without its link is a task the client never asked for.
 *
 * Of the four refusals only the taken item is also held by the storage, through the uniqueness of ITEM_ID;
 * a disabled feature, a vanished item and a root have no keeper but this one — the link table carries no
 * foreign keys at all. The legacy door creates outside a transaction, so there the guard is the only way
 * back.
 *
 * Fields of the request the guard does not touch: what the item gives a new task is composed by the draft
 * the form opens on, and defaults of the fields belong to the prepare pipeline.
 *
 * The item is read from the server and not from the request: the source task of the link is resolved by the
 * item itself, so a client naming someone else's task cannot make the link lead there.
 */
class CheckListLinkGuard
{
	/**
	 * @return array{0: Entity\Task, 1: ?CheckListLinkContext}
	 *
	 * @throws CheckListLinkRefusedException
	 */
	public function __invoke(Entity\Task $task, AddConfig $config): array
	{
		$itemId = (int)($task->checkListLink?->itemId ?? 0);
		if ($itemId <= 0)
		{
			return [$task, null];
		}

		if (!TaskLinkFeature::isOn())
		{
			throw CheckListLinkRefusedException::featureDisabled();
		}

		if ((int)$task->getId() > 0)
		{
			throw CheckListLinkRefusedException::existingTask();
		}

		$sourceTaskId = $this->findSourceTaskId($itemId);
		$checkList = $sourceTaskId > 0
			? $this->checkListRepository()->getByEntity($sourceTaskId, Entity\CheckList\Type::Task)
			: null
		;

		/** @var Entity\CheckList\CheckListItem|null $item */
		$item = $checkList?->findOneById($itemId);
		if ($item === null)
		{
			throw CheckListLinkRefusedException::itemNotFound();
		}

		if ($this->isRoot($item))
		{
			throw CheckListLinkRefusedException::rootItem();
		}

		if ($this->linkRepository()->getByItemIds([$itemId])->getFirstEntity() !== null)
		{
			throw CheckListLinkRefusedException::itemAlreadyLinked();
		}

		$root = $this->findRoot($checkList, $item);

		$context = new CheckListLinkContext(
			link: new Entity\CheckList\TaskLink(
				itemId: $itemId,
				sourceTaskId: $sourceTaskId,
				createdBy: $config->getUserId(),
			),
			checkListRootId: (int)$root->getId(),
			itemTitle: (string)$item->title,
		);

		return [$this->markOrigin($task), $context];
	}

	/**
	 * Where a task came from is the answer of the server and never of the client.
	 */
	private function markOrigin(Entity\Task $task): Entity\Task
	{
		return $task->cloneWith([
			'source' => new Entity\Task\Source(type: Entity\Task\SourceType::CheckListItem),
		]);
	}

	private function findSourceTaskId(int $itemId): int
	{
		try
		{
			return $this->checkListEntityRepository()->getIdByCheckListId($itemId, Entity\CheckList\Type::Task);
		}
		catch (CheckListNotFoundException)
		{
			return 0;
		}
	}

	/**
	 * The root of the tree is the checklist itself: the chat message about the link calls the source by its name.
	 */
	private function findRoot(
		?Entity\CheckList $checkList,
		Entity\CheckList\CheckListItem $item,
	): Entity\CheckList\CheckListItem
	{
		$current = $item;

		while ($checkList !== null && !$this->isRoot($current))
		{
			/** @var Entity\CheckList\CheckListItem|null $parent */
			$parent = $checkList->findOneById((int)$current->parentId);
			if ($parent === null)
			{
				break;
			}

			$current = $parent;
		}

		return $current;
	}

	private function isRoot(Entity\CheckList\CheckListItem $item): bool
	{
		return (int)$item->parentId === 0;
	}

	private function checkListRepository(): CheckListRepositoryInterface
	{
		return Container::getInstance()->get(CheckListRepositoryInterface::class);
	}

	private function checkListEntityRepository(): CheckListEntityRepositoryInterface
	{
		return Container::getInstance()->get(CheckListEntityRepositoryInterface::class);
	}

	private function linkRepository(): CheckListTaskLinkRepositoryInterface
	{
		return Container::getInstance()->getCheckListTaskLinkRepository();
	}
}
