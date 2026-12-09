<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Controller\CheckList;

use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Tasks\V2\Infrastructure\Controller\BaseController;
use Bitrix\Tasks\V2\Internal\Access\CheckList\Permission;
use Bitrix\Tasks\V2\Internal\Access\Task;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Public\Command\CheckList\TaskLink\CreateTaskFromItemCommand;
use Bitrix\Tasks\V2\Public\Command\CheckList\TaskLink\UnlinkCommand;
use Bitrix\Tasks\V2\Public\Provider\CheckList\ItemLinkProvider;
use Bitrix\Tasks\V2\Public\Provider\CheckList\ItemTaskDescriptionProvider;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;
use Bitrix\Tasks\V2\Public\Provider\Params\CheckList\ItemLinkParams;
use Bitrix\Tasks\V2\Public\Provider\Params\CheckList\ItemTaskDescriptionParams;
use Bitrix\Tasks\V2\Public\Provider\Params\TaskParams;
use Bitrix\Tasks\V2\Public\Provider\TaskProvider;

/**
 * Transport of the "checklist item -> derived task" link.
 *
 * Every action that writes answers with the state of the checklist the server has ended up in, so that a client
 * which lost a race redraws the server outcome instead of its own optimistic guess. That state comes from the read
 * model, which decides on its own whether the asking user may have it. The permission attributes are the gate of
 * the transport only: every operation is checked again by the link service, which owns the refusals themselves.
 */
class Link extends BaseController
{
	/**
	 * The links of the items of a task as the asking user sees them, and nothing else: the tree of the checklist is
	 * not given here in any form, so that a client which learned that the links of a task have changed has a cheap
	 * way to reread just them.
	 *
	 * The list of items is optional and only normalized here — which items the answer is made of, and how much of
	 * the task behind a link the user may learn, is decided by the read model of the link alone.
	 *
	 * The actions come along with the links because they follow them: an item whose link has just left is offered
	 * the taking of a new task, and the client has no way of working that out for itself. So the links name the
	 * items that have one, and the actions name every item asked about.
	 *
	 * @param int[]|null $itemIds
	 *
	 * @ajaxAction tasks.v2.CheckList.Link.list
	 */
	#[CloseSession]
	public function listAction(
		#[Task\Permission\Read]
		Entity\Task $task,
		ItemLinkProvider $itemLinkProvider,
		?array $itemIds = null,
	): array
	{
		$view = $itemLinkProvider->getView(new ItemLinkParams(
			taskId: (int)$task->getId(),
			userId: $this->userId,
			itemIds: array_map('intval', $itemIds ?? []),
		));

		$links = [];
		foreach ($view->links as $itemId => $link)
		{
			$links[] = ['itemId' => $itemId] + $link->toArray();
		}

		$actions = [];
		foreach ($view->actions as $itemId => $itemActions)
		{
			$actions[] = ['itemId' => $itemId] + $itemActions->toArray();
		}

		return ['links' => $links, 'actions' => $actions];
	}

	/**
	 * The description the task born from this item would carry, the quote of the origin among it, so that the form
	 * of creation opens on the very text the server would compose. Nothing is written here: no task, no link, no
	 * mark on the item, no word in the chat. An item that has no description to give is answered with an empty one,
	 * and the form opens all the same.
	 *
	 * @ajaxAction tasks.v2.CheckList.Link.getTaskDraft
	 */
	public function getTaskDraftAction(
		#[Permission\CreateTaskFromItem]
		Entity\CheckList\CheckListItem $item,
		ItemTaskDescriptionProvider $itemTaskDescriptionProvider,
	): array
	{
		return [
			'description' => (string)$itemTaskDescriptionProvider->get(new ItemTaskDescriptionParams(
				itemId: (int)$item->getId(),
				userId: $this->userId,
			)),
		];
	}

	/**
	 * @ajaxAction tasks.v2.CheckList.Link.createTask
	 */
	public function createTaskAction(
		#[Permission\CreateTaskFromItem]
		Entity\CheckList\CheckListItem $item,
		CheckListProvider $checkListProvider,
		TaskProvider $taskProvider,
		?Entity\Task $task = null,
	): ?array
	{
		$itemId = (int)$item->getId();

		$result = (new CreateTaskFromItemCommand(
			itemId: $itemId,
			createdBy: $this->userId,
			task: $task,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$createdTaskId = (int)($result->getData()['id'] ?? 0);

		return [
			'taskId' => $createdTaskId,
			// the client keeps the created task itself, and the draft it has sent knows nothing of the fields the
			// server owns — the chat of the task among them
			'task' => $taskProvider->get(new TaskParams(taskId: $createdTaskId, userId: $this->userId)),
			'checkList' => $checkListProvider->getByTaskItem($itemId, $this->userId),
		];
	}

	/**
	 * @ajaxAction tasks.v2.CheckList.Link.unlink
	 */
	public function unlinkAction(
		#[Permission\ItemLinkEdit]
		Entity\CheckList\CheckListItem $item,
		CheckListProvider $checkListProvider,
	): array
	{
		$itemId = (int)$item->getId();

		$result = (new UnlinkCommand(itemId: $itemId, userId: $this->userId))->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
		}

		return ['checkList' => $checkListProvider->getByTaskItem($itemId, $this->userId)];
	}
}
