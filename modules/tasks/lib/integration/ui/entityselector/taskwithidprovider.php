<?php

namespace Bitrix\Tasks\Integration\UI\EntitySelector;

use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Internals\Task\MetaStatus;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Provider\TaskList;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Util\User;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\Access\Task\ActionDictionary;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Ranking\RankingConfig;
use Bitrix\Tasks\V2\Internal\Service\Ranking\RankingService;
use Bitrix\Tasks\V2\Internal\Service\Ranking\RelationKind;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\PreselectedItem;
use Bitrix\UI\EntitySelector\SearchQuery;

class TaskWithIdProvider extends TaskProvider
{
	protected static $entityId = 'task-with-id';
	protected static $maxCount = 15;

	private const EDITABLE_ONLY_PAGE_FACTOR = 3;

	private bool $checkListCopyTarget = false;

	/** @var array<int, array> Copy target rights keyed by task id. */
	private array $checkListCopyRights = [];

	/** @var array<int, int> Statuses keyed by task id. */
	private array $checkListCopyStatuses = [];

	public function __construct(array $options = [])
	{
		parent::__construct($options);

		$this->checkListCopyTarget = !empty($options['checkListCopyTarget']);
	}

	public function fillDialog(Dialog $dialog): void
	{
		$this->fillDialogWithTasks($dialog);
		$this->markCheckListCopyTargets($dialog, withPreselected: true);
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$this->searchTasks($searchQuery, $dialog);
		$this->markCheckListCopyTargets($dialog);
	}

	public function getSelectedItems(array $ids): array
	{
		$items = parent::getSelectedItems($ids);

		if ($this->checkListCopyTarget)
		{
			$this->markCheckListCopyTargetItems($items);
		}

		return $items;
	}

	private function fillDialogWithTasks(Dialog $dialog): void
	{
		$rankedItems = $this->getRankedItemsSafe($dialog, '');
		if ($rankedItems !== null)
		{
			$dialog->addItems($rankedItems);
			$this->fillMissingRankedItems($dialog, $rankedItems, [
				'excludeIds' => $this->getExcludeIds($dialog),
				'parentId' => $this->getParentId($dialog),
				'editableOnly' => $this->isEditableOnly($dialog),
				'doer' => User::getId(),
				'statuses' => [
					MetaStatus::UNSEEN,
					MetaStatus::EXPIRED,
					Status::NEW,
					Status::PENDING,
					Status::IN_PROGRESS,
				],
			]);
			$this->addTab($dialog);

			return;
		}

		$this->fillWithRecentItems($dialog);

		if (count($dialog->getItemCollection()->getEntityItems(static::$entityId)) < static::$maxCount)
		{
			$tasks = $this->collectEditableTasks(
				[
					'excludeIds' => array_unique(
						array_merge($this->getRecentItemsIds($dialog), $this->getExcludeIds($dialog))
					),
					'parentId' => $this->getParentId($dialog),
					'editableOnly' => $this->isEditableOnly($dialog),
					'doer' => User::getId(),
					'statuses' => [
						MetaStatus::UNSEEN,
						MetaStatus::EXPIRED,
						Status::NEW,
						Status::PENDING,
						Status::IN_PROGRESS,
					],
				],
				static::$maxCount
			);

			$dialog->addItems($this->makeTaskItems($tasks));
		}

		$this->addTab($dialog);
	}

	private function searchTasks(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$searchQuery->setCacheable(false);

		$rankedItems = $this->getRankedItemsSafe($dialog, $searchQuery->getQuery());
		if ($rankedItems !== null)
		{
			$dialog->addItems($rankedItems);
			$this->fillMissingRankedItems($dialog, $rankedItems, $this->getSearchOptions($searchQuery, $dialog));

			return;
		}

		$options = $this->getSearchOptions($searchQuery, $dialog);
		$tasks = $this->collectEditableTasks($options, static::$maxCount);

		$dialog->addItems($this->makeTaskItems($tasks));
	}

	private function getRankedItemsSafe(Dialog $dialog, string $searchQuery): ?array
	{
		if (!RankingConfig::isEnabled() || $this->getSelectorKind($dialog) === null)
		{
			return null;
		}

		try
		{
			return $this->getRankedItems($dialog, $searchQuery);
		}
		catch (\Throwable $e)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($e);

			return null;
		}
	}

	private function getRankedItems(Dialog $dialog, string $searchQuery): array
	{
		$rankedTasks = Container::getInstance()->get(RankingService::class)->rank(
			(int)User::getId(),
			$this->getSelectorKind($dialog),
			$this->getGroupId($dialog),
			$this->getExcludeIds($dialog),
			($searchQuery === '') ? null : $searchQuery,
			static::$maxCount,
			$this->isEditableOnly($dialog),
			$this->getParentId($dialog),
		);

		// Ranking returns a display-ordered list, while makeTaskItems() expects tasks keyed by id.
		// Keep the actual task ids here: otherwise the list positions (0, 1, ...) become item ids,
		// letting the same task appear again through recents or the regular fill. Match the legacy
		// task-with-id format too, so the title always makes the selected task unambiguous.
		$tasks = [];
		foreach ($rankedTasks as $task)
		{
			$id = (int)$task['ID'];
			$task['TITLE'] .= "[{$id}]";
			$tasks[$id] = $task;
		}

		return $this->makeTaskItems($tasks);
	}

	private function getSelectorKind(Dialog $dialog): ?RelationKind
	{
		$entity = $dialog->getEntity(static::$entityId);
		if ($entity === null)
		{
			return null;
		}

		$value = $entity->getOptions()['selectorKind'] ?? null;

		return is_string($value) ? RelationKind::tryFrom($value) : null;
	}

	protected function filterBrowsableTasks(array $tasks, array $options = []): array
	{
		if (empty($options['editableOnly']))
		{
			return $tasks;
		}

		return $this->filterEditableTasks($tasks);
	}

	protected function getTasks(array $options = [], ?int $limit = null, int $offset = 0): array
	{
		$options = array_merge($this->getOptions(), $options);
		$tasks = [];

		$order = ['STATUS' => 'ASC', 'DEADLINE' => 'DESC', 'PRIORITY' => 'DESC', 'ID' => 'DESC'];
		$filter = $this->getFilterByOptions($options);

		$select = ['ID', 'TITLE', 'STATUS'];

		$taskQuery =
			(new TaskQuery(User::getId()))
				->setOrder($order)
				->setWhere($filter)
				->setSelect($select)
				->setLimit($limit ?? static::$maxCount)
				->setOffset($offset)
		;
		$taskList = (new TaskList())->getList($taskQuery);
		foreach ($taskList as $task)
		{
			$task['TITLE'] = $task['TITLE'] . "[{$task['ID']}]";

			$tasks[$task['ID']] = $task;
		}

		return $tasks;
	}

	protected function fillSearchFilter(array &$filter, string $searchQuery): void
	{
		if ($searchQuery === '')
		{
			return;
		}

		$filter['META::ID_OR_NAME'] = $searchQuery;
	}

	protected static function getSupertitleByStatus(int $status): ?string
	{
		return ($status === Status::COMPLETED) ? Status::getMessage($status) : '';
	}

	/**
	 * Selects up to $limit editable tasks, in the list order, from a single page. For a dialog narrowed
	 * by the edit right the page holds EDITABLE_ONLY_PAGE_FACTOR times $limit rows, as many as three pages
	 * of $limit would cover, so the result is the same as reading page by page. A dialog that did not ask
	 * to narrow by the edit right loses nothing to the filter, so for it $limit rows are read.
	 *
	 * The departments of the members of the page are warmed in one call before the edit right is checked.
	 *
	 * @return array<int, array> Tasks keyed by id.
	 */
	private function collectEditableTasks(array $options, int $limit): array
	{
		$pageSize = empty($options['editableOnly']) ? $limit : $limit * self::EDITABLE_ONLY_PAGE_FACTOR;
		$page = $this->getTasks($options, $pageSize);

		if (!empty($options['editableOnly']) && !empty($page))
		{
			Container::getInstance()->getTaskModelPreloader()->preloadMembersDepartments(
				User::getId(),
				array_keys($page),
			);
		}

		return array_slice($this->filterBrowsableTasks($page, $options), 0, $limit, true);
	}

	/**
	 * @param Item[] $rankedItems
	 */
	private function fillMissingRankedItems(Dialog $dialog, array $rankedItems, array $options): void
	{
		$rankedIds = array_map(
			static fn (Item $item): int => (int)$item->getId(),
			$rankedItems,
		);
		$missing = static::$maxCount - count($rankedIds);
		if ($missing <= 0)
		{
			return;
		}

		$options['excludeIds'] = array_unique(array_merge(
			$options['excludeIds'] ?? [],
			$rankedIds,
		));
		$tasks = $this->collectEditableTasks($options, $missing);
		$dialog->addItems($this->makeTaskItems($tasks));
	}

	/**
	 * @param array<int, array> $tasks Tasks keyed by id.
	 * @return array<int, array>
	 */
	private function filterEditableTasks(array $tasks): array
	{
		if (empty($tasks))
		{
			return $tasks;
		}

		$userId = User::getId();

		$rights = ServiceLocator::getInstance()->get(TaskRightService::class)->getTaskRightsBatch(
			$userId,
			array_keys($tasks),
			['edit' => ActionDictionary::TASK_ACTIONS['edit']]
		);

		$this->logMissingRightsDecision($userId, $tasks, $rights);

		return array_filter(
			$tasks,
			static function ($taskId) use ($rights) {
				return (bool)($rights[$taskId]['edit'] ?? false);
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * A missing rights entry is a denial, so a rights service that answered nothing empties the
	 * selector exactly like a list of non-editable tasks would. Only the log tells them apart.
	 *
	 * @param array<int, array> $tasks Tasks keyed by id.
	 * @param array<int, array> $rights Rights keyed by task id.
	 */
	private function logMissingRightsDecision(int $userId, array $tasks, array $rights): void
	{
		foreach ($rights as $taskRights)
		{
			if (array_key_exists('edit', $taskRights))
			{
				return;
			}
		}

		LogFacade::log(
			'EntitySelector: no edit decision from the task rights service for user ' . $userId
			. ', tasks: ' . implode(',', array_keys($tasks)),
			'TASKS_ENTITY_SELECTOR_RIGHTS'
		);
	}

	private function isCheckListCopyTarget(Dialog $dialog): bool
	{
		if ($this->checkListCopyTarget)
		{
			return true;
		}

		$entity = $dialog->getEntity(static::$entityId);

		return $entity !== null && !empty($entity->getOptions()['checkListCopyTarget']);
	}

	/**
	 * @param bool $withPreselected Resolve the preselected items of the dialog along with the listed ones.
	 */
	private function markCheckListCopyTargets(Dialog $dialog, bool $withPreselected = false): void
	{
		if (!$this->isCheckListCopyTarget($dialog))
		{
			return;
		}

		$items = $dialog->getItemCollection()->getEntityItems(static::$entityId);
		$taskIds = self::collectItemIds($items);

		if ($withPreselected)
		{
			// The dialog loads its preselected items after fillDialog() and marks them through
			// getSelectedItems(), where the dialog is out of reach. Resolving them here, together with
			// the listed ones, keeps the dialog at one rights batch and one query of statuses.
			$taskIds = array_merge($taskIds, $this->getPreselectedTaskIds($dialog));
		}

		$this->resolveCheckListCopyRights($taskIds);
		$this->resolveTaskStatuses($taskIds);

		$this->markCheckListCopyTargetItems($items);
	}

	/**
	 * @param Item[] $items
	 */
	private function markCheckListCopyTargetItems(array $items): void
	{
		if (empty($items))
		{
			return;
		}

		$taskIds = self::collectItemIds($items);
		$rights = $this->resolveCheckListCopyRights($taskIds);
		$statuses = $this->resolveTaskStatuses($taskIds);

		foreach ($items as $item)
		{
			$taskId = (int)$item->getId();
			$available = (bool)($rights[$taskId]['checklistAdd'] ?? false);

			$item->setCustomData([
				'checkListCopyAvailable' => $available,
				'taskStatus' => $statuses[$taskId] ?? 0,
			]);

			if (!$available)
			{
				$item->setLocked(true);
			}
		}
	}

	/**
	 * Asks the rights service about the tasks no earlier pass has resolved yet and remembers the
	 * answer, so that the listed and the preselected items of one dialog cost a single batch.
	 *
	 * @param int[] $taskIds
	 * @return array<int, array> Rights keyed by task id.
	 */
	private function resolveCheckListCopyRights(array $taskIds): array
	{
		$unknownIds = self::collectUnknownIds($taskIds, $this->checkListCopyRights);
		if (empty($unknownIds))
		{
			return $this->checkListCopyRights;
		}

		// The read rule is named here for the rights service to pick the preloader that warms the
		// members' departments of the whole list in a single query: it chooses that one only when the
		// set names read literally. The checklistAdd rule checks read on every task anyway, so the
		// answer stays the same and only the number of queries changes.
		$rights = ServiceLocator::getInstance()->get(TaskRightService::class)->getTaskRightsBatch(
			(int)User::getId(),
			$unknownIds,
			[
				'read' => ActionDictionary::TASK_ACTIONS['read'],
				'checklistAdd' => ActionDictionary::TASK_ACTIONS['checklistAdd'],
			]
		);

		// A task the service said nothing about is remembered as an empty set of rights: the marking
		// reads that as a denial anyway, and a later pass over the same task then asks nothing.
		$this->checkListCopyRights += array_fill_keys($unknownIds, []);
		foreach ($rights as $taskId => $taskRights)
		{
			$this->checkListCopyRights[(int)$taskId] = $taskRights;
		}

		return $this->checkListCopyRights;
	}

	/**
	 * @param int[] $taskIds
	 * @return array<int, int> Statuses keyed by task id.
	 */
	private function resolveTaskStatuses(array $taskIds): array
	{
		$unknownIds = self::collectUnknownIds($taskIds, $this->checkListCopyStatuses);
		if (empty($unknownIds))
		{
			return $this->checkListCopyStatuses;
		}

		// A task the query did not return keeps the zero the marking falls back to, so that it is not
		// asked for a second time.
		$this->checkListCopyStatuses += array_fill_keys($unknownIds, 0);
		foreach ($this->getTaskStatuses($unknownIds) as $taskId => $status)
		{
			$this->checkListCopyStatuses[$taskId] = $status;
		}

		return $this->checkListCopyStatuses;
	}

	/**
	 * @param Item[] $items
	 * @return int[]
	 */
	private static function collectItemIds(array $items): array
	{
		return array_map(static fn (Item $item): int => (int)$item->getId(), $items);
	}

	/**
	 * @param int[] $taskIds
	 * @param array<int, mixed> $resolved
	 * @return int[]
	 */
	private static function collectUnknownIds(array $taskIds, array $resolved): array
	{
		return array_values(array_unique(array_diff($taskIds, array_keys($resolved))));
	}

	/**
	 * @return int[]
	 */
	private function getPreselectedTaskIds(Dialog $dialog): array
	{
		$ids = array_map(
			static fn (PreselectedItem $item): int => (int)$item->getId(),
			$dialog->getPreselectedCollection()->getEntityItems(static::$entityId),
		);

		return array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
	}

	/**
	 * A status of the whole set is read at once and only ever reaches an item an access-checked
	 * selection has already returned, and the rights of the very same ids are resolved above, so the
	 * query is read without the access join: it would only repeat a decision already made, and for a
	 * viewer with the non-department right it re-reads the employees of their departments on top of
	 * that.
	 *
	 * @param int[] $taskIds
	 * @return array<int, int> Statuses keyed by task id.
	 */
	private function getTaskStatuses(array $taskIds): array
	{
		$taskQuery =
			(new TaskQuery((int)User::getId()))
				->skipAccessCheck()
				->setWhere(['ID' => $taskIds])
				->setSelect(['ID', 'STATUS'])
				->setLimit(count($taskIds))
		;

		$statuses = [];
		foreach ((new TaskList())->getList($taskQuery) as $task)
		{
			$statuses[(int)$task['ID']] = (int)$task['STATUS'];
		}

		return $statuses;
	}
}
