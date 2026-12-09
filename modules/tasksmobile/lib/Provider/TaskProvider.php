<?php

namespace Bitrix\TasksMobile\Provider;

use Bitrix\Crm\Integration\UI\EntitySelector\DynamicMultipleProvider;
use Bitrix\Crm\Service\Display;
use Bitrix\Crm\Service\Display\Field;
use Bitrix\Mail\Helper\Message as MailMessageHelper;
use Bitrix\Mail\Internal\Service\Message\QuoteTrimmer;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\Loader;
use Bitrix\Main\Mail\Converter;
use Bitrix\Tasks\Util\User;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Mobile\Filter\AppliedFilterPointer;
use Bitrix\Mobile\Filter\SavedFilterStorage;
use Bitrix\Mobile\Provider\UserRepository;
use Bitrix\Mobile\Provider\ReactionProvider;
use Bitrix\TasksMobile\Filter\RolePresets;
use Bitrix\TasksMobile\Filter\TaskFilterState;
use Bitrix\Socialnetwork\Item\UserContentView;
use Bitrix\Tasks\Integration\SocialNetwork\Group;
use Bitrix\Socialnetwork\Item\Workgroup;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\Model\UserModel;
use Bitrix\Tasks\Access\Role\RoleDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\CheckList\CheckListFacade;
use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\Comments\Task\CommentPoster;
use Bitrix\Tasks\Control\Exception\TaskAddException;
use Bitrix\Tasks\FileUploader\TaskController;
use Bitrix\Tasks\Helper\Filter;
use Bitrix\Tasks\Integration\CRM;
use Bitrix\Tasks\Integration\Disk;
use Bitrix\Tasks\Integration\Mail;
use Bitrix\Tasks\Integration\SocialNetwork;
use Bitrix\Tasks\Integration\TasksMobile\TextFragmentParser;
use Bitrix\Tasks\Internals\Counter\Deadline;
use Bitrix\Tasks\Internals\Counter\Template\TaskCounter;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Internals\SearchIndex;
use Bitrix\Tasks\Internals\Task\LabelTable;
use Bitrix\Tasks\Internals\Task\ParameterTable;
use Bitrix\Tasks\Internals\Task\Result\ResultManager;
use Bitrix\Tasks\Internals\Task\Result\ResultTable;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\Task\ViewedTable;
use Bitrix\Tasks\Internals\TaskObject;
use Bitrix\Tasks\Internals\UserOption;
use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Kanban\TaskStageTable;
use Bitrix\Tasks\Manager;
use Bitrix\Tasks\Provider\Exception\TaskListException;
use Bitrix\Tasks\Scrum\Service\DefinitionOfDoneService;
use Bitrix\Tasks\UI;
use Bitrix\Tasks\Util\Type\DateTime;
use Bitrix\Tasks\V2\FormV2Feature;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Repository\DeadlineChangeLogRepository;
use Bitrix\Tasks\V2\Internal\Service\Interaction\InteractionOrigin;
use Bitrix\Tasks\V2\Internal\Service\Ranking\EventType;
use Bitrix\Tasks\V2\Internal\Service\Ranking\RelationKind;
use Bitrix\Tasks\V2\Public\Command\Interaction\RecordInteractionCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Stakeholder\AddAuditorsCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Stakeholder\DeleteAuditorsCommand;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Ping\PingActionInterface;
use Bitrix\Tasks\V2\Public\Command\Task\Attachment\AttachFilesCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Attachment\DetachFilesCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Kanban\MoveTaskCommand;
use Bitrix\Tasks\V2\Public\Command\Task\ReadTaskMessagesCommand;
use Bitrix\Tasks\V2\Internal\Entity\Task\Scenario;
use Bitrix\Tasks\V2\Public\Provider\DeadlineProvider;
use Bitrix\Tasks\V2;
use Bitrix\TasksMobile\Dto\DiskFileDto;
use Bitrix\TasksMobile\Dto\TaskDto;
use Bitrix\TasksMobile\Dto\TaskRequestFilter;
use Bitrix\TasksMobile\Public\Features\TaskEmailFeature;
use Bitrix\TasksMobile\UserField\Provider\TaskUserFieldProvider;
use Bitrix\TasksMobile\UserField\Type;
use Bitrix\UI\FileUploader\Uploader;
use CTaskAssertException;
use CTaskDependence;
use TasksException;
use Bitrix\Tasks\Control\Exception\TaskUpdateException;
use Bitrix\Tasks\Control\Task;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Provider\TaskList;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Repository\InMemoryTaskParameterRepository;
use Throwable;

final class TaskProvider
{
	private const EMAIL_PREVIEW_MAX_LENGTH = 160;
	private const EMAIL_PREVIEW_ELLIPSIS = '…';

	public const COUNTER_NONE = 'none';
	public const COUNTER_EXPIRED = 'expired';
	public const COUNTER_NEW_COMMENTS = 'new_comments';

	public const PRESET_NONE = 'none';
	public const ORDER_ACTIVITY = 'ACTIVITY';
	public const ORDER_DEADLINE = 'DEADLINE';
	public const ORDER_NAME = 'NAME';
	public const ORDER_CREATED_DATE = 'CREATED_DATE';
	public const ORDER_PRIORITY = 'PRIORITY';

	private int $userId;
	private string $order;
	private array $extra;
	private ?PageNavigation $pageNavigation;
	private ?TaskRequestFilter $searchParams;
	private ?bool $isASC;
	private ?bool $filterStateUnread = null;
	private ?V2\Internal\Integration\Mail\Repository\EmailRepositoryInterface $emailRepository;
	private ?V2\Internal\Integration\Mail\Service\EmailAccessService $emailAccessService;

	/**
	 * @param int $userId
	 * @param string $order
	 * @param bool|null $isASC
	 * @param array $extra
	 * @param TaskRequestFilter|null $searchParams
	 * @param PageNavigation|null $pageNavigation
	 * @param V2\Internal\Integration\Mail\Repository\EmailRepositoryInterface|null $emailRepository
	 * @param V2\Internal\Integration\Mail\Service\EmailAccessService|null $emailAccessService
	 */
	public function __construct(
		int $userId,
		string $order = TaskProvider::ORDER_ACTIVITY,
		?bool $isASC = null,
		array $extra = [],
		?TaskRequestFilter $searchParams = null,
		?PageNavigation $pageNavigation = null,
		?V2\Internal\Integration\Mail\Repository\EmailRepositoryInterface $emailRepository = null,
		?V2\Internal\Integration\Mail\Service\EmailAccessService $emailAccessService = null,
	)
	{
		$this->userId = $userId;
		$this->searchParams = ($searchParams ?? new TaskRequestFilter());
		$this->order = $order;
		$this->isASC = $isASC;
		$this->extra = $extra;
		$this->pageNavigation = $pageNavigation;
		$this->emailRepository = $emailRepository;
		$this->emailAccessService = $emailAccessService;
	}

	public function getUserListTasks(): array
	{
		return $this->getTasksWithMinimalInputParams();
	}

	public function getUserPlannerTasks(?int $stageId): array
	{
		return $this->getTasksWithMinimalInputParams(StagesTable::WORK_MODE_USER, $stageId);
	}

	public function getUserDeadlineTasks(?int $stageId): array
	{
		return $this->getTasksWithMinimalInputParams(StagesTable::WORK_MODE_TIMELINE, $stageId);
	}

	public function getProjectListTasks(int $projectId): array
	{
		return $this->getTasksWithMinimalInputParams(null, null, $projectId);
	}

	public function getProjectPlannerTasks(int $projectId, ?int $stageId): array
	{
		return $this->getTasksWithMinimalInputParams(StagesTable::WORK_MODE_USER, $stageId, $projectId);
	}

	public function getProjectDeadlineTasks(int $projectId, ?int $stageId): array
	{
		return $this->getTasksWithMinimalInputParams(StagesTable::WORK_MODE_TIMELINE, $stageId, $projectId);
	}

	public function getProjectKanbanTasks(int $projectId, ?int $stageId): array
	{
		return $this->getTasksWithMinimalInputParams(StagesTable::WORK_MODE_GROUP, $stageId, $projectId);
	}

	/**
	 * @param string|null $workMode
	 * @param int|null $stageId
	 * @param int|null $projectId
	 * @return array
	 */
	private function getTasksWithMinimalInputParams(
		?string $workMode = null,
		?int $stageId = null,
		?int $projectId = null
	): array
	{
		$select = $this->getSelect();
		$filter = $this->getFilter($workMode, $stageId, $projectId);
		$order = $this->getOrder($workMode, $projectId);
		$params = $this->getParams($projectId);

		$tasks = $this->getTasks($select, $filter, $order, $params, $this->pageNavigation);
		$canCreateTask = $this->pageNavigation->getCurrentPage() === 1
			? $this->getCanCreateTaskForDashboard($projectId)
			: null;

		return [
			'items' => $this->prepareItems($tasks),
			'users' => $this->getUsersData($tasks),
			'groups' => $this->getGroupsData($tasks, $projectId),
			'flows' => $this->getFlowsData($tasks),
			'tasks_stages' => $this->getStagesData($tasks, $workMode, $stageId, $projectId),
			'can_create_task' => $canCreateTask,
		];
	}

	/**
	 * @param int|null $projectId
	 * @return bool
	 */
	private function getCanCreateTaskForDashboard(?int $projectId): bool
	{
		$ownerId = ($this->searchParams->ownerId ?: $this->userId);

		if ($projectId || $ownerId !== $this->userId)
		{
			$task = TaskModel::createFromArray([
				'CREATED_BY' => $this->userId,
				'RESPONSIBLE_ID' => $ownerId,
				'GROUP_ID' => $projectId,
			]);

			return TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_SAVE, null, $task);
		}

		if ($this->searchParams->flowId > 0)
		{
			$flows = (new FlowProvider($this->userId))->getFlowsById([$this->searchParams->flowId]);
			if (!empty($flows))
			{
				return $flows[0]->active;
			}
		}

		return true;
	}

	private function getStagesData(
		array $tasks,
		?string $workMode = null,
		?int $stageId = null,
		?int $projectId = null
	): array
	{
		if (!$workMode)
		{
			return [];
		}

		$provider = new TasksStagesProvider($workMode, $stageId, $projectId, $this->searchParams->ownerId);

		return $provider->getStages($tasks);
	}

	private function getSelect(): array
	{
		return [
			'ID',
			'TITLE',
			'DESCRIPTION',
			'STATUS',
			'REAL_STATUS',
			'GROUP_ID',
			'FLOW_ID',
			'PARENT_ID',
			'PRIORITY',
			'IS_MUTED',
			'IS_PINNED',
			'IS_PINNED_IN_GROUP',
			'FAVORITE',

			'CREATED_BY',
			'RESPONSIBLE_ID',
			'ACCOMPLICES',
			'AUDITORS',

			'DEADLINE',
			'ACTIVITY_DATE',
			'CHANGED_DATE',
			'START_DATE_PLAN',
			'END_DATE_PLAN',
			'DATE_START',
			'CLOSED_DATE',
			'CREATED_DATE',

			'COUNTERS',
			'STAGE_ID',
			'MARK',
			'CHAT_ID',

			'TIME_SPENT_IN_LOGS',
			'TIME_ESTIMATE',
			'MATCH_WORK_TIME',
			'TASK_CONTROL',
			'ALLOW_CHANGE_DEADLINE',
			'ALLOW_TIME_TRACKING',

			Disk\UserField::getMainSysUFCode(),
			CRM\UserField::getMainSysUFCode(),
		];
	}

	/**
	 * @param string|null $workMode
	 * @param int|null $stageId
	 * @param int|null $projectId
	 * @return array
	 */
	public function getFilter(?string $workMode, ?int $stageId, ?int $projectId): array
	{
		$filter = [
			'CHECK_PERMISSIONS' => 'Y',
			'ZOMBIE' => 'N',
		];
		$filter = $this->addProjectToFilter($filter, $projectId);
		$filter = $this->addFlowToFilter($filter, $this->searchParams->flowId);
		$filter = $this->addCreatorToFilter($filter, $this->searchParams->creatorId);
		$filter = $this->addMemberToFilter($filter, $this->searchParams->ownerId, $projectId, $workMode);

		// the request shape picks the path: app builds without the unified filter send preset and search,
		// while counters come from the list menu in both shapes
		$hasFilterValues = $this->hasFilterValues();
		if (!$hasFilterValues)
		{
			$filter = $this->addSearchStringToFilter($filter);
		}
		$filter = $this->addCounterToFilter($filter, $projectId);

		// both stay ahead of the stage filter, which is allowed to override the keys they set
		$filter = $this->applyExtraFilter($filter);
		$filter = $this->applyStagesAdditionalFilter($filter, $workMode, $stageId, $projectId);

		if ($hasFilterValues)
		{
			return $this->applyFilterValues($filter, $projectId);
		}

		return $this->applyFilterPreset($filter, $projectId);
	}

	/**
	 * Presence of the object and the flag of the module, not the contents of the object: an empty
	 * filter must not fall back to the preset path, which resolves presets across every filter
	 * context on each request, while a portal with the unified filter off answers by the preset the
	 * request names whatever the client sent (TaskFilterState).
	 *
	 * The one exception is the payload of a unified filter that has read nothing yet, see
	 * isFilterStateUnread(): there the values are empty because the client has no state, not
	 * because the user cleared the filter.
	 */
	private function hasFilterValues(): bool
	{
		return TaskFilterState::usesFilterValues($this->searchParams->filter);
	}

	private function isFilterStateUnread(): bool
	{
		// asked twice while one list is served, and the answer cannot change in between
		$this->filterStateUnread ??= TaskFilterState::isStateUnread($this->searchParams->filter);

		return $this->filterStateUnread;
	}

	private function addFlowToFilter(array $filter, ?int $flowId): array
	{
		if ($flowId)
		{
			$filter['FLOW'] = $flowId;
		}

		return $filter;
	}

	private function addCreatorToFilter(array $filter, ?int $creatorId): array
	{
		if ($creatorId)
		{
			$filter['CREATED_BY'] = $creatorId;
		}

		return $filter;
	}

	private function addProjectToFilter(array $filter, ?int $projectId): array
	{
		if ($projectId)
		{
			$filter['GROUP_ID'] = $projectId;
		}

		return $filter;
	}

	private function addMemberToFilter(array $filter, int $member, ?int $projectId, ?string $workMode): array
	{
		if ($projectId && $workMode === StagesTable::WORK_MODE_USER)
		{
			$filter['MEMBER'] = $member;
		}

		return $filter;
	}

	/**
	 * Full text search of the preset path. The tariff limit the web filter applies to its FIND field
	 * is not applied here: the search bar of the preset client has never been behind it, and a portal
	 * with the unified filter off has to keep answering the way it did before the filter existed. The
	 * search of the unified filter travels among the values of the form and is limited by the web
	 * filter itself (Tasks\Helper\Filter).
	 */
	private function addSearchStringToFilter(array $filter): array
	{
		if ($this->searchParams->searchString === '')
		{
			return $filter;
		}

		$searchValue = SearchIndex::prepareStringToSearch($this->searchParams->searchString);
		if ($searchValue !== '')
		{
			$filter['::SUBFILTER-FULL_SEARCH_INDEX']['*FULL_SEARCH_INDEX'] = $searchValue;
		}

		return $filter;
	}

	private function addCounterToFilter(array $filter, ?int $projectId): array
	{
		if (
			$this->searchParams->counterId === TaskProvider::COUNTER_EXPIRED
			|| $this->searchParams->counterId === TaskProvider::COUNTER_NEW_COMMENTS
		)
		{
			if ($projectId)
			{
				$filter['MEMBER'] = $this->searchParams->ownerId;
			}
			$filter['IS_MUTED'] = 'N';

			if ($this->searchParams->counterId === TaskProvider::COUNTER_EXPIRED)
			{
				$filter['REAL_STATUS'] = [Status::PENDING, Status::IN_PROGRESS];
				$filter['<=DEADLINE'] = Deadline::getExpiredTime();
			}
			elseif ($this->searchParams->counterId === TaskProvider::COUNTER_NEW_COMMENTS)
			{
				$filter['WITH_NEW_COMMENTS'] = 'Y';
			}
		}

		return $filter;
	}

	private function applyExtraFilter(array $filter): array
	{
		if (empty($this->extra))
		{
			return $filter;
		}

		if (
			!empty($this->extra['filterParams']['ID'])
			&& is_array($this->extra['filterParams']['ID'])
		)
		{
			$filter['ID'] = $this->extra['filterParams']['ID'];
		}

		return $filter;
	}

	private function applyStagesAdditionalFilter(
		array $filter,
		?string $workMode,
		?int $selectedStageId,
		?int $projectId
	): array
	{
		if ($selectedStageId === null)
		{
			return $filter;
		}

		$prevWorkMode = StagesTable::getWorkMode();
		StagesTable::setWorkMode($workMode);

		try
		{
			$stagesEntityId = ($workMode == StagesTable::WORK_MODE_GROUP ? $projectId : $this->searchParams->ownerId);
			$stages = StagesTable::getStages($stagesEntityId);
			foreach ($stages as $column)
			{
				$stageId = StagesTable::getStageIdByCode($column['ID'], $stagesEntityId);
				if (
					(is_array($stageId) && in_array($selectedStageId, $stageId))
					|| $selectedStageId === (int)$stageId
				)
				{
					if ($column['ADDITIONAL_FILTER'])
					{
						return array_merge($filter, $column['ADDITIONAL_FILTER']);
					}

					if ($workMode == StagesTable::WORK_MODE_USER)
					{
						return array_merge($filter, ['STAGES_ID' => $stageId]);
					}

					return array_merge($filter, ['STAGE_ID' => $stageId]);
				}
			}
		}
		finally
		{
			StagesTable::setWorkMode($prevWorkMode);
		}

		return $filter;
	}

	/**
	 * Feeds a saved web filter preset to the web tasks filter. An unknown preset id
	 * (including PRESET_NONE) leaves the filter empty, which the web filter turns into
	 * the "my list" default (MEMBER = owner).
	 */
	private function applyFilterPreset(array $filter, ?int $projectId): array
	{
		$filterInstance = Filter::getInstance($this->searchParams->ownerId, ($projectId ?? 0));

		RolePresets::enableForMobile();

		if ($this->isFilterStateUnread())
		{
			// by the pointer and not among the presets: the current filter may be the temporary one,
			// a condition the user applied in the web without saving it as a preset
			$filterOptions = $filterInstance->getOptions();
			$storedSettings = $filterOptions->getFilterSettings((string)$filterOptions->getCurrentFilterId());

			// the magnifier works before the drawer of the screen is loaded, so its string reaches the
			// list among the values of a payload that has read no state; it narrows the stored filter
			// instead of standing in for it (TaskFilterState::narrowStoredSettings)
			$storedSettings = TaskFilterState::narrowStoredSettings(
				$storedSettings ?? [],
				$this->searchParams->filter,
			);

			return $this->processWebFilter($filter, $filterInstance, $storedSettings);
		}

		$presetId = $this->searchParams->presetId;

		$filterSettings = [];
		if (array_key_exists($presetId, $filterInstance->getAllPresets()))
		{
			$filterOptions = $filterInstance->getOptions();
			$filterSettings = (
				$filterOptions->getFilterSettings($presetId)
				?? $filterOptions->getDefaultPresets()[$presetId]
			);
		}

		return $this->processWebFilter($filter, $filterInstance, $filterSettings);
	}

	/**
	 * Feeds the mobile filter field values to the web tasks filter, which translates
	 * them into a getList-compatible filter.
	 *
	 * The empty filter falls back to the "my list" default (MEMBER = owner) provided
	 * by the web filter's ROLEID default. ONLY_ROOT_TASKS is dropped because the mobile
	 * list shows subtasks.
	 */
	private function applyFilterValues(array $filter, ?int $projectId): array
	{
		$filterInstance = Filter::getInstance($this->searchParams->ownerId, ($projectId ?? 0))->setGanttMode(false);

		RolePresets::enableForMobile();

		// fetchFieldValuesFromFilterSettings() reads `fields` only
		$filterSettings = ['fields' => $this->getFilterFieldsFromRequest()];

		$this->rememberAppliedFilter($filterInstance);

		return $this->processWebFilter($filter, $filterInstance, $filterSettings);
	}

	/**
	 * The client names the filter its list is under, and the next request of the same screen names none:
	 * it is answered by the pointer of the storage shared with the web (isFilterStateUnread). Without
	 * this the pointer never learns of a filter applied on the phone - coming back to the list brings
	 * back the one before it, while the drawer goes on showing what the user chose.
	 */
	private function rememberAppliedFilter(Filter $filterInstance): void
	{
		$values = $this->searchParams->filter;

		if ($values === null)
		{
			return;
		}

		AppliedFilterPointer::forList($filterInstance->getOptions())
			->remember($values->currentFilterId, $this->getFilterFieldsFromRequest())
		;
	}

	/**
	 * The tail both paths share: whatever named the values - a stored preset or the fields of the
	 * mobile form - the web filter is what turns them into a getList filter.
	 */
	private function processWebFilter(array $filter, Filter $filterInstance, array $filterSettings): array
	{
		$filterValues = ($filterSettings === [] ? [] : Options::fetchFieldValuesFromFilterSettings(
			$filterSettings,
			[],
			$filterInstance->getFilters(),
		));
		$filterInstance->setFilterData($filterValues);

		$filter = array_merge($filter, $filterInstance->process());
		unset($filter['ONLY_ROOT_TASKS']);

		return $filter;
	}

	private function getFilterFieldsFromRequest(): array
	{
		$filterValues = $this->searchParams->filter;
		if ($filterValues === null)
		{
			return [];
		}

		$fields = $filterValues->tmpFields;
		if ($filterValues->search !== '')
		{
			$fields[SavedFilterStorage::SEARCH_FIELD] = $filterValues->search;
		}

		return $fields;
	}

	private function getOrder(?string $workMode, ?int $projectId): array
	{
		$ASC = $this->isASC ? 'ASC' : 'DESC';

		$order = [];

		if (!isset($workMode))
		{
			if ($projectId !== null && $projectId > 0)
			{
				$order['IS_PINNED_IN_GROUP'] = 'DESC';
			}
			else
			{
				$order['IS_PINNED'] = 'DESC';
			}
		}

		match ($this->order)
		{
			TaskProvider::ORDER_DEADLINE => $order['DEADLINE'] = $ASC.',NULLS',
			TaskProvider::ORDER_NAME => $order['TITLE'] = $ASC,
			TaskProvider::ORDER_CREATED_DATE => $order['CREATED_DATE'] = $ASC,
			TaskProvider::ORDER_PRIORITY => $order['PRIORITY'] = $ASC,
			default => $order['ACTIVITY_DATE'] = $ASC,
		};

		if ($this->order !== TaskProvider::ORDER_NAME)
		{
			$order['TITLE'] = 'ASC';
		}

		$order['ID'] = $ASC;

		return $order;
	}

	private function getParams(?int $projectId): array
	{
		return [
			'MODE' => 'mobile',
			'PUBLIC_MODE' => 'Y',
			'USE_MINIMAL_SELECT_LEGACY' => 'N',
			'RETURN_ACCESS' => 'Y',
			'PROJECT_ID' => ($projectId ?? 0),
			'TARGET_USER_ID' => $this->searchParams->ownerId,
		];
	}

	/**
	 * @param array $select
	 * @param array $filter
	 * @param array $order
	 * @param array $params
	 * @param PageNavigation|null $pageNavigation
	 * @return array
	 */
	private function getTasks(
		array $select = [],
		array $filter = [],
		array $order = [],
		array $params = [],
		PageNavigation $pageNavigation = null
	): array
	{
		$getListParams = [
			'select' => $select,
			'legacyFilter' => $filter,
			'order' => $order,
			'group' => [],
			'NAV_PARAMS' => $this->getNavParams($pageNavigation),
		];
		$listResult = Manager\Task::getList($this->userId, $getListParams, $params);
		$tasks = $listResult['DATA'];

		// todo: get rid of this in the future, when bug with mutes in tasks module will be fixed
		$this->updateIsMutedStateForCurrentUser($tasks, $getListParams, $params);

		return $this->fillDataForTasks($tasks);
	}

	private function updateIsMutedStateForCurrentUser(array &$tasks, array $getListParams, array $params): void
	{
		if ($this->userId === $params['TARGET_USER_ID'])
		{
			return;
		}

		$mutesList = Manager\Task::getList(
			$this->userId,
			[
				...$getListParams,
				'select' => ['IS_MUTED'],
			],
			[
				...$params,
				'TARGET_USER_ID' => $this->userId,
			]);

		foreach ($mutesList['DATA'] as $id => $taskWithMute)
		{
			$tasks[$id]['IS_MUTED'] = $taskWithMute['IS_MUTED'];
		}
	}

	public function getTask(int $taskId): TaskDto
	{
		$task = $this->getTaskData($taskId);
		$task = $this->fillUserFieldsData([$task], true)[0];

		return $this->prepareItems([$task])[0];
	}

	public function getFullTask(int $taskId, string $workMode, ?int $kanbanOwnerId): array
	{
		$task = $this->getTaskData($taskId, true);
		$task = $this->fillUserFieldsData([$task], true)[0];
		$email = $this->getTaskEmail($taskId);

		$projectId = !empty($task['GROUP_ID']) ? (int)$task['GROUP_ID'] : 0;
		$relatedTaskIds = $this->getRelatedTaskIds($taskId);
		$allTasks = $this->getTaskHierarchy($relatedTaskIds, $taskId, (int)$task['PARENT_ID']);

		$taskStage = [];
		$kanban = [];

		if ($kanbanOwnerId)
		{
			$taskStageProvider = new TasksStagesProvider($workMode, null, $projectId, $kanbanOwnerId);
			$taskStage = $taskStageProvider->getStages([$taskId => $task]);

			$searchParams = new TaskRequestFilter();
			$searchParams->ownerId = $kanbanOwnerId;

			// the card shows the stage field, not the board: its client drops the stage counters, so they are not asked for
			$stageProvider = new StageProvider($this->userId, $searchParams);
			$kanban = $stageProvider
				->getKanbanInfoByWorkMode($projectId, $taskId, $workMode, withCounters: false)
				->getData()
			;
		}

		$allTasks[] = $task;

		// the main task is appended last, and prepareItems keeps the order of what it is given
		$preparedTasks = $this->prepareItems($allTasks);
		$mainTask = $preparedTasks[array_key_last($preparedTasks)];
		$mainTask->email = $email;
		$mainTask->includeEmailInResponse();

		return [
			'tasks' => $preparedTasks,
			'users' => $this->getUsersData($allTasks),
			'groups' => $this->getGroupsData($allTasks),
			'flows' => $this->getFlowsData($allTasks),
			'REACTIONS' => $this->getReactionsData($taskId),
			'REACTIONS_VOTE_SIGN_TOKEN' => $this->getReactionsVoteSignToken($taskId),
			'REACTIONS_TEMPLATE_SETTINGS' => $this->getReactionsTemplate(),
			'relatedTaskIds' => $relatedTaskIds,
			'taskStage' => $taskStage,
			'kanban' => $kanban,
		];
	}

	/**
	 * The email is taken from its own repository of tasks and not from the card provider: access to the
	 * task is already checked by the caller, and building the card a second time for one panel costs the
	 * whole matrix of rights, the chat, the timers and a write of the task chat on the read path.
	 */
	private function getTaskEmail(int $taskId): ?array
	{
		if (!Feature::isEnabled(TaskEmailFeature::class))
		{
			return null;
		}

		try
		{
			$email = $this->getEmailRepository()->getByTaskId($taskId);
			// the same source gate the web card applies before it asks for rights
			$hasSource = ($email?->getId() ?? 0) > 0 || ($email?->getSourceId() ?? 0) > 0;
			if ($email === null || !$hasSource)
			{
				return null;
			}

			[$canRead, $access] = $this->getEmailAccessService()->canRead($email, $this->userId);
			if (!$canRead)
			{
				return null;
			}

			if (is_array($access))
			{
				$email = $this->getEmailAccessService()->getWithToken($email, $access, $this->userId);
			}

			// the panel is built out of mail helpers this provider itself does not trust: a throw
			// from there costs the card its email block, never the whole card
			return $this->mapTaskEmail($taskId, $email);
		}
		catch (Throwable)
		{
			return null;
		}
	}

	private function getEmailRepository(): V2\Internal\Integration\Mail\Repository\EmailRepositoryInterface
	{
		return $this->emailRepository ??= Container::getInstance()
			->get(V2\Internal\Integration\Mail\Repository\EmailRepositoryInterface::class)
		;
	}

	private function getEmailAccessService(): V2\Internal\Integration\Mail\Service\EmailAccessService
	{
		return $this->emailAccessService ??= Container::getInstance()
			->get(V2\Internal\Integration\Mail\Service\EmailAccessService::class)
		;
	}

	private function mapTaskEmail(
		int $taskId,
		?V2\Internal\Integration\Mail\Entity\Email $email,
	): ?array
	{
		// The list of source types belongs to mail: an unknown one arrives here with neither a readable
		// source nor a link, so the entity and its link are what the panel is decided by.
		if ($email === null || trim((string)$email->link) === '')
		{
			return null;
		}

		$id = $email->id !== null && $email->id > 0 ? $email->id : null;
		$sourceId = (int)($email->sourceId ?? $id);
		if ($sourceId <= 0)
		{
			return null;
		}

		return [
			'id' => $id,
			'taskId' => $taskId,
			'sourceType' => $email->sourceType,
			'sourceId' => $sourceId,
			'title' => (string)$email->title,
			'preview' => $this->buildEmailPreview((string)$email->body, (string)$email->title),
			'from' => (string)$email->from,
			'dateTs' => $email->dateTs,
			'link' => $email->link,
		];
	}

	private function buildEmailPreview(string $body, string $title): string
	{
		$preview = $this->normalizeEmailBody($body, $title);

		if (mb_strlen($preview) <= self::EMAIL_PREVIEW_MAX_LENGTH)
		{
			return $preview;
		}

		$textLength = self::EMAIL_PREVIEW_MAX_LENGTH - mb_strlen(self::EMAIL_PREVIEW_ELLIPSIS);
		$truncated = mb_substr($preview, 0, $textLength);
		$wordBoundary = mb_strrpos($truncated, ' ');
		if ($wordBoundary !== false && $wordBoundary > 0)
		{
			$truncated = mb_substr($truncated, 0, $wordBoundary);
		}

		return rtrim($truncated) . self::EMAIL_PREVIEW_ELLIPSIS;
	}

	/**
	 * The body is prepared by mail itself: the quote of the thread, the subject repeated at the top of the
	 * letter and the markup are what it knows about its own letters. Without the module the panel keeps
	 * the plain text of the body rather than losing the preview.
	 */
	private function normalizeEmailBody(string $body, string $title): string
	{
		if (!Loader::includeModule('mail') || !method_exists(MailMessageHelper::class, 'getDisplaySnippet'))
		{
			return $this->normalizeEmailBodyWithoutMail($body);
		}

		$body = MailMessageHelper::getDisplaySnippet($this->stripQuotedHistory($body), $title);

		// getDisplaySnippet answers with the body untouched when the subject is not the head of it
		return MailMessageHelper::normalizeBodyText($body);
	}

	private function stripQuotedHistory(string $body): string
	{
		if (!class_exists(QuoteTrimmer::class))
		{
			return $body;
		}

		// Each trimmer knows a quote of its own shape: a blockquote element in markup, prefixed lines and
		// history separators in plain text.
		return stripos($body, '<blockquote') === false
			? QuoteTrimmer::stripQuotedPlain($body)
			: QuoteTrimmer::stripQuotedHtml($body)
		;
	}

	private function normalizeEmailBodyWithoutMail(string $body): string
	{
		$body = preg_replace('/<\/(?:p|div|li|tr|h[1-6])\s*>/iu', ' ', $body) ?? $body;
		$preview = Converter::htmlToText($body);

		return trim(preg_replace('/\s+/u', ' ', $preview) ?? '');
	}

	public function areAllScrumSubtasksCompleted(int $parentTaskId, int $groupId, int $excludeSubtaskId = 0): bool
	{
		if ($parentTaskId === 0 || $groupId === 0)
		{
			return false;
		}

		$group = WorkGroup::getById($groupId);
		$isScrumProject = $group && $group->isScrumProject();
		if (!$isScrumProject)
		{
			return false;
		}

		$query = new TaskQuery($this->userId);
		$query->setSelect([
			'ID',
			'STATUS',
		]);

		if ($excludeSubtaskId > 0)
		{
			$query->setWhere([
				'::LOGIC' => 'AND',
				['=PARENT_ID' => $parentTaskId],
				['!=ID' => $excludeSubtaskId]
			]);
		}
		else
		{
			$query->setWhere([
				['=PARENT_ID' => $parentTaskId],
			]);
		}

		$tasks = (new TaskList())->getList($query);

		foreach ($tasks as $task)
		{
			if ((int)$task['STATUS'] !== Status::COMPLETED)
			{
				return false;
			}
		}

		return true;
	}

	private function getRelatedTaskIds(int $taskId): array
	{
		try
		{
			$relatedTaskIdsResult = CTaskDependence::getList([], ['TASK_ID' => $taskId]);
		}
		catch (\Exception $exception)
		{
			return [];
		}

		$relatedTaskIds = [];
		while ($task = $relatedTaskIdsResult->fetch())
		{
			$relatedTaskIds[] = (int)$task['DEPENDS_ON_ID'];
		}

		(new \Bitrix\Tasks\Access\AccessCacheLoader())->preload($this->userId, $relatedTaskIds);

		$preparedRelatedTasks = [];
		foreach ($relatedTaskIds as $relatedTaskId)
		{
			if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_READ, $relatedTaskId))
			{
				$preparedRelatedTasks[] = $relatedTaskId;
			}
		}

		return $preparedRelatedTasks;
	}

	// get parent task, sub tasks, related tasks
	private function getTaskHierarchy(array $relatedTaskIds, int $taskId, int $parentId): array
	{
		$select = $this->getSelect();
		$query = new TaskQuery($this->userId);
		$query->setSelect($select);

		$shouldFillDodData = false;
		$taskIds = $relatedTaskIds;
		if ($parentId > 0 && !in_array($parentId, $relatedTaskIds, false))
		{
			$taskIds[] = $parentId;
			$shouldFillDodData = true;
		}

		if (!empty($taskIds))
		{
			$query->setWhere([
				'::LOGIC' => 'OR',
				['=PARENT_ID' => $taskId],
				['ID' => $taskIds],
			]);
		}
		else
		{
			$query->setWhere(['=PARENT_ID' => $taskId]);
		}

		try
		{
			$tasks = (new TaskList())->getList($query);
		}
		catch (TaskListException $exception)
		{
			return [];
		}

		$tasks = array_column($tasks, null, 'ID');

		return $this->fillDataForTasks($tasks, false, $shouldFillDodData);
	}

	private function getTaskData(int $taskId, bool $isFullData = false): array|TaskDto
	{
		$taskItem = new \CTaskItem($taskId, $this->userId);
		$task = $taskItem->getData(false, ['select' => $this->getSelect()]);

		$tasks = [$task['ID'] => $task];
		$tasks = $this->fillDataForTasks($tasks, $isFullData);

		return $tasks[$task['ID']];
	}

	private function fillDataForTasks(array $tasks, bool $isFullData = false, bool $shouldFillDodData = true): array
	{
		$tasks = $this->fillUpdateDateData($tasks);
		$tasks = $this->fillCountersData($tasks);
		$tasks = $this->fillResultData($tasks);
		$tasks = $this->fillTimerData($tasks);
		$tasks = $this->fillStatusData($tasks);
		$tasks = $this->fillTagsData($tasks);
		$tasks = $this->fillCrmData($tasks);
		$tasks = $this->fillDiskFilesData($tasks);
		$tasks = $this->fillFormattedDescription($tasks);
		$tasks = $this->fillUserFieldsData($tasks);
		$tasks = $this->fillActionData($tasks);
		$tasks = $this->fillShouldShowStage($tasks);
		$tasks = $this->fillDeadlineData($tasks);

		if ($shouldFillDodData)
		{
			$tasks = $this->fillDodData($tasks);
		}

		$tasks = $this->fillViewsCount($tasks);

		if ($isFullData)
		{
			$tasks = $this->fillChecklistFullData($tasks);
			// todo: relatedTasks, subTasks, parentTask
		}
		else
		{
			$tasks = $this->fillChecklistCommonData($tasks);
		}

		$tasks = $this->formatDateFieldsForOutput($tasks);

		return $tasks;
	}

	private function getNavParams(PageNavigation $pageNavigation): array
	{
		return [
			'nPageSize' => $pageNavigation->getLimit(),
			'iNumPageSize' => $pageNavigation->getOffset(),
			'iNumPage' => $pageNavigation->getCurrentPage(),
		];
	}

	private function fillUpdateDateData(array $tasks): array
	{
		foreach ($tasks as $id => $task)
		{
			$tasks[$id]['UPDATE_DATE'] = $task['CHANGED_DATE'];
		}

		return $tasks;
	}

	private function fillCountersData(array $tasks): array
	{
		$counter = new TaskCounter($this->userId);

		foreach ($tasks as $id => $task)
		{
			$counterResult = $counter->getMobileRowCounter($id);
			$counters = $counterResult['counters'];

			$tasks[$id]['COUNTER'] = $counterResult;
			$tasks[$id]['NEW_COMMENTS_COUNT'] = (
			$counters['new_comments']
				?: $counters['muted_new_comments']
				?: $counters['project_new_comments']
			);
		}

		return $tasks;
	}

	private function fillResultData(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$taskIds = array_keys($tasks);

		foreach ($tasks as $id => $task)
		{
			$tasks[$id]['TASK_REQUIRE_RESULT'] = 'N';
			$tasks[$id]['TASK_HAS_RESULT'] = 'N';
			$tasks[$id]['TASK_HAS_OPEN_RESULT'] = 'N';
			$tasks[$id]['RESULTS_COUNT'] = 0;
		}

		$query = (new \Bitrix\Main\ORM\Query\Query(ResultTable::getEntity()))
			->addSelect('TASK_ID')
			->addSelect(new ExpressionField('LAST_RESULT_ID', 'MAX(%s)', 'ID'))
			->addSelect(new ExpressionField('RESULTS_COUNT', 'COUNT(%s)', 'ID'))
			->whereIn('TASK_ID', $taskIds)
			->addGroup('TASK_ID')
		;
		$lastResults = $query->fetchAll();

		if (!empty($lastResults))
		{
			foreach ($lastResults as $lastResult)
			{
				$tasks[$lastResult['TASK_ID']]['RESULTS_COUNT'] = (int)$lastResult['RESULTS_COUNT'];
			}

			$results = ResultTable::GetList([
				'select' => ['TASK_ID', 'STATUS'],
				'filter' => ['@ID' => array_column($lastResults, 'LAST_RESULT_ID')],
			])->fetchAll();

			foreach ($results as $row)
			{
				$taskId = $row['TASK_ID'];
				$status = (int)$row['STATUS'];
				$tasks[$taskId]['TASK_HAS_RESULT'] = 'Y';
				$tasks[$taskId]['TASK_HAS_OPEN_RESULT'] = ($status === ResultTable::STATUS_OPENED ? 'Y' : 'N');
			}
		}

		$requireResults = ParameterTable::getList([
			'select' => ['TASK_ID'],
			'filter' => [
				'@TASK_ID' => $taskIds,
				'=CODE' => ParameterTable::PARAM_RESULT_REQUIRED,
				'=VALUE' => 'Y',
			],
		])->fetchAll();

		foreach ($requireResults as $row)
		{
			$taskId = $row['TASK_ID'];
			$tasks[$taskId]['TASK_REQUIRE_RESULT'] = 'Y';
		}

		return $tasks;
	}

	private function fillTimerData(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$timerManager = \CTaskTimerManager::getInstance($this->userId);
		$runningTaskData = $timerManager->getRunningTask(false);

		foreach ($tasks as $id => $task)
		{
			$tasks[$id]['TIMER_IS_RUNNING_FOR_CURRENT_USER'] = 'N';
			$tasks[$id]['TIMER_RUN_TIME'] = 0;

			if (
				is_array($runningTaskData)
				&& (int)$task['ID'] === (int)$runningTaskData['TASK_ID']
				&& $task['ALLOW_TIME_TRACKING'] === 'Y'
			)
			{
				$tasks[$id]['TIMER_IS_RUNNING_FOR_CURRENT_USER'] = 'Y';
				$tasks[$id]['TIMER_RUN_TIME'] = (int)$runningTaskData['RUN_TIME'];
			}
		}

		return $tasks;
	}

	private function fillStatusData(array $tasks): array
	{
		foreach ($tasks as $id => $task)
		{
			if (array_key_exists('STATUS', $task))
			{
				$tasks[$id]['SUB_STATUS'] = $task['STATUS'];
				$tasks[$id]['STATUS'] = $task['REAL_STATUS'];

				unset($tasks[$id]['REAL_STATUS']);
			}
		}

		return $tasks;
	}

	private function fillChecklistFullData(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		return (new ChecklistProvider())->fillFullDataForTasks($tasks);
	}

	private function fillChecklistCommonData(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		return (new ChecklistProvider())->fillCommonDataForTasks($tasks);
	}

	private function fillTagsData(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$tasks = array_map(function ($task) {
			$task['TAGS'] = [];

			return $task;
		}, $tasks);

		$taskIds = array_keys($tasks);
		foreach ($taskIds as $taskId)
		{
			$tasks[$taskId]['TAGS'] = [];
		}

		$res = LabelTable::getList([
			'select' => [
				'ID',
				'NAME',
				'TASK_ID' => 'TASKS.ID',
			],
			'filter' => [
				'TASK_ID' => $taskIds,
			],
		]);
		while ($row = $res->fetch())
		{
			$tasks[$row['TASK_ID']]['TAGS'][] = [
				'ID' => $row['ID'],
				'NAME' => $row['NAME'],
			];
		}

		return $tasks;
	}

	private function fillCrmData(array $tasks): array
	{
		if (!Loader::includeModule('crm') || empty($tasks))
		{
			return $tasks;
		}

		$ufCrmTaskCode = CRM\UserField::getMainSysUFCode();
		$ufCrmTask = CRM\UserField::getSysUFScheme()[$ufCrmTaskCode];
		$displayField =
			Field::createByType('crm', $ufCrmTaskCode)
				->setIsMultiple($ufCrmTask['MULTIPLE'] === 'Y')
				->setIsUserField(true)
				->setUserFieldParams($ufCrmTask)
				->setContext(Field::MOBILE_CONTEXT)
		;
		$display = new Display(0, [$ufCrmTaskCode => $displayField]);

		foreach ($tasks as $id => $task)
		{
			$tasks[$id]['CRM'] = [];

			if (empty($task[$ufCrmTaskCode]) || !is_array($task[$ufCrmTaskCode]))
			{
				continue;
			}

			$items = CRM\Fields\Collection::createFromArray($task[$ufCrmTaskCode])->filter();
			$res =
				$display
					->setItems([[$ufCrmTaskCode => $items->toArray()]])
					->getValues(0)
			;

			if (
				!is_array($res[$ufCrmTaskCode]['config']['entityList'])
				|| count($res[$ufCrmTaskCode]['config']['entityList']) !== $items->count()
			)
			{
				continue;
			}

			$tasks[$id]['CRM'] = array_combine($items->toArray(), $res[$ufCrmTaskCode]['config']['entityList']);
		}

		return $tasks;
	}

	private function fillDiskFilesData(array $tasks): array
	{
		$fileIds = [];
		foreach ($tasks as $id => $task)
		{
			$tasks[$id]['FILES'] = [];
			$fileId = $task[Disk\UserField::getMainSysUFCode()] ?? [];
			if ($fileId !== false)
			{
				$fileIds[] = $fileId;
			}
		}
		$fileIds = array_merge(...$fileIds);
		$fileIds = array_unique($fileIds);

		if (empty($fileIds))
		{
			return $tasks;
		}

		$attachmentsData = (new DiskFileProvider())->getDiskFileAttachments($fileIds);

		foreach ($tasks as $id => $task)
		{
			foreach ($task[Disk\UserField::getMainSysUFCode()] as $fileId)
			{
				if ($attachmentsData[$fileId])
				{
					$tasks[$id]['FILES'][] = $attachmentsData[$fileId];
				}
			}
		}

		return $tasks;
	}

	private function fillFormattedDescription(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		foreach ($tasks as $id => $task)
		{
			$tasks[$id]['PARSED_DESCRIPTION'] = '';
		}

		if ($textFragmentParserClass = TextFragmentParser::getTextFragmentParserClass())
		{
			$textFragmentParser = new $textFragmentParserClass();

			foreach ($tasks as $id => $task)
			{
				if (!$task['DESCRIPTION'])
				{
					continue;
				}

				$textFragmentParser->setText($task['DESCRIPTION']);
				$textFragmentParser->setFiles(isset($task['FILES']) && $task['FILES'] ? $task['FILES'] : []);

				$tasks[$id]['PARSED_DESCRIPTION'] = htmlspecialchars_decode($textFragmentParser->getParsedText(), ENT_QUOTES);
			}
		}

		return $tasks;
	}

	private function fillUserFieldsData(array $tasks, bool $setIsLoaded = false): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$taskUserFieldProvider = new TaskUserFieldProvider();

		foreach ($tasks as $id => $task)
		{
			$tasks[$id]['USER_FIELDS'] = $taskUserFieldProvider->getUserFields($task);
			$tasks[$id]['USER_FIELD_NAMES'] = array_column($tasks[$id]['USER_FIELDS'], 'FIELD_NAME');
			$tasks[$id]['ARE_USER_FIELDS_LOADED'] = $setIsLoaded;
		}

		return $tasks;
	}

	private function fillActionData(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		foreach ($tasks as $id => $data)
		{
			$request = [
				ActionDictionary::ACTION_TASK_READ => 'CAN_READ',
				ActionDictionary::ACTION_TASK_EDIT => 'CAN_UPDATE',
				ActionDictionary::ACTION_TASK_DEADLINE => 'CAN_UPDATE_DEADLINE',
				ActionDictionary::ACTION_TASK_CHANGE_DIRECTOR => 'CAN_UPDATE_CREATOR',
				ActionDictionary::ACTION_TASK_CHANGE_RESPONSIBLE => 'CAN_UPDATE_RESPONSIBLE',
				ActionDictionary::ACTION_TASK_CHANGE_ACCOMPLICES => 'CAN_UPDATE_ACCOMPLICES',
				ActionDictionary::ACTION_TASK_DELEGATE => 'CAN_DELEGATE',
				ActionDictionary::ACTION_TASK_RATE => 'CAN_UPDATE_MARK',
				ActionDictionary::ACTION_TASK_REMINDER => 'CAN_UPDATE_REMINDER',
				ActionDictionary::ACTION_TASK_ELAPSED_TIME => 'CAN_UPDATE_ELAPSED_TIME',
				ActionDictionary::ACTION_CHECKLIST_ADD => 'CAN_ADD_CHECKLIST',
				ActionDictionary::ACTION_CHECKLIST_EDIT => 'CAN_UPDATE_CHECKLIST',
				ActionDictionary::ACTION_TASK_REMOVE => 'CAN_REMOVE',
				ActionDictionary::ACTION_TASK_TIME_TRACKING => 'CAN_USE_TIMER',
				ActionDictionary::ACTION_TASK_START => 'CAN_START',
				ActionDictionary::ACTION_TASK_PAUSE => 'CAN_PAUSE',
				ActionDictionary::ACTION_TASK_COMPLETE => 'CAN_COMPLETE',
				ActionDictionary::ACTION_TASK_RENEW => 'CAN_RENEW',
				ActionDictionary::ACTION_TASK_APPROVE => 'CAN_APPROVE',
				ActionDictionary::ACTION_TASK_DISAPPROVE => 'CAN_DISAPPROVE',
				ActionDictionary::ACTION_TASK_DEFER => 'CAN_DEFER',
				ActionDictionary::ACTION_TASK_TAKE => 'CAN_TAKE',
				ActionDictionary::ACTION_TASK_CREATE => 'CAN_CREATE',
			];
			$taskModel = TaskModel::createFromId($id);
			$accessController = new TaskAccessController($this->userId);
			$rights = $accessController->batchCheck(array_map(fn(string $key) => $taskModel, $request), $taskModel);

			$tasks[$id]['ACTION'] = array_combine($request, $rights);
			$tasks[$id]['ACTION']['CAN_UPDATE_AUDITORS'] = $tasks[$id]['ACTION']['CAN_UPDATE'] ?? false;
		}

		return $tasks;
	}

	private function fillDodData(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$dodService = new DefinitionOfDoneService(User::getId());
		if (method_exists($dodService, 'areNecessary'))
		{
			return $this->fillMultiDodData($tasks);
		}

		return $this->fillSingleDodData($tasks);
	}

	private function fillSingleDodData(array $tasks): array
	{
		foreach ($tasks as $id => $task)
		{
			if ($task["PARENT_ID"] > 0)
			{
				continue;
			}

			$isDodNecessary = $this->isDodNecessary($task['ID'], $task['GROUP_ID']);
			if ($isDodNecessary)
			{
				$tasks[$id]['DOD'] = $this->getDodTypes($task['ID'], $task['GROUP_ID']);
			}

			$tasks[$id]['DOD']['IS_NECESSARY'] = $isDodNecessary;
		}

		return $tasks;
	}

	private function fillMultiDodData(array $tasks): array
	{
		$mapIds = [];
		foreach ($tasks as $task)
		{
			if ($task["PARENT_ID"] > 0)
			{
				continue;
			}

			$mapIds[$task['ID']] = $task['GROUP_ID'];
		}

		foreach ($this->areDodNecessary($mapIds) as $taskId => $isDodNecessary)
		{
			if ($isDodNecessary)
			{
				$tasks[$taskId]['DOD'] = $this->getDodTypes($taskId, $mapIds[$taskId]);
			}

			$tasks[$taskId]['DOD']['IS_NECESSARY'] = $isDodNecessary;
		}

		return $tasks;
	}

	private function fillShouldShowStage(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$preparedTasks = [];
		foreach ($tasks as $task)
		{
			if ($task['ID'] > 0 && $task['GROUP_ID'] > 0)
			{
				$preparedTasks[] = [
					'ID' => (int)$task['ID'],
					'GROUP_ID' => (int)$task['GROUP_ID'],
				];
			}
		}

		if (empty($preparedTasks))
		{
			return $tasks;
		}

		$scrumProvider = new ScrumProvider();
		$tasksWithKanbanStages = $scrumProvider->filterTasksWithKanbanStages($preparedTasks);

		foreach ($tasksWithKanbanStages as $taskId)
		{
			$tasks[$taskId]['SHOULD_SHOW_KANBAN_STAGES'] = true;
		}

		return $tasks;
	}

	private function fillDeadlineData(array $tasks): array
	{
		$parameterRepository = new InMemoryTaskParameterRepository();
		$deadlineProvider = new DeadlineProvider(new DeadlineChangeLogRepository());
		foreach ($tasks as $key => $task)
		{
			$taskId = (int)$task['ID'];

			// $task['ALLOWS_CHANGE_DATE_PLAN'] = $parameterRepository->allowsChangeDatePlan($taskId);
			$tasks[$key]['MAX_DEADLINE_CHANGE_DATE'] = $parameterRepository->maxDeadlineChangeDate($taskId);
			$tasks[$key]['MAX_DEADLINE_CHANGES'] = $parameterRepository->maxDeadlineChanges($taskId);
			$tasks[$key]['DEADLINE_CHANGES_COUNT'] = $deadlineProvider->getDeadlineChangeCount($this->userId, $taskId);
			$tasks[$key]['REQUIRE_DEADLINE_CHANGE_REASON'] = $parameterRepository->requireDeadlineChangeReason($taskId);
		}

		return $tasks;
	}

	private function isDodNecessary(int $taskId, int $groupId): bool
	{
		$userId = User::getId();
		if (!Group::canReadGroupTasks($userId, $groupId))
		{
			return false;
		}

		return (new DefinitionOfDoneService($userId))->isNecessary($groupId, $taskId);
	}

	private function areDodNecessary(array $mapIds): array
	{
		$userId = User::getId();

		return (new DefinitionOfDoneService($userId))->areNecessary($mapIds);
	}

	private function getDodTypes(int $taskId, int $groupId): array
	{
		$definitionOfDoneService = new DefinitionOfDoneService(User::getId());
		$dodTypes = $definitionOfDoneService->getTypes($groupId);
		$itemType = $definitionOfDoneService->getItemType($taskId);
		$activeTypeId = $itemType->isEmpty() ? $dodTypes[0]['id'] : $itemType->getId();

		return [
			'TYPES' => $dodTypes,
			'ACTIVE_TYPE_ID' => (int)$activeTypeId,
		];
	}

	private function fillViewsCount(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$contentIds = [];
		foreach ($tasks as $id => $data)
		{
			$contentIds[] = 'TASK-' . $id;
		}

		$contentViews = UserContentView::getViewData([
			'contentId' => $contentIds,
		]);

		foreach ($tasks as $id => $data)
		{
			$contentId = 'TASK-' . $id;
			if (!empty($contentViews[$contentId]))
			{
				$tasks[$id]['VIEWS_COUNT'] = (int)$contentViews[$contentId]['CNT'];
			}
			else
			{
				$tasks[$id]['VIEWS_COUNT'] = 0;
			}
		}

		return $tasks;
	}

	public function updateParentIdToTaskIds(
		int $parentId,
		?array $newSubTasks = [],
		?array $deletedSubTasks = []
	): array
	{
		Collection::normalizeArrayValuesByInt($newSubTasks, false);
		Collection::normalizeArrayValuesByInt($deletedSubTasks, false);

		$updatedNewSubTasks = [];
		$updatedDeletedSubTasks = [];

		(new \Bitrix\Tasks\Access\AccessCacheLoader())->preload($this->userId, [...$newSubTasks, ...$deletedSubTasks]);

		foreach ($newSubTasks as $taskId)
		{
			$handler = new Task($this->userId);
			try
			{
				if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_EDIT, $taskId))
				{
					$result = $handler->update($taskId, ['PARENT_ID' => $parentId]);
					if (!$result)
					{
						throw new TaskUpdateException($handler->getErrors());
					}
					$updatedNewSubTasks[] = (int)$taskId;
				}

			}
			catch (TaskUpdateException $e)
			{

			}
		}

		$this->recordRelationInteractions($updatedNewSubTasks, RelationKind::Subtask);

		if (!empty($updatedNewSubTasks))
		{
			$updatedNewSubTasksQuery = (new TaskQuery($this->userId))
				->setSelect($this->getSelect())
				->setWhere(['ID' => $updatedNewSubTasks])
			;

			$updatedNewSubTasksData = $this->getTasksByQuery($updatedNewSubTasksQuery);
		}
		else
		{
			$updatedNewSubTasksData = [];
		}

		foreach ($deletedSubTasks as $taskId)
		{
			$handler = new Task($this->userId);
			try
			{
				if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_EDIT, $taskId))
				{
					$result = $handler->update($taskId, ['PARENT_ID' => 0]);
					if (!$result)
					{
						throw new TaskUpdateException($handler->getErrors());
					}
					$updatedDeletedSubTasks[] = (int)$taskId;
				}
			}
			catch (TaskUpdateException $e)
			{
				// Handle exception if needed
			}
		}

		return [
			'updatedNewSubTasks' => $updatedNewSubTasksData,
			'updatedDeletedSubTasks' => $updatedDeletedSubTasks,
		];
	}

	public function updateRelatedTasks(
		int $taskId,
		?array $newRelatedTasks = [],
		?array $deletedRelatedTasks = []
	): array
	{
		Collection::normalizeArrayValuesByInt($newRelatedTasks, false);
		Collection::normalizeArrayValuesByInt($deletedRelatedTasks, false);

		$updatedNewRelatedTasks = [];
		$updatedDeletedRelatedTasks = [];
		$taskDependence = new \CTaskDependence();
		foreach ($newRelatedTasks as $relatedTaskId)
		{
			$relatedTaskId = (int)$relatedTaskId;
			if ($relatedTaskId > 0)
			{
				$result = $taskDependence->add([
					'TASK_ID' => $taskId,
					'DEPENDS_ON_ID' => $relatedTaskId,
				]);
				if ($result !== false)
				{
					$updatedNewRelatedTasks[] = $relatedTaskId;
				}
			}
		}

		$this->recordRelationInteractions($updatedNewRelatedTasks, RelationKind::Related);

		$updatedNewRelatedTasksData = [];

		if (!empty($updatedNewRelatedTasks) && is_array($updatedNewRelatedTasks))
		{
			$newTasksQuery = (new TaskQuery($this->userId))
				->setSelect($this->getSelect())
				->setWhere(['ID' => $updatedNewRelatedTasks])
			;
			$updatedNewRelatedTasksData = $this->getTasksByQuery($newTasksQuery);
		}

		foreach ($deletedRelatedTasks as $relatedTaskId)
		{
			$relatedTaskId = (int)$relatedTaskId;
			if ($relatedTaskId > 0)
			{
				$result = $taskDependence->delete($taskId, $relatedTaskId);
				if ($result !== false)
				{
					$updatedDeletedRelatedTasks[] = $relatedTaskId;
				}
			}
		}

		return [
			'updatedNewRelatedTasks' => $updatedNewRelatedTasksData,
			'updatedDeletedRelatedTasks' => $updatedDeletedRelatedTasks,
		];
	}

	private function getTasksByQuery(TaskQuery $query): array
	{
		try
		{
			$tasks = (new TaskList())->getList($query);
		}
		catch (TaskListException $exception)
		{
			return [];
		}

		return [
			'items' => $this->prepareItems($tasks),
			'users' => $this->getUsersData($tasks),
			'groups' => $this->getGroupsData($tasks),
		];
	}

	/**
	 * Prepares date fields of ISO-8601 format for base suitable format
	 */
	private function formatDateFieldsForInput(array $fields): array
	{
		$getUf = $this->isUfExist(array_keys($fields));
		$dateFields = $this->getDateFields($getUf);

		foreach ($dateFields as $fieldName => $fieldData)
		{
			if (
				isset($fields[$fieldName])
				&& ($date = $fields[$fieldName])
				&& is_string($date)
			)
			{
				$timestamp = strtotime($date);
				if ($timestamp !== false)
				{
					$timestamp += \CTimeZone::GetOffset() - DateTime::createFromTimestamp($timestamp)->getSecondGmt();
					$fields[$fieldName] = ConvertTimeStamp($timestamp, 'FULL');
				}
			}
		}

		return $fields;
	}

	/**
	 * Prepares date fields for output in ISO-8610 format
	 *
	 * @param array $tasks
	 * @return array
	 */
	private function formatDateFieldsForOutput(array $tasks): array
	{
		if (empty($tasks))
		{
			return $tasks;
		}

		static $dateFields;

		if (!$dateFields)
		{
			$dateFields = $this->getDateFields($this->isUfExist(array_keys(array_values($tasks)[0])));
		}

		$localOffset = (new \DateTime())->getOffset();
		$userOffset = \CTimeZone::GetOffset(null, true);
		$offset = $localOffset + $userOffset;
		$newOffset = ($offset >= 0 ? '+' : '') . UI::formatTimeAmount($offset, 'HH:MI');

		foreach ($dateFields as $fieldName => $fieldData)
		{
			foreach ($tasks as $id => $task)
			{
				if (
					isset($task[$fieldName])
					&& ($field = $task[$fieldName])
				)
				{
					if (is_array($field))
					{
						foreach ($field as $key => $value)
						{
							if ($date = new DateTime($value))
							{
								$tasks[$id][$fieldName][$key] = mb_substr($date->format('c'), 0, -6) . $newOffset;
							}
						}
					}
					elseif ($date = new DateTime($field))
					{
						$tasks[$id][$fieldName] = mb_substr($date->format('c'), 0, -6) . $newOffset;
					}
				}
			}
		}

		return $tasks;
	}

	private function getDateFields(bool $getUf): array
	{
		return array_filter(
			\CTasks::getFieldsInfo($getUf),
			static fn($item) => ($item['type'] === 'datetime'),
		);
	}

	private function isUfExist(array $fields): bool
	{
		foreach ($fields as $field)
		{
			if (mb_strpos($field, 'UF_') === 0)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array $tasks
	 * @return TaskDto[]
	 */
	private function prepareItems(array $tasks): array
	{
		$prepared = array_map(
			static function(array $task) {
				$maxDeadlineChangeTimestamp = $task['MAX_DEADLINE_CHANGE_DATE']?->getTimestamp();

				return TaskDto::make([
					'id' => $task['ID'],
					'name' => $task['TITLE'],
					'description' => htmlspecialchars_decode($task['DESCRIPTION'], ENT_QUOTES),
					'parsedDescription' => $task['PARSED_DESCRIPTION'],
					'groupId' => $task['GROUP_ID'],
					'flowId' => $task['FLOW_ID'] ?? 0,
					'timeElapsed' => $task['TIME_SPENT_IN_LOGS'] + $task['TIMER_RUN_TIME'],
					'timeEstimate' => $task['TIME_ESTIMATE'],
					'newCommentsCount' => $task['NEW_COMMENTS_COUNT'],
					'viewsCount' => $task['VIEWS_COUNT'] ?? 0,
					'resultsCount' => $task['RESULTS_COUNT'],
					'parentId' => $task['PARENT_ID'] ?? 0,

					'status' => $task['STATUS'],
					'subStatus' => $task['SUB_STATUS'],
					'priority' => $task['PRIORITY'],
					'mark' => $task['MARK'] ?? null,
					'chatId' => $task['CHAT_ID'] ?? 0,

					'creator' => $task['CREATED_BY'],
					'responsible' => $task['RESPONSIBLE_ID'],
					'accomplices' => is_array($task['ACCOMPLICES'])
						? array_map('intval', $task['ACCOMPLICES'])
						: [],
					'auditors' => is_array($task['AUDITORS'])
						? array_map('intval', $task['AUDITORS'])
						: [],

					// 'relatedTasks' => $task['RELATED_TASKS'] ?? [],
					// 'subTasks' => $task['SUB_TASKS'] ?? [],

					'crm' => $task['CRM'] ?? [],
					'tags' => $task['TAGS'] ?? [],
					'files' => $task['FILES'] ?? [],

					'isMuted' => ($task['IS_MUTED'] === 'Y'),
					'isPinned' => ($task['IS_PINNED'] === 'Y'),
					'isPinnedInGroup' => ($task['IS_PINNED_IN_GROUP'] === 'Y'),
					'isInFavorites' => ($task['FAVORITE'] === 'Y'),
					'isResultRequired' => ($task['TASK_REQUIRE_RESULT'] === 'Y'),
					'isResultExists' => ($task['TASK_HAS_RESULT'] === 'Y'),
					'isOpenResultExists' => ($task['TASK_HAS_OPEN_RESULT'] === 'Y'),
					'isMatchWorkTime' => ($task['MATCH_WORK_TIME'] === 'Y'),
					'allowChangeDeadline' => ($task['ALLOW_CHANGE_DEADLINE'] === 'Y'),
					'maxDeadlineChangeDate' => $maxDeadlineChangeTimestamp ? $maxDeadlineChangeTimestamp * 1000 : null,
					'deadlineChangesLeft' => is_numeric($task['MAX_DEADLINE_CHANGES']) && is_numeric($task['DEADLINE_CHANGES_COUNT'])
						? max(0, (int)$task['MAX_DEADLINE_CHANGES'] - (int)$task['DEADLINE_CHANGES_COUNT'])
						: null,
					'requireDeadlineChangeReason' => ($task['REQUIRE_DEADLINE_CHANGE_REASON'] ?? false),
					'allowTimeTracking' => ($task['ALLOW_TIME_TRACKING'] === 'Y'),
					'allowTaskControl' => ($task['TASK_CONTROL'] === 'Y'),
					'isTimerRunningForCurrentUser' => ($task['TIMER_IS_RUNNING_FOR_CURRENT_USER'] === 'Y'),

					'deadline' => strtotime($task['DEADLINE']) ?: null,
					'activityDate' => strtotime($task['ACTIVITY_DATE']) ?: null,
					'updateDate' => strtotime($task['UPDATE_DATE']) ?: null,
					'startDatePlan' => strtotime($task['START_DATE_PLAN']) ?: null,
					'endDatePlan' => strtotime($task['END_DATE_PLAN']) ?: null,
					'startDate' => strtotime($task['DATE_START']) ?: null,
					'endDate' => strtotime($task['CLOSED_DATE']) ?: null,
					'createdDate' => strtotime($task['CREATED_DATE']) ?: null,

					'checklist' => $task['CHECKLIST'] ?? null,
					'checklistDetails' => $task['CHECKLIST_DETAILS'] ?? null,
					'counter' => $task['COUNTER'] ?? null,

					'actions' => $task['ACTION'] ?? [],

					'isDodNecessary' => $task['DOD']['IS_NECESSARY'],
					'dodTypes' => $task['DOD']['TYPES'] ?? [],
					'activeDodTypeId' => $task['DOD']['ACTIVE_TYPE_ID'] ?? [],

					'areUserFieldsLoaded' => $task['ARE_USER_FIELDS_LOADED'] ?? false,
					'userFields' => $task['USER_FIELDS'] ?? [],
					'userFieldNames' => $task['USER_FIELD_NAMES'] ?? [],
					'shouldShowKanbanStages' => $task['SHOULD_SHOW_KANBAN_STAGES'] ?? false,
				]);
			},
			$tasks,
		);

		return array_values($prepared);
	}

	private function getUsersData(array $tasks): array
	{
		$userIds = [];

		foreach ($tasks as $task)
		{
			$userIds[] = [
				($task['CREATED_BY'] ?? 0),
				($task['RESPONSIBLE_ID'] ?? 0),
				...($task['ACCOMPLICES'] ?? []),
				...($task['AUDITORS'] ?? []),
			];
		}

		if (!empty($userIds))
		{
			$userIds = array_merge(...$userIds);
		}

		$userIds[] = $this->userId;

		$ownerId = (int)$this->searchParams->ownerId;
		if (
			!in_array($ownerId, array_map('intval', $userIds), true)
			&& $this->canViewOwnerProfile()
		)
		{
			$userIds[] = $ownerId;
		}

		return UserRepository::getByIds($userIds);
	}

	private function canViewOwnerProfile(): bool
	{
		$ownerId = $this->searchParams->ownerId;
		if ($ownerId <= 0 || $ownerId === $this->userId)
		{
			return true;
		}

		return Loader::includeModule('socialnetwork')
			&& \CSocNetUser::CanProfileView($this->userId, $ownerId);
	}

	private function getGroupsData(array $tasks, ?int $projectId = null): array
	{
		if (!empty($tasks))
		{
			$groupIds = array_column($tasks, 'GROUP_ID');

			return GroupProvider::loadByIds($groupIds);
		}

		if ($projectId && SocialNetwork\Group::canReadGroupTasks($this->userId, $projectId))
		{
			return GroupProvider::loadByIds([$projectId]);
		}

		return [];
	}

	private function getFlowsData(array $tasks): array
	{
		$flowIds = array_column($tasks, 'FLOW_ID');
		$flowIds = array_unique(array_filter(array_map('intval', $flowIds)));
		if (empty($flowIds))
		{
			return [];
		}

		return (new FlowProvider($this->userId))->getFlowsById($flowIds);
	}

	private function getReactionsVoteSignToken(int $taskId): array
	{
		return ReactionProvider::getReactionsVoteSignToken('TASK', $taskId);
	}

	private function getReactionsData(int $taskId): array
	{
		return ReactionProvider::getReactionsData('TASK', $taskId);
	}

	private function getReactionsTemplate(): array
	{
		return ReactionProvider::getReactionsTemplate($this->userId);
	}

	private function filterAllowedFields(array $fields): array
	{
		return array_intersect_key(
			$fields,
			array_flip([
				'TITLE',
				'DESCRIPTION',
				'DEADLINE',
				'GROUP_ID',
				'FLOW_ID',
				'PARENT_ID',
				'PRIORITY',
				'CREATED_BY',
				'RESPONSIBLE_ID',
				'ACCOMPLICES',
				'AUDITORS',
				'UPLOADED_FILES',
				'STAGE_ID',
				'CRM',
				'START_DATE_PLAN',
				'END_DATE_PLAN',
				'TIME_ESTIMATE',
				'TAGS',
				'MARK',
				'MATCH_WORK_TIME',
				'ALLOW_CHANGE_DEADLINE',
				'ALLOW_TIME_TRACKING',
				'TASK_CONTROL',
				'SE_PARAMETER',
				'CHECKLIST',
				'IM_CHAT_ID',
				'IM_MESSAGE_ID',
				'USER_FIELDS',
				Disk\UserField::getMainSysUFCode(),
				Mail\UserField::getMainSysUFCode(),
			]),
		);
	}

	private function processFiles(array $fields = [], int $taskId = 0): array
	{
		$filesUfCode = Disk\UserField::getMainSysUFCode();

		if (!isset($fields[$filesUfCode]) || !is_array($fields[$filesUfCode]))
		{
			return $fields;
		}

		$prevFileIds = $this->getTaskFileIds($taskId);
		$prevFilesCount = count($prevFileIds);
		$nextFileIds = $fields[$filesUfCode];
		$nextFilesCount = count($nextFileIds);

		// process removed files
		if ($nextFilesCount < $prevFilesCount)
		{
			return $fields;
		}

		// process new disk files
		foreach ($nextFileIds as $nextFileId)
		{
			if (str_starts_with($nextFileId, 'n'))
			{
				return $fields;
			}
		}

		// files attached via uploader will be processed in background
		unset($fields[$filesUfCode]);

		return $fields;
	}

	private function processUploadedFiles(array $fields = [], int $taskId = 0): array
	{
		$filesUfCode = Disk\UserField::getMainSysUFCode();

		if (isset($fields[$filesUfCode]) && $fields[$filesUfCode] === '')
		{
			$fields[$filesUfCode] = [];
		}

		if (empty($fields['UPLOADED_FILES']) || !is_array($fields['UPLOADED_FILES']))
		{
			unset($fields['UPLOADED_FILES']);

			return $fields;
		}

		if (!is_array($fields[$filesUfCode]))
		{
			$fields[$filesUfCode] = [];
		}

		$uploadedFileIds = $this->uploadFiles($taskId, $fields['UPLOADED_FILES']);
		if (empty($uploadedFileIds))
		{
			return $fields;
		}

		foreach ($uploadedFileIds as $attachmentId)
		{
			$fields[$filesUfCode][] = $attachmentId;
		}

		return $fields;
	}

	private function processCrmElements(array $fields): array
	{
		if (
			!array_key_exists('CRM', $fields)
			|| !Loader::includeModule('crm')
		)
		{
			return $fields;
		}

		$crmUfCode = CRM\UserField::getMainSysUFCode();
		if (!is_array($fields[$crmUfCode] ?? null))
		{
			$fields[$crmUfCode] = [];
		}

		if (!is_array($fields['CRM']) || empty($fields['CRM']))
		{
			return $fields;
		}

		foreach ($fields['CRM'] as $item)
		{
			$entityTypeName = $item['type'];
			$entityId = $item['id'];

			if ($entityTypeName === DynamicMultipleProvider::DYNAMIC_MULTIPLE_ID)
			{
				[$entityTypeId, $entityId] = DynamicMultipleProvider::parseId($entityId);
				$entityTypeAbbr = \CCrmOwnerTypeAbbr::ResolveByTypeID($entityTypeId);
			}
			else
			{
				$entityTypeAbbr = \CCrmOwnerTypeAbbr::ResolveByTypeName($entityTypeName);
			}

			if ($entityTypeAbbr)
			{
				$fields[$crmUfCode][] = "{$entityTypeAbbr}_{$entityId}";
			}
		}

		return $fields;
	}

	private function normalizeDescriptionUploadedFiles(array $fields): array
	{
		if (!isset($fields['DESCRIPTION']) || !is_string($fields['DESCRIPTION'])) {
			return $fields;
		}

		$uploadedFiles = $fields['UPLOADED_FILES'] ?? [];
		$webdavFiles = $fields['UF_TASK_WEBDAV_FILES'] ?? [];

		if (empty($uploadedFiles) || empty($webdavFiles) || count($uploadedFiles) !== count($webdavFiles)) {
			return $fields;
		}

		$replacementMap = [];
		foreach ($uploadedFiles as $index => $uploadedFile) {
			if (isset($webdavFiles[$index])) {
				$replacementMap[$uploadedFile] = $webdavFiles[$index];
			}
		}

		$fields['DESCRIPTION'] = str_replace(
			array_keys($replacementMap),
			array_values($replacementMap),
			$fields['DESCRIPTION']
		);

		return $fields;
	}

	private function processUserFields(array $fields): array
	{
		if (!is_array($fields['USER_FIELDS'] ?? null))
		{
			return $fields;
		}

		foreach ($fields['USER_FIELDS'] as $name => $data)
		{
			if (!str_starts_with($name, 'UF_AUTO_'))
			{
				continue;
			}

			$value = $data['value'];

			if (Type::tryFrom($data['type']) === Type::DateTime)
			{
				$isMultiple = is_array($value);
				$value = ($isMultiple ? $value : [$value]);

				foreach ($value as $key => $val)
				{
					if ($val === '')
					{
						continue;
					}

					$timestamp = (int)$val;
					$timestamp += \CTimeZone::GetOffset() - DateTime::createFromTimestamp($timestamp)->getSecondGmt();

					$value[$key] = ConvertTimeStamp($timestamp, 'FULL');
				}

				$value = ($isMultiple ? $value : $value[0]);
			}

			$fields[$name] = $value;
		}

		unset($fields['USER_FIELDS']);

		return $fields;
	}

	private function processScenario(array $fields): array
	{
		/** @see Scenario::Mobile */
		$fields['SCENARIO_NAME'] = ['mobile'];

		if (!empty($fields[CRM\UserField::getMainSysUFCode()]))
		{
			/** @see Scenario::Crm */
			$fields['SCENARIO_NAME'][] = 'crm';
		}

		return $fields;
	}

	private function updateStage(\CTaskItem $task, int $stageId): void
	{
		$taskId = $task->getId();

		if (!$taskId || !$stageId)
		{
			return;
		}

		$stage = StagesTable::getList([
			'select' => ['ID', 'ENTITY_ID', 'ENTITY_TYPE'],
			'filter' => ['ID' => $stageId],
		])->fetch();

		if (!$stage)
		{
			return;
		}

		if ($stage['ENTITY_TYPE'] === StagesTable::WORK_MODE_GROUP)
		{
			$task->update(['STAGE_ID' => $stageId]);
		}
		else if ($stage['ENTITY_TYPE'] === StagesTable::WORK_MODE_USER)
		{
			$taskStage = TaskStageTable::getList([
				'filter' => [
					'TASK_ID' => $taskId,
					'=STAGE.ENTITY_TYPE' => StagesTable::WORK_MODE_USER,
					'STAGE.ENTITY_ID' => $stage['ENTITY_ID'],
				],
			]);
			try
			{
				while ($row = $taskStage->fetch())
				{
					if ((int)$row['STAGE_ID'] !== $stageId)
					{
						if (FormV2Feature::isOn('move'))
						{
							(new MoveTaskCommand(
								relationId: (int)$row['ID'],
								stageId: $stageId
							))->run();
						}
						else
						{
							TaskStageTable::update($row['ID'], ['STAGE_ID' => $stageId]);
						}
					}
				}
			}
			catch (\Exception $exception)
			{
				LogFacade::logThrowable($exception);
			}
		}
	}

	/**
	 * @param array $fields
	 * @return int
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function add(array $fields): int
	{
		$fields = $this->filterAllowedFields($fields);
		if ($this->hasFlowTaskCreationRestrictions($fields))
		{
			throw new TaskAddException('Tariff restrictions', 1);
		}
		$fields = $this->formatDateFieldsForInput($fields);
		$fields = $this->processUploadedFiles($fields);
		$fields = $this->processCrmElements($fields);
		$fields = $this->processUserFields($fields);
		$fields = $this->processScenario($fields);
		$fields = $this->processMembers($fields);

		$stageId = ($fields['STAGE_ID'] ?? 0);
		unset($fields['STAGE_ID']);

		$task = \CTaskItem::add($fields, $this->userId, ['CLONE_DISK_FILE_ATTACHMENT' => true]);

		$this->updateStage($task, $stageId);
		$this->saveChecklist($task, $fields);

		// Mobile UI is a legitimate `ui` origin; the legacy CTasks path underneath
		// stays `system`, so there is exactly one record.
		$this->recordInteraction($task->getId(), EventType::Create);

		return $task->getId();
	}

	private function recordInteraction(
		int $taskId,
		EventType $eventType,
		?RelationKind $relationKind = null,
	): void
	{
		try
		{
			(new RecordInteractionCommand(
				userId: (int)$this->userId,
				taskId: $taskId,
				eventType: $eventType,
				relationKind: $relationKind,
				origin: InteractionOrigin::Ui,
			))->run();
		}
		catch (\Throwable)
		{
			// Ranking capture is best-effort and must never break create/update.
		}
	}

	/**
	 * Targets = the tasks the user picked in the mobile link dialog, same as on web.
	 *
	 * @param int[] $taskIds
	 */
	private function recordRelationInteractions(array $taskIds, RelationKind $relationKind): void
	{
		foreach ($taskIds as $taskId)
		{
			$this->recordInteraction((int)$taskId, EventType::Relation, $relationKind);
		}
	}

	private function getParentId(int $taskId): int
	{
		$parentIds = Container::getInstance()->getParentService()->getParentIds([$taskId]);

		return (int)($parentIds[$taskId] ?? 0);
	}

	private function hasFlowTaskCreationRestrictions(array $fields): bool
	{
		$flowId = (int)($fields['FLOW_ID'] ?? 0);
		if (!$flowId)
		{
			return false;
		}

		return TariffPlanRestrictionProvider::isFlowRestricted();
	}

	private function processMembers(array $fields): array
	{
		$auditors = array_map('intval', $fields['AUDITORS'] ?? []);
		$accomplices = array_map('intval', $fields['ACCOMPLICES'] ?? []);

		$checklistItems = $fields['CHECKLIST'] ?? [];
		$findByRole = fn(array $members, string $role) => array_keys(
			array_filter($members, fn($member) => $member['TYPE'] === $role)
		);

		foreach ($checklistItems as $item)
		{
			$members = $item['MEMBERS'] ?? [];
			$auditors = array_merge(
				$auditors,
				$findByRole($members, RoleDictionary::ROLE_AUDITOR)
			);
			$accomplices = array_merge(
				$accomplices,
				$findByRole($members, RoleDictionary::ROLE_ACCOMPLICE)
			);
		}

		$fields['AUDITORS'] = array_unique($auditors);
		$fields['ACCOMPLICES'] = array_unique($accomplices);

		return $fields;
	}

	private function saveChecklist(\CTaskItem $task, array $fields): void
	{
		$taskId = $task->getId();
		if ($taskId && is_array($fields['CHECKLIST']))
		{
			$userId = CurrentUser::get()->getId();
			$items = $fields['CHECKLIST'];

			if (!TaskAccessController::can($userId, ActionDictionary::ACTION_CHECKLIST_SAVE, $taskId, $items))
			{
				return;
			}

			foreach ($items as $id => $item)
			{
				$item['ID'] = ((int)($item['ID'] ?? null) === 0 ? null : (int)$item['ID']);

				$item['IS_COMPLETE'] = (
					($item['IS_COMPLETE'] === true)
					|| ((int)$item['IS_COMPLETE'] > 0)
				);
				$item['IS_IMPORTANT'] = (
					($item['IS_IMPORTANT'] === true)
					|| ((int)$item['IS_IMPORTANT'] > 0)
				);

				$items[$item['NODE_ID']] = $item;

				unset($items[$id]);
			}

			TaskCheckListFacade::merge($taskId, $this->userId, $items, [
				'context' => CheckListFacade::TASK_ADD_CONTEXT,
			]);
		}
	}

	private function getTaskFileIds(int $taskId): array
	{
		return TaskObject::wakeUpObject(['ID' => $taskId])->fillUtsData()?->getUfTaskWebdavFiles() ?? [];
	}

	/**
	 * @param int $taskId
	 * @param array $fields
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function update(int $taskId, array $fields): bool
	{
		$fields = $this->filterAllowedFields($fields);
		$fields = $this->formatDateFieldsForInput($fields);
		$fields = $this->processUploadedFiles($fields, $taskId);
		$fields = $this->processFiles($fields, $taskId);
		$fields = $this->processCrmElements($fields);
		$fields = $this->processUserFields($fields);
		$fields = $this->normalizeDescriptionUploadedFiles($fields);

		if (!empty($fields))
		{
			$parentId = (int)($fields['PARENT_ID'] ?? 0);
			$previousParentId = ($parentId > 0 ? $this->getParentId($taskId) : 0);

			$task = new \CTaskItem($taskId, $this->userId);
			$task->update($fields);

			$this->recordInteraction($taskId, EventType::Update);

			// PARENT_ID comes with the whole field set, so only a changed value means
			// the user has just picked that parent.
			if ($parentId > 0 && $parentId !== $previousParentId)
			{
				$this->recordInteraction($parentId, EventType::Relation, RelationKind::Parent);
			}
		}

		return true;
	}

	/**
	 * @param int $taskId
	 * @param string $fileId
	 * @return ?DiskFileDto
	 * @throws CTaskAssertException
	 * @throws TaskUpdateException
	 */
	public function attachUploadedFiles(int $taskId, string $fileId): ?DiskFileDto
	{
		$prevFileIds = $this->getTaskFileIds($taskId);
		$uploadedFileIds = $this->uploadFiles($taskId, [$fileId]);
		$result = $this->attachFiles($taskId, $uploadedFileIds);
		if (!$result?->isSuccess())
		{
			return null;
		}

		$nextFileIds = $this->getTaskFileIds($taskId);
		$diffFiles = array_diff($nextFileIds, $prevFileIds);
		$newFileId = reset($diffFiles);

		if (!empty($newFileId))
		{
			$diskAttachment = (new DiskFileProvider())->getDiskFileAttachments([$newFileId]);

			if (!empty($diskAttachment[$newFileId]))
			{
				return DiskFileDto::make($diskAttachment[$newFileId]);
			}

		}

		return null;
	}

	public function attachFiles(int $taskId, array $fileIds): ?Result
	{
		if (empty($fileIds) || !$taskId)
		{
			return null;
		}


		if (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_ATTACH_FILE, $taskId))
		{
			return null;
		}

		return (new AttachFilesCommand(
			taskId: $taskId,
			userId: $this->userId,
			fileIds: $fileIds,
			origin: InteractionOrigin::Ui,
		))->run();
	}

	public function detachFiles(int $taskId, array $fileIds): ?Result
	{
		if (empty($fileIds) || !$taskId)
		{
			return null;
		}

		$diskFileRepository = Container::getInstance()->getDiskFileRepository();
		$attachments = $diskFileRepository->getByIds($fileIds);
		if (!TaskAccessController::can(
			$this->userId,
			ActionDictionary::ACTION_TASK_DETACH_FILE,
			$taskId,
			[
				'attachments' => $attachments->toArray(),
				'attachmentsCreatedByMap' => $diskFileRepository->getOwnerIdsByFileIds($fileIds, $taskId),
			]
		))
		{
			return null;
		}

		return (new DetachFilesCommand(
			taskId: $taskId,
			userId: $this->userId,
			fileIds: $fileIds,
			origin: InteractionOrigin::Ui,
		))->run();
	}

	public function uploadFiles(int $taskId, array $files): array
	{
		$controller = new TaskController(['taskId' => $taskId]);
		$uploader = new Uploader($controller);
		$pendingFiles = $uploader->getPendingFiles($files);
		$uploadedFileIds = [];

		foreach ($pendingFiles->getFileIds() as $fileId)
		{
			$addingResult = Disk::addFile($fileId);
			if ($addingResult->isSuccess())
			{
				$uploadedFileIds[$fileId] = $addingResult->getData()['ATTACHMENT_ID'];
			}
		}

		$pendingFiles->makePersistent();

		return $uploadedFileIds;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function remove(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->delete();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function follow(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->startWatch();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function unfollow(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->stopWatch();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 */
	public function startTimer(int $taskId): bool
	{
		$timer = \CTaskTimerManager::getInstance($this->userId);

		return ($timer->start($taskId) !== false);
	}

	public function addAuditors(int $taskId, array $auditorIds): bool
	{
		if (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_ADD_AUDITORS, $taskId, $auditorIds))
		{
			return false;
		}

		$config = new UpdateConfig(
			userId: $this->userId,
			useConsistency: true,
		);

		$result = (new AddAuditorsCommand(
			taskId: $taskId,
			auditorIds: $auditorIds,
			config: $config,
		))->run();

		return $result->isSuccess();
	}

	public function deleteAuditors(int $taskId, array $auditorIds): bool
	{
		if (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_EDIT, $taskId))
		{
			return false;
		}

		$config = new UpdateConfig(
			userId: $this->userId,
			useConsistency: true,
		);

		$result = (new DeleteAuditorsCommand(
			taskId: $taskId,
			auditorIds: $auditorIds,
			config: $config,
		))->run();

		return $result->isSuccess();
	}

	/**
	 * @param int $taskId
	 * @return bool
	 */
	public function pauseTimer(int $taskId): bool
	{
		$timer = \CTaskTimerManager::getInstance($this->userId);

		return ($timer->stop($taskId) !== false);
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function start(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->startExecution();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function take(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->takeExecution();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function pause(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->pauseExecution();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function complete(int $taskId): bool
	{
		$creator = TaskObject::wakeUpObject(['ID' => $taskId])->fillCreator();
		if (!$creator)
		{
			return false;
		}

		if (
			$creator->getId() === $this->userId
			|| UserModel::createFromId($this->userId)->isAdmin()
			|| !ResultManager::requireResult($taskId)
			|| (
				($lastResult = ResultManager::getLastResult($taskId))
				&& (int)$lastResult['STATUS'] === ResultTable::STATUS_OPENED
			)
		)
		{
			$task = new \CTaskItem($taskId, $this->userId);
			$task->complete();

			return true;
		}

		return false;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function renew(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->renew();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function defer(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->defer();

		return true;
	}

	/**
	 * @param int $taskId
	 * @param int $userId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function delegate(int $taskId, int $userId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->delegate($userId);

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function approve(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->approve();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws CTaskAssertException
	 * @throws TasksException
	 */
	public function disapprove(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$task->disapprove();

		return true;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws \Exception
	 */
	public function ping(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		$taskData = $task->getData(false);

		if ($taskData)
		{
			Container::getInstance()->get(PingActionInterface::class)->execute($taskId, $this->userId, $taskData);
			\CTaskNotifications::sendPingStatusMessage($taskData, $this->userId);

			return true;
		}

		return false;
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function pin(int $taskId, ?int $groupId = null): bool
	{
		$option = $groupId ? UserOption\Option::PINNED_IN_GROUP : UserOption\Option::PINNED;
		$result = UserOption::add($taskId, $this->userId, $option);

		return $result->isSuccess();
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function unpin(int $taskId, ?int $groupId = null): bool
	{
		$option = $groupId ? UserOption\Option::PINNED_IN_GROUP : UserOption\Option::PINNED;
		$result = UserOption::delete($taskId, $this->userId, $option);

		return $result->isSuccess();
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function mute(int $taskId): bool
	{
		$result = UserOption::add($taskId, $this->userId, UserOption\Option::MUTED);

		return $result->isSuccess();
	}

	/**
	 * @param int $taskId
	 * @return bool
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function unmute(int $taskId): bool
	{
		$result = UserOption::delete($taskId, $this->userId, UserOption\Option::MUTED);

		return $result->isSuccess();
	}

	public function read(int $taskId): bool
	{
		$task = new \CTaskItem($taskId, $this->userId);
		if ($task->checkCanRead())
		{
			ViewedTable::set($taskId, $this->userId);

			// TODO: Replace after release with normal dependency.
			if (class_exists('\Bitrix\Tasks\V2\Public\Command\Task\ReadTaskMessagesCommand'))
			{
				$command = new ReadTaskMessagesCommand($taskId, $this->userId);
				$command->run();
			}

			return true;
		}

		return false;
	}
}
