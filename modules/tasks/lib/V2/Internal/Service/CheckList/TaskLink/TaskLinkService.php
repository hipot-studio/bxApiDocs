<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

use Bitrix\Disk\Uf\FileUserType;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\V2\Internal\Access\Service\CheckListAccessService;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskAccessService;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\TaskLinkException;
use Bitrix\Tasks\V2\Internal\Repository\CheckListEntityRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\CheckListRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\CheckListTaskLinkRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\AddTaskService;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Text\PlainTextExtractor;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Config\AddConfig;

/**
 * Sole owner of the "checklist item -> derived task" link lifecycle.
 *
 * Expected domain refusals come back as errors in the Result: they are all decided before the first write.
 * A lost race on the item uniqueness escapes as TaskLinkException so that the transactional boundary around
 * the task and the link rolls both back.
 */
class TaskLinkService
{
	/** @var int[] items whose link the current operation has released */
	private array $releasedItemIds = [];

	public function __construct(
		private readonly CheckListTaskLinkRepositoryInterface $taskLinkRepository,
		private readonly CheckListEntityRepositoryInterface $checkListEntityRepository,
		private readonly CheckListRepositoryInterface $checkListRepository,
		private readonly CheckListAccessService $checkListAccessService,
		private readonly TaskAccessService $taskAccessService,
		private readonly TaskRepositoryInterface $taskRepository,
		private readonly AddTaskService $addTaskService,
		private readonly OriginQuoteBuilder $originQuoteBuilder,
		private readonly ItemLinkChangeBuffer $itemLinkChangeBuffer,
		private readonly LinkChatNotifier $chatNotifier,
		private readonly PlainTextExtractor $plainTextExtractor,
	)
	{
	}

	/**
	 * @param Entity\Task|null $draft Fields the initiator edited in the form; they win over the item prefill.
	 *
	 * @throws TaskLinkException
	 */
	public function createTaskFromItem(int $itemId, int $userId, ?Entity\Task $draft = null): Result
	{
		$result = new Result();

		if (!TaskLinkFeature::isOn())
		{
			return $result->addError($this->error('FEATURE_DISABLED', TaskLinkException::CODE_FEATURE_DISABLED));
		}

		[$checkList, $item, $sourceTaskId] = $this->readItem($itemId);
		if ($item === null)
		{
			return $result->addError($this->error('ITEM_NOT_FOUND', TaskLinkException::CODE_ITEM_NOT_FOUND));
		}

		$refusal = $this->refuseRootOrTakenItem($item);
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$root = $this->findRoot($checkList, $item);

		$task = $this->buildTask($item, $sourceTaskId, $userId, $draft, (string)$root->title);

		if (
			!$this->taskAccessService->canSave($userId, $task)
			|| !$this->checkListAccessService->canUpdate($userId, $itemId, ['ID' => $itemId])
		)
		{
			return $result->addError($this->error('ACCESS_DENIED', TaskLinkException::CODE_ACCESS_DENIED));
		}

		$createdTask = $this->addTaskService->add($task, new AddConfig($userId, useConsistency: false));

		$this->addLink($itemId, (int)$createdTask->getId(), $sourceTaskId, $userId);

		$this->itemLinkChangeBuffer->markChanged($sourceTaskId, $itemId);

		$result->setObject($createdTask);

		$this->chatNotifier->notifyTaskCreated(
			sourceTaskId: $sourceTaskId,
			itemId: $itemId,
			checkListId: (int)$root->getId(),
			itemTitle: (string)$item->title,
			createdTaskId: (int)$createdTask->getId(),
			userId: $userId,
		);

		return $result;
	}

	/**
	 * The task the item would give birth to, assembled and not written: the form of creation opens on it, and the
	 * quote of the origin inside its description is the very one the created task would carry.
	 */
	public function buildTaskDraft(int $itemId, int $userId): Result
	{
		$result = new Result();

		if (!TaskLinkFeature::isOn())
		{
			return $result->addError($this->error('FEATURE_DISABLED', TaskLinkException::CODE_FEATURE_DISABLED));
		}

		[$checkList, $item, $sourceTaskId] = $this->readItem($itemId);
		if ($item === null)
		{
			return $result->addError($this->error('ITEM_NOT_FOUND', TaskLinkException::CODE_ITEM_NOT_FOUND));
		}

		// the draft names the source task inside the quote, so it is no weaker than the creation it precedes
		if (!$this->checkListAccessService->canUpdate($userId, $itemId, ['ID' => $itemId]))
		{
			return $result->addError($this->error('ACCESS_DENIED', TaskLinkException::CODE_ACCESS_DENIED));
		}

		$refusal = $this->refuseRootOrTakenItem($item);
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$task = $this->buildTask(
			$item,
			$sourceTaskId,
			$userId,
			draft: null,
			checkListTitle: (string)$this->findRoot($checkList, $item)->title,
		);

		return $result->setObject($task);
	}

	/**
	 * Releases the link and leaves the derived task alone: from now on its status says nothing about the item.
	 * The right asked for is the one that removes an item of the same checklist.
	 *
	 * @throws TaskLinkException
	 */
	public function unlink(int $itemId, int $userId): Result
	{
		$result = new Result();

		$link = $this->taskLinkRepository->getByItemIds([$itemId])->getFirstEntity();
		if ($link === null)
		{
			return $result->addError($this->error('LINK_NOT_FOUND', TaskLinkException::CODE_LINK_NOT_FOUND));
		}

		if (!$this->canDetachLink($userId, $link))
		{
			return $result->addError($this->error('ACCESS_DENIED', TaskLinkException::CODE_ACCESS_DENIED));
		}

		$this->releaseByItemIds([$itemId]);

		return $result;
	}

	/**
	 * Server default of every deletion channel: the link goes, the derived task stays. The released items are
	 * accumulated so that the write channel can report the whole operation with a single message.
	 *
	 * No row of the link table is released anywhere else, so this is the one place the cards of the source tasks
	 * learn of a release from — the V2 channel, REST and the legacy screens alike.
	 *
	 * @param int[] $itemIds
	 *
	 * @throws TaskLinkException
	 */
	public function releaseByItemIds(array $itemIds): void
	{
		$itemIds = array_values(array_unique(array_map('intval', $itemIds)));
		if ($itemIds === [])
		{
			return;
		}

		$released = [];
		foreach ($this->taskLinkRepository->getByItemIds($itemIds) as $link)
		{
			/** @var Entity\CheckList\TaskLink $link */
			$released[] = (int)$link->itemId;

			// the rows are read here anyway, so no channel of release costs a read of its own per item
			$this->itemLinkChangeBuffer->markChanged((int)$link->sourceTaskId, (int)$link->itemId);
		}

		if ($released === [])
		{
			return;
		}

		$this->taskLinkRepository->deleteByItemIds($released);

		$this->releasedItemIds = array_values(array_unique([...$this->releasedItemIds, ...$released]));
	}

	/**
	 * @return int[]
	 */
	public function takeReleasedItemIds(): array
	{
		$released = $this->releasedItemIds;
		$this->releasedItemIds = [];

		return $released;
	}

	/**
	 * @throws TaskLinkException
	 */
	private function addLink(int $itemId, int $taskId, int $sourceTaskId, int $userId): void
	{
		try
		{
			$this->taskLinkRepository->add(new Entity\CheckList\TaskLink(
				itemId: $itemId,
				taskId: $taskId,
				sourceTaskId: $sourceTaskId,
				createdBy: $userId,
			));

			// the only way a row of the link table comes into being, and therefore the only place that may mark
			// the portal as one whose link table has to be read at all; a lost mark hides the links that exist
			TaskLinkFeature::markLinkCreated();
		}
		catch (TaskLinkException $e)
		{
			if (!$e->isItemAlreadyLinked())
			{
				throw $e;
			}

			throw new TaskLinkException(
				$this->message('ITEM_ALREADY_LINKED'),
				TaskLinkException::CODE_ITEM_ALREADY_LINKED,
				previous: $e,
			);
		}
	}

	/**
	 * The link belongs to the item, so it is released by whoever may edit the checklist that holds it.
	 */
	private function canDetachLink(int $userId, Entity\CheckList\TaskLink $link): bool
	{
		$sourceTaskId = (int)$link->sourceTaskId;

		return $sourceTaskId > 0
			&& $this->taskAccessService->can($userId, ActionDictionary::ACTION_CHECKLIST_EDIT, $sourceTaskId)
		;
	}

	/**
	 * @return array{0: ?Entity\CheckList, 1: ?Entity\CheckList\CheckListItem, 2: int}
	 */
	private function readItem(int $itemId): array
	{
		$sourceTaskId = $this->findSourceTaskId($itemId);
		$checkList = $sourceTaskId > 0
			? $this->checkListRepository->getByEntity($sourceTaskId, Entity\CheckList\Type::Task)
			: null
		;

		/** @var Entity\CheckList\CheckListItem|null $item */
		$item = $checkList?->findOneById($itemId);

		return [$checkList, $item, $sourceTaskId];
	}

	/**
	 * The two refusals an item can meet before anything else is decided: the checklist itself is not an item, and
	 * an item that already has a task cannot get a second one.
	 */
	private function refuseRootOrTakenItem(Entity\CheckList\CheckListItem $item): ?Error
	{
		if ($this->isRoot($item))
		{
			return $this->error('ROOT_ITEM', TaskLinkException::CODE_ROOT_ITEM);
		}

		$existingLink = $this->taskLinkRepository->getByItemIds([(int)$item->getId()])->getFirstEntity();

		return $existingLink === null
			? null
			: $this->error('ITEM_ALREADY_LINKED', TaskLinkException::CODE_ITEM_ALREADY_LINKED)
		;
	}

	private function findSourceTaskId(int $itemId): int
	{
		try
		{
			return $this->checkListEntityRepository->getIdByCheckListId($itemId, Entity\CheckList\Type::Task);
		}
		catch (CheckListNotFoundException)
		{
			return 0;
		}
	}

	private function buildTask(
		Entity\CheckList\CheckListItem $item,
		int $sourceTaskId,
		int $userId,
		?Entity\Task $draft,
		string $checkListTitle,
	): Entity\Task
	{
		$initiator = new Entity\User($userId);

		$sourceTask = $this->taskRepository->getById($sourceTaskId);

		$task = new Entity\Task(
			title: $this->plainItemTitle($item),
			description: $sourceTask === null
				? null
				: $this->originQuoteBuilder->build(
					sourceTask: $sourceTask,
					item: $item,
					checkListTitle: $checkListTitle,
					userId: $userId,
				),
			creator: $initiator,
			responsible: $initiator,
			fileIds: $this->mapFileIds($item),
			group: $sourceTask?->group,
			priority: $item->isImportant === true ? Entity\Priority::High : null,
			accomplices: $item->accomplices,
			auditors: $item->auditors,
			source: new Entity\Task\Source(type: Entity\Task\SourceType::CheckListItem),
		);

		return $draft === null ? $task : $task->cloneWith($this->filledProps($draft));
	}

	/**
	 * A title of a task carries no markup at all, so the item gives it the text it shows and not its BBCode.
	 */
	private function plainItemTitle(Entity\CheckList\CheckListItem $item): ?string
	{
		return $item->title === null ? null : $this->plainTextExtractor->extract($item->title);
	}

	/**
	 * Item attachments are disk object ids; the derived task gets its own attachments to the same files.
	 */
	private function mapFileIds(Entity\CheckList\CheckListItem $item): ?array
	{
		if ($item->attachments === null || $item->attachments->isEmpty() || !Loader::includeModule('disk'))
		{
			return null;
		}

		$fileIds = [];
		foreach ($item->attachments as $attachment)
		{
			if ($attachment->fileId !== null && $attachment->fileId !== '')
			{
				$fileIds[] = FileUserType::NEW_FILE_PREFIX . $attachment->fileId;
			}
		}

		return $fileIds === [] ? null : $fileIds;
	}

	/**
	 * The root of the tree is the checklist itself: it carries the name the system message and the origin quote
	 * both call the source by.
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

	/**
	 * The draft carries the fields of the form and nothing more: the origin is a server side fact, and the identity
	 * of the task is decided by the write itself — a draft that names an existing task would turn "create a task
	 * from this item" into an update of that one.
	 */
	private function filledProps(Entity\Task $draft): array
	{
		$props = array_filter($draft->toArray(), static fn (mixed $value): bool => $value !== null);
		unset($props['id'], $props['source']);

		return $props;
	}

	private function error(string $reason, int $code, array $customData = []): Error
	{
		return new Error($this->message($reason), $code, $customData);
	}

	private function message(string $reason): string
	{
		return (string)Loc::getMessage("TASKS_CHECKLIST_TASK_LINK_SERVICE_{$reason}");
	}
}
