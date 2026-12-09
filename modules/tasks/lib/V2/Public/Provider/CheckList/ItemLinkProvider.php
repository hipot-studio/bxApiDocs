<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider\CheckList;

use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\Access\Task\ActionDictionary;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Repository\CheckListTaskLinkRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\TaskReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\ItemLinkActionsResolver;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkFeature;
use Bitrix\Tasks\V2\Public\Provider\Params\CheckList\ItemLinkParams;
use Bitrix\Tasks\V2\Public\Service\Access\MembersDepartmentsPreloaderInterface;

/**
 * The one door to the read model of the link "checklist item to task": what an item tells about its derived task,
 * and how much of the task behind the link the asking user is allowed to learn. Whoever needs the link — the card,
 * the read handler of the links — comes here, so the right to read a derived task is decided in one place.
 *
 * Everything is read for the whole question at once — the links, the states of the derived tasks, the rights on
 * them in a single batch — because the cost of an answer must not grow with the number of items asked about.
 *
 * A live link always names its task: the identifier goes to everyone who sees the checklist, and the task itself
 * answers for the right to open it. The state behind the link — status and deadline — belongs to a reader alone,
 * and an empty status on a live link is what says the reader may not read the derived task. A link whose task has
 * vanished or gone to the graveyard reads the same way: it stays a link, and nothing of the state comes with it.
 *
 * An item without a link is absent from the answer: the caller knows what it asked about, so absence says
 * "no link" and needs no empty value of its own.
 *
 * The right to read the source task is not checked here — that is the door the caller comes through.
 */
class ItemLinkProvider
{
	/**
	 * A question longer than this is answered by the whole task instead: matching a long list costs more than
	 * reading the links of one task, and the caller keeps its answer either way.
	 */
	public const MAX_ITEM_IDS = 100;

	private const RIGHT_RULES = [
		'read' => ActionDictionary::TASK_ACTIONS['read'],
		'remove' => ActionDictionary::TASK_ACTIONS['remove'],
	];

	public function __construct(
		private readonly CheckListTaskLinkRepositoryInterface $taskLinkRepository,
		private readonly TaskRightService $taskRightService,
		private readonly MembersDepartmentsPreloaderInterface $accessCacheLoader,
		private readonly TaskReadRepositoryInterface $taskReadRepository,
		private readonly ItemLinkActionsResolver $actionsResolver,
	)
	{

	}

	/**
	 * @return array<int, Entity\CheckList\ItemLink> itemId => link of the item; an item without a link is absent
	 */
	public function getMap(ItemLinkParams $params): array
	{
		if ($params->taskId <= 0 || !TaskLinkFeature::wasEverUsed())
		{
			return [];
		}

		$taskIdByItemId = $this->readTaskIdByItemId($params);
		if ($taskIdByItemId === [])
		{
			return [];
		}

		$rights = $this->readRights(array_values($taskIdByItemId), $params->userId);

		return $this->buildLinks($taskIdByItemId, $rights);
	}

	/**
	 * The links and the actions over them in one reading of the link table, for the items the caller names.
	 *
	 * The actions cover every named item, so an item that has just lost its link is answered too -- otherwise the
	 * caller would be left holding the flags of a link that is no longer there. A caller that named no items is
	 * asking about a whole task and can only be answered about the items the table itself knows.
	 *
	 * @param int[] $rootItemIds items of the question that are the checklist itself, if the caller knows them
	 */
	public function getView(ItemLinkParams $params, array $rootItemIds = []): ItemLinkView
	{
		if ($params->taskId <= 0)
		{
			return new ItemLinkView();
		}

		$taskIdByItemId = TaskLinkFeature::wasEverUsed() ? $this->readTaskIdByItemId($params) : [];

		$askedItemIds = $params->itemIds === []
			? array_keys($taskIdByItemId)
			: array_map('intval', $params->itemIds)
		;

		$rights = $this->readRights(array_values($taskIdByItemId), $params->userId);

		return new ItemLinkView(
			links: $taskIdByItemId === [] ? [] : $this->buildLinks($taskIdByItemId, $rights),
			actions: $this->actionsResolver->resolve(
				sourceTaskId: $params->taskId,
				userId: $params->userId,
				itemIds: $askedItemIds,
				linkedItemIds: array_keys($taskIdByItemId),
				rootItemIds: $rootItemIds,
				canDeleteTaskByItemId: $this->mapDeletionRights($taskIdByItemId, $rights),
			),
		);
	}

	/**
	 * The rights over the derived tasks of the whole answer, asked for once and handed to both halves of it: the
	 * links are drawn by the right to read a task, the actions by the right to delete one.
	 *
	 * The departments of the members are warmed up before the batch, because the rule of the deletion reads them
	 * for a member the rule of the reading leaves alone, and would read them task by task otherwise.
	 *
	 * @param int[] $taskIds the derived tasks of the links of the answer
	 *
	 * @return array<int, array<string, bool>> taskId => rights
	 */
	private function readRights(array $taskIds, int $userId): array
	{
		$taskIds = array_values(array_unique($taskIds));
		if ($taskIds === [])
		{
			return [];
		}

		$this->accessCacheLoader->preloadMembersDepartments($userId, $taskIds);

		return $this->taskRightService->getTaskRightsBatch(
			userId: $userId,
			taskIds: $taskIds,
			rules: self::RIGHT_RULES,
		);
	}

	/**
	 * The rights of the batch as the resolver of the actions takes them: by item and about the one action of its
	 * own that belongs to another task.
	 *
	 * @param array<int, int> $taskIdByItemId
	 * @param array<int, array<string, bool>> $rights
	 *
	 * @return array<int, bool> itemId => may the task derived from the item be deleted
	 */
	private function mapDeletionRights(array $taskIdByItemId, array $rights): array
	{
		$canDeleteTaskByItemId = [];
		foreach ($taskIdByItemId as $itemId => $taskId)
		{
			$canDeleteTaskByItemId[$itemId] = ($rights[$taskId]['remove'] ?? false) === true;
		}

		return $canDeleteTaskByItemId;
	}

	/**
	 * @param array<int, int> $taskIdByItemId
	 * @param array<int, array<string, bool>> $rights taskId => rights
	 *
	 * @return array<int, Entity\CheckList\ItemLink>
	 */
	private function buildLinks(array $taskIdByItemId, array $rights): array
	{
		$states = $this->taskReadRepository->findStatusAndDeadlineByTaskIds(array_values($taskIdByItemId));

		$links = [];
		foreach ($taskIdByItemId as $itemId => $taskId)
		{
			$isReadable = ($rights[$taskId]['read'] ?? false) === true;

			$links[$itemId] = $this->buildItemLink($taskId, $isReadable ? ($states[$taskId] ?? null) : null);
		}

		return $links;
	}

	/**
	 * A row of the link names its source task itself, so the items of another task are cut off by the rows and the
	 * tree of the checklist is not read at all.
	 *
	 * @return array<int, int> itemId => taskId
	 */
	private function readTaskIdByItemId(ItemLinkParams $params): array
	{
		$itemIds = array_filter(
			array_unique(array_map('intval', $params->itemIds)),
			static fn (int $itemId): bool => $itemId > 0,
		);

		$links = ($itemIds === [] || count($itemIds) > self::MAX_ITEM_IDS)
			? $this->taskLinkRepository->getBySourceTaskId($params->taskId)
			: $this->taskLinkRepository->getByItemIds(array_values($itemIds))
		;

		$taskIdByItemId = [];
		foreach ($links as $link)
		{
			/** @var Entity\CheckList\TaskLink $link */
			if ((int)$link->sourceTaskId !== $params->taskId)
			{
				continue;
			}

			$taskIdByItemId[(int)$link->itemId] = (int)$link->taskId;
		}

		return $taskIdByItemId;
	}

	/**
	 * @param Entity\Task|null $state null when the reader may not read the task or when the task behind the link
	 *                                is gone
	 */
	private function buildItemLink(int $taskId, ?Entity\Task $state): Entity\CheckList\ItemLink
	{
		if ($state === null)
		{
			return new Entity\CheckList\ItemLink(taskId: $taskId);
		}

		return new Entity\CheckList\ItemLink(
			taskId: $taskId,
			status: $state->status,
			deadlineTs: $state->deadlineTs,
		);
	}
}
