<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
	die();
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2025 Bitrix
 */

use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Entity\Query;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\Grid\Actions;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\Tasks\Access;
use Bitrix\Tasks\Flow\FlowFeature;
use Bitrix\Tasks\Helper\Filter;
use Bitrix\Tasks\Helper\FilterRegistry;
use Bitrix\Tasks\Helper\Grid;
use Bitrix\Tasks\Integration\CRM;
use Bitrix\Tasks\Integration\Disk\Connector\Task as ConnectorTask;
use Bitrix\Tasks\Integration\IMBot;
use Bitrix\Tasks\Integration\Mail;
use Bitrix\Tasks\Integration\Replica;
use Bitrix\Tasks\Integration\SocialNetwork;
use Bitrix\Tasks\Integration\Socialnetwork\Context\Context;
use Bitrix\Tasks\Internals\Counter;
use Bitrix\Tasks\Internals\Task\LabelTable;
use Bitrix\Tasks\Internals\Task\MemberTable;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\Internals\UserOption;
use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Manager;
use Bitrix\Tasks\Grid\Task;
use Bitrix\Tasks\Onboarding\DI\OnboardingContainer;
use Bitrix\Tasks\Promotion\TasksNewCard;
use Bitrix\Tasks\Promotion\TasksNewChatButton;
use Bitrix\Tasks\Service\Export\CheckListExportService;
use Bitrix\Tasks\TourGuide;
use Bitrix\Tasks\Ui;
use Bitrix\Tasks\Ui\Controls\Column;
use Bitrix\Tasks\Util\Error\Collection;
use Bitrix\Tasks\Util\Restriction\Bitrix24Restriction\Limit\ProjectLimit;
use Bitrix\Tasks\Util\User;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Helper\Analytics;
use Bitrix\Tasks\Integration\Extranet;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Integration\Socialnetwork\Service\FeatureService;
use Bitrix\Tasks\V2\Internal\Repository\GanttLinkRepositoryInterface;

Loc::loadMessages(__FILE__);

CBitrixComponent::includeComponentClass("bitrix:tasks.base");

class TasksTaskListComponent extends TasksBaseComponent
	implements \Bitrix\Main\Errorable, \Bitrix\Main\Engine\Contract\Controllerable
{
	private const STORAGE_KEY = 'TASK_LIST_PAGING';
	private const DEFAULT_EXPORT_STEP = 100;

	private const USER_DATA_CHUNK_SIZE = 300;

	private const STAGE_DATA_CHUNK_SIZE = 500;

	/** Grid column code => row field holding its member ids. */
	private const MEMBER_COLUMN_FIELDS = ['A' => 'ACCOMPLICES', 'U' => 'AUDITORS'];

	/** @var Filter */
	protected $filter;
	/** @var Grid */
	protected $grid;

	protected $exportAs = false;
	protected bool $exportAllColumns = false;
	protected int $exportStep = self::DEFAULT_EXPORT_STEP;
	protected $getChildRowsAction = false;
	protected $pageSizes = array(
		array("NAME" => "5", "VALUE" => "5"),
		array("NAME" => "10", "VALUE" => "10"),
		array("NAME" => "20", "VALUE" => "20"),
		array("NAME" => "50", "VALUE" => "50"),
		array("NAME" => "100", "VALUE" => "100"),
		//Temporary limited by 100
		//array("NAME" => "200", "VALUE" => "200"),
	);
	protected $listParameters = array();

	/** @var \Bitrix\Tasks\Util\Error\Collection */
	protected $errorCollection;

	public function configureActions()
	{
		if (!\Bitrix\Main\Loader::includeModule('tasks'))
		{
			return [];
		}

		return [
			'getMemberList' => [
				'+prefilters' => [
					new \Bitrix\Tasks\Action\Filter\BooleanFilter(),
				],
			],
			'getTotalCount' => [
				'+prefilters' => [
					new \Bitrix\Tasks\Action\Filter\BooleanFilter(),
				],
			],
			'getGridRows' => [
				'+prefilters' => [
					new \Bitrix\Tasks\Action\Filter\BooleanFilter(),
				],
			],
			'getNearTasks' => [
				'+prefilters' => [
					new \Bitrix\Tasks\Action\Filter\BooleanFilter(),
				],
			],
			'sortTask' => [
				'+prefilters' => [
					new \Bitrix\Tasks\Action\Filter\BooleanFilter(),
				],
			],
			'pin' => [
				'+prefilters' => [
					new \Bitrix\Tasks\Action\Filter\BooleanFilter(),
				],
			],
			'unpin' => [
				'+prefilters' => [
					new \Bitrix\Tasks\Action\Filter\BooleanFilter(),
				],
			],
		];
	}

	public function __construct($component = null)
	{
		parent::__construct($component);
		$this->init();
	}

	protected function init()
	{
		if (!\Bitrix\Main\Loader::includeModule('tasks'))
		{
			return null;
		}

		$this->setUserId();
		$this->setPromoParams();

		$this->errorCollection = new \Bitrix\Tasks\Util\Error\Collection();
	}

	private function setPromoParams(): void
	{
		$inviteToMobileService = OnboardingContainer::getInstance()->getInviteToMobileService();

		$needToShowInviteToMobile = $inviteToMobileService->needToShow((int)$this->userId);
		$this->arResult['needToShowInviteToMobile'] = $needToShowInviteToMobile;

		if ($needToShowInviteToMobile)
		{
			$this->arResult['inviteToMobileLink'] = $inviteToMobileService->getInviteLink((int)$this->userId);
		}
	}

	public function executeComponent()
	{
		$result = parent::executeComponent();

		if ($this->exportAs === 'EXCEL')
		{
			if (!$this->errors->checkNoFatals())
			{
				$errors = $this->errors?->toArray() ?? [];
				$errors = array_merge($errors, ['userId' => $this->userId]);

				Container::getInstance()
					->getLogger()
					->logWarning($errors);

				$this->handleAnalytics();

				return $result;
			}

			unset($this->listParameters['filter']['ONLY_ROOT_TASKS']);
			$totalCount = Manager\Task::getCount(
				$this->listParameters['filter'],
				$this->arParams['PROVIDER_PARAMETERS']
			);

			$result = [
				'PROCESSED_ITEMS' => count($this->arResult['LIST']),
				'TOTAL_ITEMS' => $totalCount,
				'LAST_EXPORTED_ID' => 0,
			];

			$lastExportedItem = end($this->arResult['LIST']);
			if (is_array($lastExportedItem))
			{
				$result['LAST_EXPORTED_ID'] = (int)($lastExportedItem['id'] ?? $lastExportedItem['ID'] ?? 0);
			}
		}

		$this->handleAnalytics();

		return $result;
	}

	protected function setUserId()
	{
		$this->userId = (int)\Bitrix\Tasks\Util\User::getId();
	}

	public function getErrorByCode($code)
	{
		// TODO: Implement getErrorByCode() method.
	}

	public function getErrors()
	{
		if (!empty($this->componentId))
		{
			return parent::getErrors();
		}
		return $this->errorCollection->toArray();
	}

	public function pinAction($taskId, $groupId = 0)
	{
		$taskId = (int)$taskId;
		if (!$taskId)
		{
			return null;
		}

		if (!\Bitrix\Main\Loader::includeModule('tasks'))
		{
			return null;
		}

		$result = [];

		if (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_READ, $taskId))
		{
			$this->addForbiddenError();
			return $result;
		}

		$option = (int)$groupId ? UserOption\Option::PINNED_IN_GROUP : UserOption\Option::PINNED;
		UserOption::add($taskId, $this->userId, $option);

		return $result;
	}

	public function unpinAction($taskId, $groupId = 0)
	{
		$taskId = (int)$taskId;
		if (!$taskId)
		{
			return null;
		}

		if (!\Bitrix\Main\Loader::includeModule('tasks'))
		{
			return null;
		}

		$result = [];

		if (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_READ, $taskId))
		{
			$this->addForbiddenError();
			return $result;
		}

		$option = (int)$groupId ? UserOption\Option::PINNED_IN_GROUP : UserOption\Option::PINNED;
		UserOption::delete($taskId, $this->userId, $option);

		return $result;
	}

	public function getMemberListAction(int $taskId, string $memberRole, int $selectedUserId = 0): array
	{
		$roleData = $this->getMemberRoleData($memberRole);
		if ($taskId <= 0 || $roleData === null)
		{
			return ['html' => ''];
		}

		if (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_READ, $taskId))
		{
			$this->addForbiddenError();

			return ['html' => ''];
		}

		$memberIds = [];
		$memberRows = MemberTable::getList([
			'select' => ['USER_ID'],
			'filter' => [
				'=TASK_ID' => $taskId,
				'=TYPE' => $roleData['TYPE'],
			],
		]);
		while ($member = $memberRows->fetch())
		{
			$memberIds[] = (int)$member['USER_ID'];
		}

		$field = $roleData['FIELD'];
		$rowData = [
			'ID' => $taskId,
			$field => $memberIds,
			'MEMBERS' => [
				$field => self::loadUserData($memberIds),
			],
		];
		$parameters = [
			'FILTER_FIELDS' => $selectedUserId > 0 ? [$memberRole => [$selectedUserId]] : [],
		];

		$contentClass = $roleData['CONTENT_CLASS'];
		/** @var Task\Row\Content\MemberList $content */
		$content = new $contentClass($rowData, $parameters);

		return ['html' => $content->preparePopup()];
	}

	private function getMemberRoleData(string $memberRole): ?array
	{
		$memberRoleData = [
			'ACCOMPLICE' => [
				'FIELD' => 'ACCOMPLICES',
				'TYPE' => MemberTable::MEMBER_TYPE_ACCOMPLICE,
				'CONTENT_CLASS' => Task\Row\Content\MemberList\Accomplice::class,
			],
			'AUDITOR' => [
				'FIELD' => 'AUDITORS',
				'TYPE' => MemberTable::MEMBER_TYPE_AUDITOR,
				'CONTENT_CLASS' => Task\Row\Content\MemberList\Auditor::class,
			],
		];

		return $memberRoleData[$memberRole] ?? null;
	}

	public function sortTaskAction($data)
	{
		$result = [];

		if (!\Bitrix\Main\Loader::includeModule('tasks'))
		{
			return $result;
		}

		$sourceId = isset($data["sourceId"]) ? intval($data["sourceId"]) : 0;
		$targetId = isset($data["targetId"]) ? intval($data["targetId"]) : 0;
		$newGroupId = isset($data["newGroupId"]) ? intval($data["newGroupId"]) : null;
		$currentGroupId = isset($data["currentGroupId"]) ? intval($data["currentGroupId"]) : 0;

		if ($sourceId === $targetId || $sourceId < 1)
		{
			return $result;
		}

		if (!Access\TaskAccessController::can($this->userId, Access\ActionDictionary::ACTION_TASK_READ, $sourceId))
		{
			$this->addForbiddenError();
			return $result;
		}

		if ($currentGroupId && Loader::includeModule("socialnetwork"))
		{
			$group = \CSocNetGroup::getByID($currentGroupId);
			$canSort = SocialNetwork\Group::can($currentGroupId, SocialNetwork\Group::ACTION_SORT_TASKS);
			if (!$group || !$canSort)
			{
				$this->addForbiddenError();
				return $result;
			}
		}

		if ($newGroupId)
		{
			$task = TaskModel::createFromId($sourceId);

			$newTask = clone $task;
			$newTask->setGroupId($newGroupId);

			if (!Access\TaskAccessController::can($this->userId, Access\ActionDictionary::ACTION_TASK_SAVE, $task->getId(), $newTask))
			{
				$this->addForbiddenError();
				return $result;
			}
		}

		try
		{
			(new \Bitrix\Tasks\Control\Grid($this->userId))->sortTask($data);
		}
		catch (\Exception $e)
		{
			if (
				$e instanceof TasksException
				&& $e->isSerialized()
			)
			{
				$errors = unserialize($e->getMessage(), ['allowed_classes' => false]);
				$error = $errors[0];
				$this->errorCollection->add(
					codeOrInstance: 'ACTION_ERROR.UNEXPECTED_ERROR',
					message: $error['text'] ?? 'Unexpected error',
				);
			}
			else
			{
				$this->errorCollection->add(Main\Error::createFromThrowable($e));
			}

			return null;
		}

		return $result;
	}

	public function getTotalCountAction($userId, $groupId, $parameters)
	{
		$userId = (int) $userId;
		$groupId = (int) $groupId;
		if (!$userId)
		{
			return 0;
		}

		if (!\Bitrix\Main\Loader::includeModule('tasks'))
		{
			return 0;
		}

		$currentUserId = (int) User::getId();
		if ($currentUserId <= 0)
		{
			return 0;
		}

		$parameters = \Bitrix\Main\Web\Json::decode($parameters);
		$relationToId = (int)($parameters['relationToId'] ?? 0);
		$relationType = $parameters['relationType'] ?? 'subTasks';

		$gridId = null;
		if ($relationToId)
		{
			$gridId = self::getRelationGridId($relationType);
		}

		$filter = Filter::getInstance($userId, $groupId, $gridId)->process();
		if ($relationToId)
		{
			$relationFilterField = self::getRelationFilterField($relationType);
			$filter[$relationFilterField] = $relationToId;
		}

		$listState = \CTaskListState::getInstance($userId);
		$this->prepareEffectiveListState($userId, $relationToId);
		$groupBySubtasks = $listState->isSubmode(\CTaskListState::VIEW_SUBMODE_WITH_SUBTASKS);
		if (!$groupBySubtasks)
		{
			unset($filter['ONLY_ROOT_TASKS']);
		}

		/**
		 * Group by subtask should be ignored for fulltext search
		 * See #134428 for more information
		 */
		$listStateIsModified = false;
		if (
			$groupBySubtasks
			&&
			(
				array_key_exists('::SUBFILTER-FULL_SEARCH_INDEX', $filter)
				|| array_key_exists('::SUBFILTER-COMMENT_SEARCH_INDEX', $filter)
			)
		)
		{
			unset($filter['ONLY_ROOT_TASKS']);
			$listStateIsModified = true;
			$listState->switchOffSubmode(\CTaskListState::VIEW_SUBMODE_WITH_SUBTASKS);
		}

		if (!array_key_exists('TARGET_USER_ID', $parameters))
		{
			$parameters['TARGET_USER_ID'] = $userId;
		}

		$parameters['USER_ID'] = $currentUserId;
		$count = Manager\Task::getCount($filter, $parameters);

		if ($listStateIsModified)
		{
			$listState->switchOnSubmode(\CTaskListState::VIEW_SUBMODE_WITH_SUBTASKS);
		}

		return $count;
	}

	/**
	 * @param array $taskIds
	 * @param array $arParams
	 * @return array
	 * @throws Main\ArgumentException
	 * @throws Main\LoaderException
	 * @throws Main\ObjectPropertyException
	 * @throws Main\SystemException
	 */
	public static function getGridRows(array $taskIds, array $arParams = [], array $context = []): array
	{
		self::assertSingleForm($arParams, $context);

		if (empty($taskIds))
		{
			return [];
		}

		if (!empty($context))
		{
			$arParams = self::restoreGridRowsParams($context);
		}

		static::tryParseIntegerParameter($arParams['USER_ID'], User::getId());

		$arParams['CAN_SEE_COUNTERS'] = self::canSeeCounters((int)$arParams['USER_ID']);

		$parameters = [
			'MAKE_ACCESS_FILTER' => true,
			'TARGET_USER_ID' => (int)$arParams['USER_ID']
		];
		$getListParameters = [
			'select' => ['FLOW', ...array_keys(\CTasks::getFieldsInfo())],
			'legacyFilter' => ['ID' => $taskIds],
		];
		$tasks = Manager\Task::getList(User::getId(), $getListParameters, $parameters)['DATA'];

		$tasks = self::setGroupData($tasks);
		$tasks = self::setFilesCount($tasks);
		$tasks = self::setCheckListCount($tasks);

		$tagResult = LabelTable::getList([
			'select' => [
				'TASK_ID' => 'TASKS.ID',
				'NAME'
			],
			'filter' => [
				'TASK_ID' => array_keys($tasks)
			],
		]);
		while ($tag = $tagResult->fetch())
		{
			$taskId = $tag['TASK_ID'];
			$tasks[$taskId]['TAG'][] = $tag['NAME'];
		}

		if (array_key_exists('FILTER_ID', $arParams))
		{
			$arParams['FILTER_FIELDS'] = (new Options($arParams['FILTER_ID']))->getFilter();
		}

		// Same gate as the main list path: only the visible avatar profiles are loaded for rebuilt rows.
		$arParams['MEMBER_CELL_FIELDS'] = self::getMemberFieldsForColumns((array)($arParams['COLUMNS'] ?? []));
		$tasks = self::setUserData($tasks, $arParams['MEMBER_CELL_FIELDS']);

		return (new Task\Grid($tasks, $arParams))->prepareRows();
	}

	/**
	 * Rebuilds the row-markup context from identifiers for the context call form.
	 * The capability flags (CAN_USE_PIN, CAN_SORT_STAGES) are computed from the current authenticated
	 * user, not from the context USER_ID which only means "whose list is shown".
	 */
	private static function restoreGridRowsParams(array $context): array
	{
		$currentUserId = User::getId();
		$userId = self::normalizeContextUserId($context);
		$groupId = isset($context['GROUP_ID']) ? (int)$context['GROUP_ID'] : 0;

		$arParams = [
			'USER_ID' => $userId,
			'GROUP_ID' => $groupId,
		];

		if (isset($context['GRID_ID']))
		{
			$arParams['GRID_ID'] = $context['GRID_ID'];
		}
		if (isset($context['FILTER_ID']))
		{
			$arParams['FILTER_ID'] = $context['FILTER_ID'];
		}
		if (isset($context['CONTEXT']))
		{
			$arParams['CONTEXT'] = $context['CONTEXT'];
		}
		if (isset($context['FLOW_MY_TASKS']))
		{
			$arParams['FLOW_MY_TASKS'] = $context['FLOW_MY_TASKS'];
			// The demo mark of the flow travels with FLOW_MY_TASKS and is derived here the same way
			// result_modifier.php derives it on page render, so it is never taken from the client.
			$arParams['demoSuffix'] = FlowFeature::isFeatureEnabledByTrial() ? 'Y' : 'N';
		}
		if (isset($context['relationToId']))
		{
			$arParams['relationToId'] = (int)$context['relationToId'];
		}
		if (isset($context['relationType']))
		{
			$arParams['relationType'] = $context['relationType'];
		}

		$arParams['CAN_USE_PIN'] = ($userId === $currentUserId);

		if ($groupId > 0 && Loader::includeModule('socialnetwork'))
		{
			$arParams['CAN_SORT_STAGES'] = SocialNetwork\Group::can(
				$groupId,
				SocialNetwork\Group::ACTION_SORT_TASKS,
				$currentUserId
			);
		}

		$arParams['UF'] = self::getUFScheme();
		$arParams['TIMER'] = \CTaskTimerManager::getInstance($userId)->getRunningTask(true);
		// The snapshot form carried COLUMNS from the page render, and the member cells are gated by them.
		// Restored from the same grid the page builds its select from, so the context stays identifiers only.
		$arParams['COLUMNS'] = Grid::getInstance($userId, $groupId, self::getGridIdByContext($context))
			->getVisibleColumns()
		;

		return $arParams;
	}

	/**
	 * Single normalization point of the context USER_ID for every value derived from it.
	 * A non-positive or non-numeric value identifies nobody, so the list of the acting user
	 * is the only meaning it may have.
	 */
	private static function normalizeContextUserId(array $context): int
	{
		$userId = (int)($context['USER_ID'] ?? 0);

		return $userId > 0 ? $userId : User::getId();
	}

	/**
	 * Grid the context call forms work with: a relation view has its own grid, the same one
	 * the component picks on page render.
	 */
	private static function getGridIdByContext(array $context): ?string
	{
		$relationToId = (int)($context['relationToId'] ?? 0);

		if ($relationToId)
		{
			return self::getRelationGridId($context['relationType'] ?? 'subTasks');
		}

		return $context['GRID_ID'] ?? null;
	}

	private static function assertSingleForm(array $arParams, array $context): void
	{
		if (!empty($context) && !empty($arParams))
		{
			throw new Main\ArgumentException(
				'Context and arParams cannot be passed together.'
			);
		}
	}

	/**
	 * @throws Main\LoaderException
	 * @throws Main\ArgumentException
	 * @throws Main\ObjectPropertyException
	 * @throws Main\SystemException
	 */
	public function getGridRowsAction(array $taskIds = [], array $arParams = [], array $context = []): array
	{
		return self::getGridRows($taskIds, $arParams, $context);
	}

	/**
	 * returns information about element left and right
	 * @param array $taskIds
	 * @param array $navigation
	 * @param array $arParams
	 * @return array
	 * @throws Main\LoaderException
	 */
	public static function getNearTasks(array $taskIds, array $navigation, array $arParams = [], array $context = []): array
	{
		if (!\Bitrix\Main\Loader::includeModule('tasks'))
		{
			return [];
		}

		self::assertSingleForm($arParams, $context);

		if (empty($taskIds))
		{
			return [];
		}

		if (!empty($context))
		{
			return self::getNearTasksByContext($taskIds, $navigation, $context);
		}

		static::tryParseIntegerParameter($arParams['USER_ID'], User::getId());
		// a non-positive USER_ID identifies nobody, so the list of the acting user is the only meaning it may have
		if ($arParams['USER_ID'] <= 0)
		{
			$arParams['USER_ID'] = User::getId();
		}

		// GROUP_ID > 0 indicates we display this component inside a socnet group
		static::tryParseIntegerParameter($arParams['GROUP_ID'], 0);

		/** @var Filter $filter */
		$filter = Filter::getInstance($arParams['USER_ID'], $arParams['GROUP_ID']);

		return self::findNeighbours(
			$taskIds,
			$filter->process(),
			$arParams['GET_LIST_PARAMETERS']['order'] ?? null,
			$navigation,
			(int)$arParams['USER_ID'],
		);
	}

	/**
	 * Context call form of getNearTasks: filter and sorting are restored on the server from identifiers
	 * instead of arriving as a snapshot. The access subject is the same in both forms - the current
	 * authenticated user, see findNeighbours() - and the forms differ only in where the order comes from
	 * and in the pin sort key, which follows the capability of the current user.
	 * The context USER_ID means "whose list is shown": it reaches the query as TARGET_USER_ID and only
	 * selects the per-user joins the order and the filter read (pinning, mute, viewed).
	 * A relation view keeps its own grid and its own filter field, the same ones the component applies
	 * on page render - without them the neighbours would be looked up in the whole list instead of the
	 * relation.
	 */
	private static function getNearTasksByContext(array $taskIds, array $navigation, array $context): array
	{
		$userId = self::normalizeContextUserId($context);
		$groupId = isset($context['GROUP_ID']) ? (int)$context['GROUP_ID'] : 0;
		$gridId = self::getGridIdByContext($context);
		$relationToId = (int)($context['relationToId'] ?? 0);

		/** @var Filter $filter */
		$filter = Filter::getInstance($userId, $groupId, $gridId);

		if ($relationToId)
		{
			$filter->setContext(FilterRegistry::FILTER_RELATION);
			$filter->setId($gridId);
		}

		$legacyFilter = $filter->process();

		if ($relationToId)
		{
			$relationFilterField = self::getRelationFilterField($context['relationType'] ?? 'subTasks');
			$legacyFilter[$relationFilterField] = $relationToId;
		}

		return self::findNeighbours(
			$taskIds,
			$legacyFilter,
			self::getOrderByContext($context),
			$navigation,
			$userId,
		);
	}

	/**
	 * Shared tail of both call forms of getNearTasks: the list query and the neighbour lookup.
	 * The forms are required to return the same neighbours, so they must not hold two copies
	 * of this - a divergence would show up as a row placed in the wrong spot, not as a red test.
	 */
	private static function findNeighbours(
		array $taskIds,
		array $legacyFilter,
		array|string|null $order,
		array $navigation,
		int $targetUserId,
	): array
	{
		$result = [];

		$pageNumber = $navigation['pageNumber'];
		$pageSize = $navigation['pageSize'];

		$getListParameters = [
			'select' => ['ID'],
			'legacyFilter' => $legacyFilter,
			'order' => $order,
			'NAV_PARAMS' => [
				'iNumPage' => $pageNumber,
				'iNumPageSize' => ($pageNumber - 1) * $pageSize,
				'nPageSize' => $pageSize,
			],
		];
		$parameters = [
			'RETURN_ACCESS' => 'N',
			'USE_MINIMAL_SELECT_LEGACY' => 'N',
			'MAKE_ACCESS_FILTER' => true,
			'TARGET_USER_ID' => $targetUserId,
		];

		$falseResult = [
			'before' => false,
			'after' => false,
		];

		$tasks = array_keys(Manager\Task::getList(User::getId(), $getListParameters, $parameters)['DATA']);

		foreach ($taskIds as $taskId)
		{
			if (empty($tasks))
			{
				$result[$taskId] = $falseResult;

				continue;
			}

			$index = array_search((int)$taskId, $tasks, true);

			$result[$taskId] = $index === false
				? $falseResult
				: [
					'before' => ($index === count($tasks) - 1 ? false : $tasks[$index + 1]),
					'after' => ($index === 0 ? false : $tasks[$index - 1]),
				]
			;
		}

		return $result;
	}

	/**
	 * @param $taskId
	 * @param array $navigation
	 * @param array $arParams
	 * @param array $context
	 * @return array
	 * @throws Main\LoaderException
	 */
	public function getNearTasksAction($taskId, array $navigation, array $arParams = [], array $context = []): array
	{
		return self::getNearTasks([$taskId], $navigation, $arParams, $context)[$taskId];
	}

	protected static function checkRequiredModules(
		array &$arParams,
		array &$arResult,
		Collection $errors,
		array $auxParams = []
	)
	{
		if (!Loader::includeModule('socialnetwork'))
		{
			$errors->add(
				'SOCIALNETWORK_MODULE_NOT_INSTALLED',
				Loc::getMessage("TASKS_TL_SOCIALNETWORK_MODULE_NOT_INSTALLED")
			);
		}

		if (!Loader::includeModule('forum'))
		{
			$errors->add(
				'FORUM_MODULE_NOT_INSTALLED',
				Loc::getMessage("TASKS_TL_FORUM_MODULE_NOT_INSTALLED")
			);
		}

		return $errors->checkNoFatals();
	}

	protected static function checkBasicParameters(
		array &$arParams,
		array &$arResult,
		Collection $errors,
		array $auxParams = []
	)
	{
		// GROUP_ID > 0 indicates we display this component inside a socnet group
		static::tryParseIntegerParameter($arParams['GROUP_ID'], 0);

		return $errors->checkNoFatals();
	}

	protected static function checkPermissions(
		array &$arParams,
		array &$arResult,
		Collection $errors,
		array $auxParams = []
	)
	{
		parent::checkPermissions($arParams, $arResult, $errors, $auxParams);

		$groupId = $arParams['GROUP_ID'];

		$projectFeatureService = new FeatureService();

		// check group access here
		if ($groupId > 0)
		{
			// can we see all tasks in this group?
			$featurePerms = CSocNetFeaturesPerms::CurrentUserCanPerformOperation(
				SONET_ENTITY_GROUP,
				[$groupId],
				'tasks',
				'view_all'
			);
			$canViewGroup = is_array($featurePerms) && isset($featurePerms[$groupId]) && $featurePerms[$groupId];

			if (!$canViewGroup)
			{
				// okay, can we see at least our own tasks in this group?
				$featurePerms = CSocNetFeaturesPerms::CurrentUserCanPerformOperation(
					SONET_ENTITY_GROUP,
					[$groupId],
					'tasks',
					'view'
				);
				$canViewGroup = is_array($featurePerms) && isset($featurePerms[$groupId]) && $featurePerms[$groupId];
			}

			if (!$canViewGroup)
			{
				$messageKeySuffix = ($projectFeatureService->isNewProjectsOn() ? '_V2' : '');

				$message =
					isset($arParams['CONTEXT']) && $arParams['CONTEXT'] === Context::getCollab()
					? Loc::getMessage('TASKS_TL_ACCESS_TO_COLLAB_DENIED' . $messageKeySuffix)
					: Loc::getMessage('TASKS_TL_ACCESS_TO_GROUP_DENIED');

				$errors->add(
					'ACCESS_TO_GROUP_DENIED',
					$message
				);
			}
		}

		return $errors->checkNoFatals();
	}

	protected function checkParameters()
	{
		parent::checkParameters();

		$this->arParams['IS_MOBILE'] = (array_key_exists('PATH_TO_SNM_ROUTER', $this->arParams));

		// allows to see other user`s tasks, if have permissions
		static::tryParseIntegerParameter($this->arParams['USER_ID'], $this->userId);
		static::tryParseIntegerParameter($this->arParams['GROUP_ID'], 0);
		static::tryParseStringParameter($this->arParams['PROJECT_VIEW'], 'N');

		static::tryParseIntegerParameter($this->arParams['FORUM_ID'], 0); // forum id to keep comments in
		if ($this->arParams['FORUM_ID'])
		{
			__checkForum($this->arParams["FORUM_ID"]);
		}

		$request =\Bitrix\Main\Context::getCurrent()->getRequest();

		$this->exportAs = ($request->get('EXPORT_AS') ? $request->get('EXPORT_AS') : false);

		if ($this->exportAs !== false)
		{
			$context =\Bitrix\Main\Context::getCurrent()->getRequest();

			if ( $context->get('EXPORT_COLUMNS') === 'ALL_COLUMNS')
			{
				$this->exportAllColumns = true;
			}
			$exportStep = (int)$context->get('EXPORT_STEP');
			if ($exportStep > $this->exportStep)
			{
				$this->exportStep = $exportStep;
			}
		}
		else
		{
			// enable or disable CDResult-driven page navigation in this component
			static::tryParseBooleanParameter($this->arParams['USE_PAGINATION'], true);
			static::tryParseNonNegativeIntegerParameter($this->arParams['PAGINATION_PAGE_SIZE'], 10);
		}

		$this->getChildRowsAction = false;
		if (
			array_key_exists('action', $_REQUEST)
			&& $_REQUEST['action'] === 'getChildRows'
		)
		{
			$this->getChildRowsAction = true;
		}

		static::tryParseBooleanParameter($this->arParams['LAZY_LOAD'], false);
		if (
			$this->arParams['LAZY_LOAD']
			&& \Bitrix\Main\Context::getCurrent()->getRequest()->getQuery('IFRAME') !== 'Y'
		)
		{
			$this->arParams['LAZY_LOAD'] = false;
		}

		$this->arParams['CAN_SEE_COUNTERS'] = self::canSeeCounters($this->arParams['USER_ID']);
	}

	/**
	 * @return bool
	 */
	protected function isMyList(): bool
	{
		return (int)$this->arParams['USER_ID'] === (int)$this->userId;
	}

	/**
	 * @return bool
	 */
	protected function canUsePin(): bool
	{
		return $this->isMyList();
	}

	protected function disableGrouping(string $field, string $direction): void
	{
		if (($this->arParams['PROJECT_VIEW'] ?? null) !== 'Y')
		{
			return;
		}

		$listState = \CTaskListState::getInstance($this->arParams['USER_ID']);
		if ($listState->isSubmode(\CTaskListState::VIEW_SUBMODE_WITH_GROUPS))
		{
			$listState->switchOffSubmode(\CTaskListState::VIEW_SUBMODE_WITH_GROUPS);
		}
	}

	/**
	 * @return bool
	 */
	protected function needGroupByGroups(): bool
	{
		return ($this->arParams['GROUP_ID'] ?? null) == 0;
	}

	/**
	 * @return bool
	 */
	protected function isGroupByProjectMode(): bool
	{
		$listState = \CTaskListState::getInstance($this->arParams['USER_ID']);
		return $listState->isSubmode(\CTaskListState::VIEW_SUBMODE_WITH_GROUPS);
	}

	/**
	 * @return bool
	 */
	protected function needGroupBySubTasks(): bool
	{
		if ($this->exportAs !== false)
		{
			return false;
		}

		$listState = \CTaskListState::getInstance($this->arParams['USER_ID']);
		return $listState->isSubmode(\CTaskListState::VIEW_SUBMODE_WITH_SUBTASKS);
	}

	protected function prepareEffectiveListState(int $targetUserId, int $relationToId): void
	{
		if (static::class !== self::class)
		{
			return;
		}

		Ui\Filter\Task::prepareDefaultListState(
			$targetUserId,
			$relationToId,
			$this->exportAs !== false,
			\CTaskListState::VIEW_MODE_LIST,
		);
	}

	/**
	 * @return array|string[][]
	 */
	private function getDefaultSorting(): array
	{
		return self::buildDefaultSorting((bool)$this->request->get('relationToId'));
	}

	protected function loadGrid()
	{
		$this->arParams['relationToId'] = (int)$this->request->get('relationToId');
		$this->arParams['relationType'] = $this->request->get('relationType') ?? 'subTasks';
		$gridId = null;
		if ($this->arParams['relationToId'])
		{
			$gridId = self::getRelationGridId($this->arParams['relationType']);
		}

		$this->grid = Grid::getInstance($this->arParams["USER_ID"], $this->arParams["GROUP_ID"] ?? null, $gridId)
			->setScope($this->arParams['CONTEXT'] ?? '');

		$this->filter = Filter::getInstance($this->arParams["USER_ID"], $this->arParams["GROUP_ID"] ?? null, $gridId)
			->setGanttMode(static::class === TasksTaskGanttComponent::class);

		if ($this->arParams['relationToId'])
		{
			$this->filter->setContext(FilterRegistry::FILTER_RELATION);
			$this->filter->setId($gridId);
		}
	}

	protected function doPreAction()
	{
		parent::doPreAction();

		if (
			$this->exportAs
			&& !Access\TaskAccessController::can($this->userId, Access\ActionDictionary::ACTION_TASK_EXPORT)
		)
		{
			$this->errors->add(
				'ACCESS_DENIED',
				Loc::getMessage('TASKS_COMMON_ACCESS_DENIED'),
				\Bitrix\Tasks\Util\Error::TYPE_FATAL
			);
		}

		$this->loadGrid();
		$this->prepareEffectiveListState(
			(int)$this->arParams['USER_ID'],
			(int)($this->arParams['relationToId'] ?? 0),
		);

		$this->arResult['USER_ID'] = $this->userId;
		$this->arResult['OWNER_ID'] = $this->arParams['USER_ID'];

		$this->arResult['CONTEXT'] = $this->arParams['CONTEXT'] ?? Context::getDefault();

		$this->arParams['DEFAULT_ROLEID'] = $this->filter->getDefaultRoleId();

		$order = $this->getOrder();
		unset($order['GROUP_ID'], $order['IS_PINNED'], $order['IS_PINNED_IN_GROUP']);

		$field = array_key_first($order);
		$direction = $order[$field] ?? false;
		$direction = ($direction ? explode(',', $direction)[0] : 'asc');

		$this->disableGrouping($field, $direction);

		static::tryParseStringParameter($this->arParams['FILTER_ID'], $this->filter->getId());
		static::tryParseStringParameter($this->arParams['GRID_ID'], $this->grid->getId());
		static::tryParseStringParameter(
			$this->arParams['NEED_GROUP_BY_GROUPS'],
			$this->needGroupByGroups() ? 'Y' : 'N'
		);
		static::tryParseStringParameter(
			$this->arParams['NEED_GROUP_BY_SUBTASKS'],
			$this->needGroupBySubTasks() ? 'Y' : 'N'
		);

		$this->arParams['SORT'] = [
			$field => $direction,
		];
		$this->arParams['SORT_FIELD'] = $field;
		$this->arParams['SORT_FIELD_DIR'] = $direction;

		$this->arParams['IS_MY_LIST'] = $this->isMyList();
		$this->arParams['CAN_USE_PIN'] = $this->canUsePin();

		$this->arResult['GROUP_BY_PROJECT'] = $this->isGroupByProjectMode();
		$this->arResult['GROUP_BY_SUBTASK'] = ($this->arParams['NEED_GROUP_BY_SUBTASKS'] === 'Y');
		$this->arResult['MESSAGES'] = [];

		$this->arResult["FILTER"] = $this->filter->getFilters();
		$this->arResult["PRESETS"] = $this->filter->getAllPresets();

		$this->listParameters['filter'] = ($this->arParams['IS_MOBILE'] ?? null)
			? []
			: $this->filter->process()
		; //TODO!

		if ($this->needGroupBySubTasks())
		{
			//TODO!!!
			if (
				\Bitrix\Main\Grid\Context::isInternalRequest()
				&& check_bitrix_sessid()
				&& isset($_REQUEST['action'])
				&& $_REQUEST['action'] === Actions::GRID_GET_CHILD_ROWS
			)
			{
				if (!empty($_REQUEST['parent_id']))
				{
					$this->listParameters['filter']['PARENT_ID'] = $_REQUEST['parent_id'];
				}
				unset($this->listParameters['filter']['ONLY_ROOT_TASKS']); // HACK
			}
			else
			{
				$expandedIds = $this->grid->getOptions()->getExpandedRows();

				if ($expandedIds)
				{
					$arrFilter['META:PARENT_ID_OR_NULL'] = array_filter(
						array_unique(
							array_map(
								function($expandedId)
								{
									if (mb_strpos($expandedId, 'group_') === false)
									{
										return $expandedId;
									}
								},
								$expandedIds
							)
						)
					);

					if (empty($this->listParameters['filter']['META:PARENT_ID_OR_NULL']))
					{
						unset($this->listParameters['filter']['META:PARENT_ID_OR_NULL']);
					}
				}
			}
		}
		else
		{
			unset($this->listParameters['filter']['ONLY_ROOT_TASKS']);
		}

		if (
			isset($this->arParams['GROUP_ID'])
			&& (int)$this->arParams['GROUP_ID'] > 0
			&& Loader::includeModule('socialnetwork')
		)
		{
			SocialNetwork::setLogDestinationLast(['SG' => [$this->arParams['GROUP_ID']]]);

			$this->arParams['CAN_SORT_STAGES'] = SocialNetwork\Group::can(
				$this->arParams['GROUP_ID'],
				SocialNetwork\Group::ACTION_SORT_TASKS,
				$this->userId
			);
		}

		$this->arResult['LAST_GROUP_ID'] = 0;
		if (
			$this->arResult['GROUP_BY_PROJECT']
			&& $this->request->get('grid_action') === 'more'
		)
		{
			$this->arResult['LAST_GROUP_ID'] = (int)($this->request->get('lastGroupId') ?: 0);
		}

		$this->arResult["IS_COLLAB"] = isset($this->arResult['CONTEXT']) && $this->arResult['CONTEXT'] === Context::getCollab();
		if ($this->arResult["IS_COLLAB"])
		{
			$group = SocialNetwork\Group::getGroupData((int) $this->arParams['GROUP_ID']);
			$this->arResult["COLLAB_NAME"] = $group["NAME"] ?? '';
			$this->arResult["COLLAB_IMAGE"] = $group["IMAGE"] ?? '';
		}

		$this->arResult['IS_FAVORITE_STAR_ALLOWED'] =
			$this->arResult['IS_TOOL_AVAILABLE']
			&& $this->arResult["IS_COLLAB"]
			&& ($this->arParams['ALLOW_FAVORITE_STAR'] ?? false) === true
		;

		return true;
	}

	protected function doPostAction()
	{
		$this->arResult['DEFAULT_PRESET_KEY'] = $this->filter->getDefaultPresetKey();

		$this->arParams['COLUMNS'] = $this->getSelect();
		$this->arParams['UF'] = $this->getUF();

		if (
			array_key_exists('IS_CRM_COLUMN_ADDED', $this->arParams)
			&& $this->arParams['IS_CRM_COLUMN_ADDED']
		)
		{
			$index = array_search(CRM\UserField::getMainSysUFCode(), $this->arParams['COLUMNS'], true);
			unset($this->arParams['COLUMNS'][$index]);
		}

		$listState = \CTaskListState::getInstance($this->arParams['USER_ID']);
		$this->arParams['VIEW_STATE'] = $listState->getState();

		if (!$this->isMyList())
		{
			$users = \Bitrix\Tasks\Util\User::getData(array($this->arParams['USER_ID']));
			$this->arResult['USER'] = $users[$this->arParams['USER_ID']];
		}

		$this->arResult['CAN'] = ['SORT' => $this->canSortTasks()];
		$this->arResult['SORTING'] = $this->grid->getOptions()->getSorting($this->getDefaultSorting());

		$oTimer = CTaskTimerManager::getInstance($this->arParams['USER_ID']);
		$this->arParams['TIMER']  = $oTimer->getRunningTask(true);	// false => allow use static cache

		$this->processTours();
	}

	private function processTours(): void
	{
		$this->arResult['tours'] = [
			'firstGridTaskCreation' => [
				'show' => false,
				'popupData' => [],
			],
			'expiredTasksDeadlineChange' => [
				'show' => false,
				'popupData' => [],
				'backgroundCheck' => false,
			],
		];

		if ($this->canProceedExpiredTour() && $this->canProceedTours())
		{
			/** @var TourGuide\ExpiredTasksDeadlineChange $expiredTour */
			$expiredTour = TourGuide\ExpiredTasksDeadlineChange::getInstance($this->userId);
			$currentStepPopupData = $expiredTour->getCurrentStepPopupData();
			$showExpiredTour = $expiredTour->proceed();

			$this->arResult['tours']['expiredTasksDeadlineChange'] = [
				'show' => $showExpiredTour,
				'popupData' => $currentStepPopupData,
				'backgroundCheck' => !$showExpiredTour && $expiredTour->canPotentiallyProceed(),
				'counterToCheck' => $expiredTour->getNeededExpiredTasksCount(),
			];
		}
	}

	private function canProceedTours(): bool
	{
		if (
			(new TasksNewCard())->shouldShow((int)$this->arParams['USER_ID'])
			|| (new TasksNewChatButton())->shouldShow((int)$this->arParams['USER_ID'])
		)
		{
			return false;
		}

		return $this->isMyList() && !$this->request->isAjaxRequest();
	}

	private function canProceedExpiredTour(): bool
	{
		return false;

		if ($this->arParams['GROUP_ID'] > 0)
		{
			return false;
		}

		$isFilteredByExpired = false;

		if ($filterOptions = $this->filter->getOptions())
		{
			$filterFields = $filterOptions->getFilter($this->filter->getFilters());
			$isFilteredByExpired =
				array_key_exists('PROBLEM', $filterFields)
				&& (int)$filterFields['PROBLEM'] === Counter\Type::TYPE_EXPIRED
			;
		}

		if ($isFilteredByExpired)
		{
			return false;
		}

		return !Counter\Queue\Queue::isInQueue($this->userId);
	}

	protected function getSelect()
	{
		$columns = $this->grid->getVisibleColumns(false !== $this->exportAs);

		if ($this->exportAs == false)
		{
			if ($this->needGroupBySubTasks())
			{
				$columns[] = 'PARENT_ID';
			}

			if (isset($this->arParams['GROUP_ID']))
			{
				$columns[] = 'STAGE_ID';
			}

			$preferredColumns = [
				'ID',
				'STATUS',
				'CREATED_BY',
				'RESPONSIBLE_ID',
				'AUDITORS',
				'ACCOMPLICES',
				'CHANGED_DATE',
				'ACTIVITY_DATE',
				'DEADLINE',
				'GROUP_ID',
				'PRIORITY',
				'ALLOW_CHANGE_DEADLINE',
				'ALLOW_TIME_TRACKING',
				'TIME_SPENT_IN_LOGS',
				'TIME_ESTIMATE',
				'VIEWED_DATE',
				'FAVORITE',
				'IS_MUTED',
				'IS_PINNED',
				'IS_PINNED_IN_GROUP',
				'START_DATE_PLAN',
				'END_DATE_PLAN',
				'REPLICATE',
				'FORKED_BY_TEMPLATE_ID',
			];

			$columns = array_merge($columns, $preferredColumns, array_keys($this->getUF()));
		}
		elseif (
			($crmColumn = CRM\UserField::getMainSysUFCode())
			&& !in_array($crmColumn, $columns, true)
			&& mb_strpos(implode(',', $columns), $crmColumn) !== false
		)
		{
			$columns[] = $crmColumn;
			$this->arParams['IS_CRM_COLUMN_ADDED'] = true;
		}

		if ($this->exportAllColumns)
		{
			$columns = array_merge($this->grid->getAllColumns(), array_keys($this->getUF()));
			$this->arResult['EXPORT_ALL'] = true;
			$this->arResult['EXPORT_COLUMNS'] = array_merge($columns, ['CHECKLIST_EXPORT']);
		}

		return array_unique($columns);
	}

	/**
	 * Row fields whose member profiles have to be hydrated for the grid cells. Both member columns are
	 * hidden by default, so the regular list must not pay for their user query and markup.
	 *
	 * Export needs neither: it writes the raw EXPORT_LIST saved before the rows are rendered, and its own
	 * member names come from mergeWithMembers(), which reads MemberTable directly.
	 *
	 * @return string[]
	 */
	private function getVisibleMemberFields(): array
	{
		if ($this->exportAs !== false)
		{
			return [];
		}

		return self::getMemberFieldsForColumns($this->grid->getVisibleColumns());
	}

	/**
	 * Single gate of the member cell hydration: the columns come from the saved user settings, so A/U can
	 * outlive the feature toggle there and would otherwise keep paying for the bulk profile load.
	 *
	 * @param string[] $columns
	 * @return string[]
	 */
	private static function getMemberFieldsForColumns(array $columns): array
	{
		if (!CRM\CrmInTasksFeature::isOn())
		{
			return [];
		}

		$columns = array_flip($columns);

		return array_values(
			array_filter(
				self::MEMBER_COLUMN_FIELDS,
				static fn(string $column): bool => isset($columns[$column]),
				ARRAY_FILTER_USE_KEY
			)
		);
	}

	/**
	 * @return \Bitrix\Tasks\Util\UserField|array|null|string
	 */
	private function getUF()
	{
		return self::getUFScheme();
	}

	private static function getUFScheme(): array
	{
		$uf = \Bitrix\Tasks\Item\Task::getUserFieldControllerClass();

		$scheme = $uf::getScheme();
		unset($scheme['UF_TASK_WEBDAV_FILES'], $scheme['UF_MAIL_MESSAGE']);

		return $scheme;
	}

	protected function getOrder()
	{
		$isExport = ($this->exportAs !== false);
		$baseSort = self::buildBaseSorting(
			$this->isGroupByProjectMode(),
			$this->canUsePin(),
			$this->arParams['GROUP_ID'] ?? null,
			$isExport
		);
		$gridSort = [];

		$request = \Bitrix\Main\Context::getCurrent()->getRequest();

		if ($request->get('SORTF') != null && in_array($request->get('SORTF'), Column::getFieldsForSorting()))
		{
			$baseSort[$request->get('SORTF')] = ($request->get('SORTD') ?: 'asc');

			$this->grid->getOptions()->setSorting($request->get('SORTF'), $baseSort[$request->get('SORTF')]);
			$this->grid->getOptions()->save();
		}
		else
		{
			$gridSort = $this->grid->getOptions()->GetSorting($this->getDefaultSorting())['sort'];
		}

		return self::finalizeSorting($baseSort, $gridSort, $isExport);
	}

	private static function buildBaseSorting(
		bool $isGroupByProject,
		bool $canUsePin,
		?int $groupId,
		bool $isExport
	): array
	{
		// Export must follow the grid order only: grouping and pinning do not reorder the file.
		if ($isExport)
		{
			return [];
		}

		$sort = [];

		if ($isGroupByProject)
		{
			$sort['GROUP_ID'] = 'asc';
		}

		if ($canUsePin)
		{
			$sort[$groupId ? 'IS_PINNED_IN_GROUP' : 'IS_PINNED'] = 'desc';
		}

		return $sort;
	}

	private static function finalizeSorting(array $baseSort, array $gridSort, bool $isExport): array
	{
		if (!$isExport && isset($gridSort['SORTING']))
		{
			return ['SORTING' => 'asc'];
		}

		$sort = array_merge($baseSort, $gridSort);

		if (!array_key_exists('ID', $sort))
		{
			$sort['ID'] = 'asc';
		}

		if ($isExport)
		{
			return $sort;
		}

		foreach ($sort as $key => &$value)
		{
			if ($key === 'DEADLINE')
			{
				$value .= ',nulls';
			}
		}

		return $sort;
	}

	/**
	 * Reads grid sorting for the near-tasks context form without persisting it,
	 * restoring grouping and pinning the same way the component does on page render.
	 */
	private static function getOrderByContext(array $context): array
	{
		$userId = self::normalizeContextUserId($context);
		$groupId = isset($context['GROUP_ID']) ? (int)$context['GROUP_ID'] : 0;
		$gridId = self::getGridIdByContext($context);

		$grid = Grid::getInstance($userId, $groupId, $gridId);

		$isGroupByProject = self::isGroupByProjectByContext($context, $userId);
		$canUsePin = ($userId === User::getId());

		$baseSort = self::buildBaseSorting($isGroupByProject, $canUsePin, $groupId, false);
		$gridSort = $grid->getOptions()->GetSorting(self::getDefaultSortingByContext($context))['sort'];

		return self::finalizeSorting($baseSort, $gridSort, false);
	}

	/**
	 * Repeats disableGrouping() for the context form: the project view switches the grouping submode off
	 * for the page render only, in request memory, so the stored state alone would add a GROUP_ID sort key
	 * the page never had. An absent PROJECT_VIEW keeps the prior behaviour of reading the state as is.
	 */
	private static function isGroupByProjectByContext(array $context, int $userId): bool
	{
		if (($context['PROJECT_VIEW'] ?? null) === 'Y')
		{
			return false;
		}

		return \CTaskListState::getInstance($userId)->isSubmode(\CTaskListState::VIEW_SUBMODE_WITH_GROUPS);
	}

	private static function getDefaultSortingByContext(array $context): array
	{
		return self::buildDefaultSorting(!empty($context['relationToId']));
	}

	private static function buildDefaultSorting(bool $hasRelation): array
	{
		$sort = $hasRelation ? ['TITLE' => 'asc'] : ['ACTIVITY_DATE' => 'desc'];

		return [
			'sort' => $sort,
			'vars' => ['by' => 'by', 'order' => 'order'],
		];
	}

	/**
	 * @return bool
	 */
	private function canSortTasks(): bool
	{
		if ($this->arParams['SORT_FIELD'] !== 'SORTING')
		{
			return false;
		}

		$groupId = $this->arParams['GROUP_ID'];

		return (
			$groupId
				? SocialNetwork\Group::can($groupId, SocialNetwork\Group::ACTION_SORT_TASKS)
				: $this->isMyList()
		);
	}

	protected function mergeWithTags(array $items): array
	{
		if (empty($items))
		{
			return [];
		}

		$res = LabelTable::getList([
			'select' => [
				'NAME',
				'TASK_ID' => 'TASKS.ID',
			],
			'filter' => [
				'TASK_ID' => array_keys($items)
			]
		]);

		while ($row = $res->fetch())
		{
			$items[$row['TASK_ID']]['TAG'][] = $row['NAME'];
		}

		return $items;
	}

	/**
	 * Collapse data by parents and return new array.
	 * @param array $data Input data array.
	 * @return array
	 */
	protected function collapseParents(array $data)
	{
		//return $data;
		$collapsed = false;
		foreach ($data as $id => &$item)
		{
			if (
				$item['PARENT_ID'] > 0 &&
				(
					!isset($data[$item['PARENT_ID']]['PARENT_ID']) ||
					$data[$item['PARENT_ID']]['PARENT_ID'] == 0
				)
			)
			{
				if (!isset($item['NAV_CHAIN']))
				{
					$item['NAV_CHAIN'] = [];
				}
				$item['NAV_CHAIN'][] = $data[$item['PARENT_ID']];
				if (isset($data[$item['PARENT_ID']]['NAV_CHAIN']))
				{
					$item['NAV_CHAIN'] = array_merge(
						$item['NAV_CHAIN'],
						$data[$item['PARENT_ID']]['NAV_CHAIN']
					);
					foreach ($item['NAV_CHAIN'] as &$navItem)
					{
						$navItem['NAV_CHAIN'] = [];
					}
					unset($navItem);
				}
				$data[$item['PARENT_ID']]['REMOVE'] = true;
				$item['PARENT_ID'] = 0;
				$collapsed = true;
			}
		}
		unset($item);

		if ($collapsed)
		{
			$data = $this->collapseParents($data);
		}
		else
		{
			foreach ($data as $id => $item)
			{
				if (
					isset($item['REMOVE']) &&
					$item['REMOVE']
				)
				{
					unset($data[$id]);
				}
			}
		}

		return $data;
	}

	protected function getData()
	{
		$this->grid->getOptions()->resetExpandedRows();

		$this->arParams['PROVIDER_PARAMETERS'] = [
			'MAKE_ACCESS_FILTER' => true,
			'relationToId' => $this->arParams['relationToId'] ?? null,
			'relationType' => $this->arParams['relationType'] ?? null,
		];

		$relationToId = (int)($this->arParams['relationToId'] ?? 0);
		$relationType = $this->arParams['relationType'] ?? 'subTasks';
		if ($relationToId)
		{
			$relationFilterField = self::getRelationFilterField($relationType);
			$this->listParameters['filter'][$relationFilterField] ??= $relationToId;
			unset($this->listParameters['filter']['::SUBFILTER-ROLEID']);
		}

		$legacyFilter = $this->listParameters['filter'];

		/**
		 * Group by subtask should be ignored for fulltext search
		 * See #134428 for more information
		 */
		$listStateIsModified = false;
		if (
			array_key_exists('::SUBFILTER-FULL_SEARCH_INDEX', $legacyFilter)
			|| array_key_exists('::SUBFILTER-COMMENT_SEARCH_INDEX', $legacyFilter)
		)
		{
			unset($legacyFilter['ONLY_ROOT_TASKS']);

			$listState = \CTaskListState::getInstance($this->arParams['USER_ID']);
			if ($listState->isSubmode(\CTaskListState::VIEW_SUBMODE_WITH_SUBTASKS))
			{
				$listStateIsModified = true;
				$listState->switchOffSubmode(\CTaskListState::VIEW_SUBMODE_WITH_SUBTASKS);
			}
		}

		$getListParameters = [
			'select' => $this->getSelect(),
			'legacyFilter' => $legacyFilter,
			'order' => $this->getOrder(),
		];

		$page = $this->getPageNum();
		$this->savePageNumToStorage($page);

		if ($this->getChildRowsAction === false)
		{
			$getListParameters['NAV_PARAMS'] = [
				'nPageSize' => $this->getPageSize(),
				'getPlusOne' => true,
				'bDescPageNumbering' => false,
				'NavShowAll' => false,
				'bShowAll' => false,
				'showAlways' => false,
				'SHOW_ALWAYS' => false,
				'iNumPage' => $page
			];
		}
		if (isset($this->listParameters['filter']['PARENT_ID']))
		{
			$getListParameters['NAV_PARAMS']['NavShowAll'] = true;
		}

		$parameters = $this->arParams['PROVIDER_PARAMETERS'];
		$parameters['ERRORS'] = $this->errors;
		$parameters['TARGET_USER_ID'] = $this->arParams['USER_ID'];

		if ($this->arParams['LAZY_LOAD'] && !$this->request->isAjaxRequest())
		{
			$mgrResult['DATA'] = [];
			$this->arResult['CURRENT_PAGE'] = 0;
		}
		else
		{
			$mgrResult = Manager\Task::getList(User::getId(), $getListParameters, $parameters);
			if ($this->exportAllColumns)
			{
				$mgrResult['DATA'] = $this->mergeWithMembers(
					$mgrResult['DATA'],
					MemberTable::MEMBER_TYPE_ACCOMPLICE
				);

				$mgrResult['DATA'] = $this->mergeWithMembers(
					$mgrResult['DATA'],
					MemberTable::MEMBER_TYPE_AUDITOR
				);

				$mgrResult['DATA'] = $this->mergeWithParentTask($mgrResult['DATA']);
			}
			$this->arResult['CURRENT_PAGE'] = (int)$mgrResult['AUX']['OBJ_RES']->PAGEN;
		}

		$this->arResult['ENABLE_NEXT_PAGE'] = false;
		if (count($mgrResult['DATA']) > $this->getPageSize())
		{
			$this->arResult['ENABLE_NEXT_PAGE'] = true;
			$keys = array_keys($mgrResult['DATA']);
			unset($mgrResult['DATA'][array_pop($keys)]);
		}

		if (array_key_exists('TAG', array_flip($getListParameters['select'])))
		{
			$mgrResult['DATA'] = $this->mergeWithTags($mgrResult['DATA']);
		}

		if (array_key_exists('FILTER_ID', $this->arParams))
		{
			$this->arParams['FILTER_FIELDS'] = (new Options($this->arParams['FILTER_ID']))->getFilter();
		}
		$this->arParams['GET_LIST_PARAMETERS'] = $getListParameters;
		$this->arResult['GET_LIST_PARAMS'] = $getListParameters;
		$this->arResult['LIST'] = $mgrResult['DATA'];
		$this->arResult['SUB_TASK_COUNTERS'] = $this->processSubTaskCounters();
		$this->arResult['STUB'] = $this->getStub();

		$this->arResult['LIST'] = self::setFilesCount($this->arResult['LIST']);
		$this->arResult['LIST'] = self::setCheckListCount($this->arResult['LIST']);
		$this->arResult['LIST'] = self::setGroupData($this->arResult['LIST']);
		// One gate for both places: only visible member columns preload their avatar profiles.
		$this->arParams['MEMBER_CELL_FIELDS'] = $this->getVisibleMemberFields();
		$this->arResult['LIST'] = self::setUserData($this->arResult['LIST'], $this->arParams['MEMBER_CELL_FIELDS']);

		if (($this->arParams['relationType'] ?? 'subTasks') === 'gantt')
		{
			$this->arResult['LIST'] = self::setLinkTypeData($this->arResult['LIST'], $this->arParams['relationToId']);
		}

		$this->arResult['PAGE_SIZES'] = $this->pageSizes;

		$this->validateCounters();

		if ($listStateIsModified)
		{
			$listState->switchOnSubmode(\CTaskListState::VIEW_SUBMODE_WITH_SUBTASKS);
		}
	}

	private static function getRelationGridId(string $relationType): string
	{
		return match ($relationType) {
			default => 'tasks-subtasks-grid',
			'relatedTasks' => 'tasks-related-grid',
			'relatedTemplateTasks' => 'tasks-related-template-grid',
			'gantt' => 'tasks-gantt-grid',
		};
	}

	private static function getRelationFilterField(string $relationType): string
	{
		return match ($relationType) {
			default => 'PARENT_ID',
			'relatedTasks' => 'DEPENDS_ON',
			'relatedTemplateTasks' => 'DEPENDS_ON_TEMPLATE',
			'gantt' => 'GANTT_ANCESTOR_ID',
		};
	}

	private function getStub()
	{
		if ($this->arParams['LAZY_LOAD'] && !$this->request->isAjaxRequest())
		{
			return [];
		}

		if ($this->isUserFilterApplied())
		{
			return [
				'title' => Loc::getMessage('TASKS_GRID_STUB_NO_DATA_TITLE'),
				'description' => Loc::getMessage('TASKS_GRID_STUB_NO_DATA_DESCRIPTION'),
			];
		}

		if ($this->arResult['CONTEXT'] === Context::getCollab())
		{
			$stubTitle = (
				(new FeatureService())->isNewProjectsOn()
					? Loc::getMessage('TASKS_GRID_STUB_PROJECT_CREATE_PROJECT')
					: Loc::getMessage('TASKS_GRID_STUB_PROJECT_CREATE_COLLAB')
			);

			return '
				<div class="tasks-list-create">
					<h2 class="tasks-list-collab-empty-state-title">' . $stubTitle . '</h2>
					<div class="tasks-list-collab-empty-state-subtitle">'
						. Loc::getMessage(
							'TASKS_GRID_STUB_PROJECT_CREATE_COLLAB_SUBTITLE',
							[
								'[helpdesklink]' => '<a href="javascript:top.BX.Helper.show(\'redirect=detail&code=22707810\');" class="tasks-list-collab-empty-state-subtitle-link">',
								'[/helpdesklink]' => '</a>'
							]) .
						'</div>
				</div>
			';
		}

		if ($this->arParams['GROUP_ID'] > 0)
		{
			return '
				<div class="tasks-list-create">
					<div class="tasks-list-create-icon"></div>
					<h2 class="tasks-list-create-title">' . Loc::getMessage('TASKS_GRID_STUB_PROJECT_PROJECT_CREATED') . '</h2>
					<div class="tasks-list-create-br"></div>
					<h2 class="tasks-list-create-title">' . Loc::getMessage('TASKS_GRID_STUB_PROJECT_CREATE_TASK') . '</h2>
					<div class="tasks-list-create-subtitle">' . Loc::getMessage('TASKS_GRID_STUB_PROJECT_CREATE_TASK_SUBTITLE') . '</div>
				</div>
			';
		}
		$isCollaber = Extranet\User::isCollaber($this->arResult['USER_ID']);

		if ($isCollaber)
		{
			return [
				'title' => Loc::getMessage('TASKS_GRID_STUB_DESCRIPTION_COLLAB'),
			];
		}

		return [
			'title' => Loc::getMessage('TASKS_GRID_STUB_TITLE'),
			'description' => Loc::getMessage('TASKS_GRID_STUB_DESCRIPTION'),
		];
	}

	private function isUserFilterApplied(): bool
	{
		if ($filterOptions = $this->filter->getOptions())
		{
			$currentPreset = $filterOptions->getCurrentFilterId();
			$isDefaultPreset = $filterOptions->getDefaultFilterId() === $currentPreset;
			$additionalFields = $filterOptions->getAdditionalPresetFields($currentPreset);
			$isSearchStringEmpty = $filterOptions->getSearchString() === '';

			return !$isSearchStringEmpty || !$isDefaultPreset || !empty($additionalFields);
		}

		return false;
	}

	/**
	 * @throws Main\ArgumentException
	 * @throws Main\DB\SqlQueryException
	 * @throws Main\ObjectPropertyException
	 * @throws Main\SystemException
	 */
	protected function validateCounters(): void
	{
		$userId = (int) $this->arParams['USER_ID'];
		if (!$this->isMyList())
		{
			return;
		}

		// probably dead code here, because now getGlobalLimit never returns "null"
		if (Counter::getGlobalLimit() !== null)
		{
			return;
		}

		$gridValue = count($this->arResult['LIST']);
		if (!$this->arResult['ENABLE_NEXT_PAGE'])
		{
			$gridValue = $this->arResult['GET_LIST_PARAMS']['NAV_PARAMS']['nPageSize'] * ($this->arResult['CURRENT_PAGE'] - 1) + $gridValue;
		}
		else
		{
			// @ToDo make inspect
		}

		if (
			$this->needGroupBySubTasks()
			&& $gridValue > 0
		)
		{
			return;
		}

		$filter = $this->filter->getOptions()->getFilter($this->filter->getFilters());
		if (
			array_key_exists('STATUS', $filter)
			&& is_array($filter['STATUS'])
			&& in_array(Status::IN_PROGRESS, $filter['STATUS'])
		)
		{
			unset($filter['STATUS']);
		}
		unset($filter['PRESET_ID']);
		unset($filter['FILTER_ID']);

		$defaultFilter = [
			'PROBLEM' => \CTaskListState::VIEW_TASK_CATEGORY_EXPIRED,
			'FILTER_APPLIED' => true,
			'FIND' => ''
		];

		if (
			array_diff($filter, $defaultFilter)
			|| array_diff($defaultFilter, $filter)
		)
		{
			return;
		}

		$groupId = isset($this->arParams['GROUP_ID']) ? (int) $this->arParams['GROUP_ID'] : 0;

		$counter = Counter::getInstance($userId);
		$counterValue = $counter->get(Counter\CounterDictionary::COUNTER_EXPIRED, $groupId);

		if ($gridValue === $counterValue)
		{
			return;
		}

		if ($gridValue && $this->arResult['ENABLE_NEXT_PAGE'])
		{
			return;
		}

		if (Counter\Queue\Queue::isInQueue($userId))
		{
			return;
		}

		if (Counter\Event\EventTable::hasLostEvents())
		{
			return;
		}

		$application = Application::getInstance();
		$application && $application->addBackgroundJob(
			['\Bitrix\Tasks\Internals\Counter\CounterController', 'recountForUser'],
			[$userId],
			Application::JOB_PRIORITY_LOW - 5
		);
	}

	/**
	 * @param string[] $memberFields Row fields with member ids to hydrate on top of the single user columns.
	 */
	private static function setUserData(array $list, array $memberFields = [])
	{
		$userIds = array_merge(array_column($list, 'CREATED_BY'), array_column($list, 'RESPONSIBLE_ID'));
		$memberIdsByRow = [];
		$allMemberIds = [];
		foreach ($list as $id => $row)
		{
			foreach ($memberFields as $memberField)
			{
				$memberIds = self::getMemberIds($row, $memberField);
				$memberIdsByRow[$id][$memberField] = $memberIds;
				foreach ($memberIds as $memberId)
				{
					$allMemberIds[] = $memberId;
				}
			}
		}

		$existingUserIds = self::loadExistingUserIds($allMemberIds);
		foreach ($memberIdsByRow as $id => $memberIdsByField)
		{
			foreach ($memberIdsByField as $memberField => $memberIds)
			{
				$memberIds = array_values(
					array_filter(
						$memberIds,
						static fn(int $memberId): bool => isset($existingUserIds[$memberId])
					)
				);
				$list[$id]['MEMBER_IDS'][$memberField] = $memberIds;

				foreach (array_slice($memberIds, 0, Task\Row\Content\MemberList::VISIBLE_MEMBERS_COUNT) as $memberId)
				{
					$userIds[] = $memberId;
				}
			}
		}
		$users = self::loadUserData($userIds);

		foreach ($list as $id => $row)
		{
			// A hard-deleted user is absent from the bulk load; the cell renderer degrades to an empty cell.
			$list[$id]['MEMBERS']['CREATED_BY'] = $users[$row['CREATED_BY']] ?? null;
			$list[$id]['MEMBERS']['RESPONSIBLE_ID'] = $users[$row['RESPONSIBLE_ID']] ?? null;

			foreach ($memberFields as $memberField)
			{
				$list[$id]['MEMBERS'][$memberField] = [];

				foreach (self::getInitialMemberIds($list[$id], $memberField) as $memberId)
				{
					if (isset($users[$memberId]))
					{
						$list[$id]['MEMBERS'][$memberField][$memberId] = $users[$memberId];
					}
				}
			}
		}

		return $list;
	}

	private static function getInitialMemberIds(array $row, string $memberField): array
	{
		return array_slice(
			self::getMemberIds($row, $memberField),
			0,
			Task\Row\Content\MemberList::VISIBLE_MEMBERS_COUNT
		);
	}

	private static function getMemberIds(array $row, string $memberField): array
	{
		$memberIds = $row['MEMBER_IDS'][$memberField] ?? $row[$memberField] ?? [];
		$memberIds = array_values(array_unique(array_map('intval', (array)$memberIds)));

		return array_values(array_filter($memberIds, static fn(int $memberId): bool => $memberId > 0));
	}

	private static function loadExistingUserIds(array $userIds): array
	{
		$userIds = array_values(array_unique(array_map('intval', $userIds)));
		$userIds = array_values(array_filter($userIds, static fn(int $userId): bool => $userId > 0));
		$externalAuthIds = array_diff(
			User::getArtificialExternalAuthIds(),
			[
				Mail\User::getExternalCode(),
				Replica\User::getExternalCode(),
				IMBot\User::getExternalCode(),
			]
		);

		$existingUserIds = [];
		foreach (array_chunk($userIds, self::USER_DATA_CHUNK_SIZE) as $userIdsChunk)
		{
			$filter = ['=ID' => $userIdsChunk];
			if (!empty($externalAuthIds))
			{
				$filter['!=EXTERNAL_AUTH_ID'] = $externalAuthIds;
			}

			$userRows = Main\UserTable::getList([
				'select' => ['ID'],
				'filter' => $filter,
			]);
			while ($user = $userRows->fetch())
			{
				$existingUserIds[(int)$user['ID']] = true;
			}
		}

		return $existingUserIds;
	}

	private static function loadUserData(array $userIds): array
	{
		$userIds = array_values(array_unique(array_map('intval', $userIds)));
		$userIds = array_values(array_filter($userIds, static fn(int $userId): bool => $userId > 0));
		$select = [
			'ID',
			'PERSONAL_PHOTO',
			'LOGIN',
			'NAME',
			'LAST_NAME',
			'SECOND_NAME',
			'TITLE',
			'EMAIL',
		];

		$users = [];
		foreach (array_chunk($userIds, self::USER_DATA_CHUNK_SIZE) as $userIdsChunk)
		{
			$users += User::getData($userIdsChunk, $select);
		}

		return $users;
	}

	private static function setLinkTypeData(array $list, int $relationToId): array
	{
		$dependentIds = array_column($list, 'ID');
		\Bitrix\Main\Type\Collection::normalizeArrayValuesByInt($dependentIds, false);

		$ganttLinkRepository = ServiceLocator::getInstance()->get(GanttLinkRepositoryInterface::class);
		$linkTypes = $ganttLinkRepository->getLinkTypes($relationToId, $dependentIds);

		foreach ($list as $id => $row)
		{
			$list[$id]['LINK_TYPE'] = $linkTypes[$id][$relationToId];
		}

		return $list;
	}

	/**
	 * @param int $userId
	 * @return bool
	 */
	private static function canSeeCounters(int $userId): bool
	{
		if (
			$userId === (int)User::getId()
			|| User::isAdmin()
			|| CTasks::IsSubordinate($userId, (int)User::getId())
		)
		{
			return true;
		}

		return false;
	}

	private static function setGroupData(array $list)
	{
		$groupIds = array_unique(array_column($list, 'GROUP_ID'));

		if (count($groupIds) === 1 && $groupIds[0] == 0)
		{
			return $list;
		}

		if (!Loader::includeModule('socialnetwork'))
		{
			return $list;
		}

		$query = new Query(\Bitrix\Socialnetwork\WorkgroupTable::getEntity());
		$query->setSelect(['ID', 'IMAGE_ID', 'AVATAR_TYPE', 'NAME', 'SCRUM_MASTER_ID']);
		$query->setFilter(['ID' => $groupIds]);

		$res = $query->exec();

		$groupData = [];
		while ($row = $res->fetch())
		{
			$groupData[$row['ID']] = $row;
		}

		foreach ($list as $id => $row)
		{
			$list[$id]['GROUP_NAME'] = (isset($groupData[$row['GROUP_ID']])) ? $groupData[$row['GROUP_ID']]['NAME'] : '';
			$list[$id]['GROUP_IMAGE_ID'] = (isset($groupData[$row['GROUP_ID']])) ? $groupData[$row['GROUP_ID']]['IMAGE_ID'] : 0;
			$list[$id]['GROUP_AVATAR_TYPE'] = (isset($groupData[$row['GROUP_ID']])) ? $groupData[$row['GROUP_ID']]['AVATAR_TYPE'] : '';
			$list[$id]['IS_SCRUM_PROJECT'] = (
				isset($groupData[$row['GROUP_ID']])
				&& !empty($groupData[$row['GROUP_ID']]['SCRUM_MASTER_ID'])
			);
		}

		return $list;
	}

	/**
	 * @return int
	 */
	private function getPageNum(): int
	{
		if (array_key_exists('clear_nav', $_REQUEST) && $_REQUEST['clear_nav'] == 'Y')
		{
			return 1;
		}
		if(isset($this->arParams['PAGE_NUMBER']) || isset($_REQUEST['page']))
		{
			$pageNum = (int)(isset($this->arParams['PAGE_NUMBER']) ? $this->arParams['PAGE_NUMBER'] : $_REQUEST['page']);
			if($pageNum < 0)
			{
				//Backward mode
				$offset = -($pageNum + 1);
				$total = Manager\Task::getCount($this->listParameters['filter'], $this->arParams['PROVIDER_PARAMETERS']);
				$pageNum = (int)(ceil($total / $this->getPageSize())) - $offset;
				if($pageNum <= 0)
				{
					$pageNum = 1;
				}
			}
			return $pageNum;
		}

		return $this->getPageNumFromStorage() ?? 1;
	}

	private function getPageNumFromStorage(): int
	{
		$app = \Bitrix\Main\Application::getInstance();
		if (method_exists($app, 'getLocalSession'))
		{
			$localStorage = $app->getLocalSession(self::STORAGE_KEY);
			if (!isset($localStorage[$this->arParams['GRID_ID']]))
			{
				return 0;
			}
			return $localStorage[$this->arParams['GRID_ID']];
		}

		if (isset($_SESSION[self::STORAGE_KEY][$this->arParams['GRID_ID']]))
		{
			return $_SESSION[self::STORAGE_KEY][$this->arParams['GRID_ID']];
		}

		return 0;
	}

	private function savePageNumToStorage(int $page)
	{
		$app = \Bitrix\Main\Application::getInstance();
		if (method_exists($app, 'getLocalSession'))
		{
			$localStorage = $app->getLocalSession(self::STORAGE_KEY);
			$localStorage->set($this->arParams['GRID_ID'], $page);
		}
		else
		{
			$_SESSION[self::STORAGE_KEY][$this->arParams['GRID_ID']] = $page;
		}
	}

	private static function setFilesCount(array $list)
	{
		if (Loader::includeModule('disk'))
		{
			$cntIds = ConnectorTask::getFilesCount(array_keys($list));
			foreach ($cntIds as $taskId => $count)
			{
				$list[$taskId]['COUNT_FILES'] = $count;
			}
		}

		return $list;
	}

	private static function setCheckListCount(array $list)
	{
		$query = new Query(Bitrix\Tasks\Internals\Task\CheckListTable::getEntity());
		$query->setSelect(['TASK_ID', 'IS_COMPLETE', new ExpressionField('CNT', 'COUNT(TASK_ID)')]);
		$query->setFilter(['TASK_ID' => array_keys($list), ]);
		$query->setGroup(['TASK_ID', 'IS_COMPLETE']);
		$query->registerRuntimeField('', new ReferenceField(
			'IT',
			Bitrix\Tasks\Internals\Task\CheckListTreeTable::class,
			Join::on('this.ID', 'ref.CHILD_ID')->where('ref.LEVEL', 1),
			['join_type' => 'INNER']
		));

		$res = $query->exec();
		while ($row = $res->fetch())
		{
			$checkList =& $list[$row['TASK_ID']]['CHECK_LIST'];
			$checkList[$row['IS_COMPLETE'] == 'Y' ? 'COMPLETE' : 'WORK'] = $row['CNT'];
		}

		return $list;
	}

	protected function getPageSize()
	{
		if ($this->exportAs)
		{
			return $this->exportStep;
		}

		$navParams = $this->grid->getOptions()->getNavParams(array('nPageSize' => 50));

		return (int)$navParams['nPageSize'];
	}

	private function processSubTaskCounters()
	{
		$counters = array();

		if ($this->needGroupBySubTasks())
		{
			$taskIds = array();
			foreach ($this->arResult['LIST'] as $item)
			{
				$taskIds[] = $item['ID'];
			}

			if (!empty($taskIds))
			{
				$params = $this->listParameters['filter'];
				unset($params['META:PARENT_ID_OR_NULL']);
				$rsCount = \CTasks::GetChildrenCount($params, $taskIds);
				while ($item = $rsCount->Fetch())
				{
					$counters[$item['PARENT_ID']] = $item['CNT'];
				}
			}
		}

		return $counters;
	}

	/**
	 * @param $taskId
	 * @param int $level
	 * @return array
	 */
	private function getSubTasks($taskId, int $level = 0): array
	{
		$subTasks = [];

		if (CTasks::getTaskSubTree($taskId))
		{
			$this->listParameters['filter']['PARENT_ID'] = $taskId;
			$getListParameters = [
				'select' => $this->getSelect(),
				'legacyFilter' => $this->listParameters['filter'],
				'order' => $this->getOrder(),
			];
			$level++;

			$parameters = $this->arParams['PROVIDER_PARAMETERS'];
			$parameters['TARGET_USER_ID'] = $this->arParams['USER_ID'];
			$mgrResult = Manager\Task::getList(User::getId(), $getListParameters, $parameters);
			if ($mgrResult['DATA'])
			{
				if (array_key_exists('TAG', array_flip($getListParameters['select'])))
				{
					$mgrResult['DATA'] = $this->mergeWithTags($mgrResult['DATA']);
				}

				foreach ($mgrResult['DATA'] as $item)
				{
					$item['__LEVEL'] = $level;
					$subTasks[] = $item;
					if ($sub = $this->getSubTasks($item['ID'], $level))
					{
						$subTasks = array_merge($subTasks, $sub);
					}
				}
			}
			unset($this->listParameters['filter']['PARENT_ID']);
		}

		return $subTasks;
	}

	protected function display()
	{
		global $APPLICATION;

		if ($this->errors->checkNoFatals())
		{
			if ($this->exportAs)
			{
				$APPLICATION->RestartBuffer();

				if ($this->arResult['GROUP_BY_SUBTASK'])
				{
					$list = [];
					foreach ($this->arResult['LIST'] as $item)
					{
						$list[] = $item;
						if ($subTasks = $this->getSubTasks($item['ID']))
						{
							$list = array_merge($list, $subTasks);
						}
					}
					$this->arResult['LIST'] = $list;
				}

				if ($this->exportHasStageColumn())
				{
					$this->arResult['LIST'] = $this->mergeWithStages($this->arResult['LIST']);
				}

				if ($this->exportAllColumns)
				{
					$taskIds = array_map(
						static fn(array $task): int => (int)$task['ID'],
						$this->arResult['LIST'],
					);
					$checkLists = (new CheckListExportService())->build($taskIds);

					foreach ($this->arResult['LIST'] as &$task)
					{
						$task['CHECKLIST_EXPORT'] = $checkLists[(int)$task['ID']] ?? [];
					}
					unset($task);
				}

				$totalCount = Manager\Task::getCount($this->listParameters['filter'], $this->arParams['PROVIDER_PARAMETERS']);
				$this->arResult['TOTAL_PAGES'] = (int) ceil($totalCount / $this->exportStep);
				$this->IncludeComponentTemplate('export_' . mb_strtolower($this->exportAs));
			}
			else
			{
				$this->includeComponentTemplate();
			}
		}
		else
		{
			foreach($this->errors as $error)
			{
				ShowError($error);
			}
		}
	}

	protected function addForbiddenError()
	{
		$this->errorCollection->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_NOT_ALLOWED'));
	}

	private function mergeWithMembers(array $tasks, string $memberType): array
	{
		if (empty($tasks))
		{
			return [];
		}
		$taskIds = array_map(static function (array $el): int {
			return (int)$el['ID'];
		}, $tasks);

		$auditorRows = MemberTable::getList([
			'select' => [
				'USER',
				'TASK_ID',
			],
			'filter' => [
				'@TASK_ID' => $taskIds,
				'=TYPE' => $memberType,
			],
		]);

		while ($row = $auditorRows->fetchObject())
		{
			$tasks[$row->getTaskId()][$memberType][] = $row->getUser()?->getName() . ' ' . $row->getUser()?->getLastName();
		}

		return $tasks;
	}

	private function mergeWithParentTask(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}
		$parentTaskIds = [];
		foreach ($tasks as $task)
		{
			$parentId = (int)$task['PARENT_ID'];
			if ($parentId !== 0 )
			{
				$parentTaskIds[] = $parentId;
			}
		}

		if (empty($parentTaskIds))
		{
			return $tasks;
		}

		$parentRows = TaskTable::getList([
			'select' => [
				'TITLE',
				'ID'
			],
			'filter' => [
				'@ID' => $parentTaskIds,
			],
		]);

		$parentTasks = [];
		while ($row = $parentRows->fetchObject())
		{
			$parentTasks[$row->getId()] = $row->getTitle();
		}

		foreach ($tasks as $task)
		{
			if ((int)$task['PARENT_ID'] === 0)
			{
				$task['PARENT_TITLE'] = '';
				continue;
			}

			$tasks[$task['ID']]['PARENT_TITLE'] = $parentTasks[$task['PARENT_ID']];
		}

		return $tasks;
	}

	/**
	 * Page columns of the export, resolved exactly as export_excel.php resolves them, so that the stage
	 * titles are only read for the exports that print the column. tasks.task.gantt and tasks.task.calendar
	 * share this display() but keep export templates of their own, with a fixed column set and no stage.
	 */
	private function exportHasStageColumn(): bool
	{
		$columns = array_key_exists('EXPORT_ALL', $this->arResult)
			? ($this->arResult['EXPORT_COLUMNS'] ?? [])
			: ($this->arParams['COLUMNS'] ?? [])
		;

		return in_array('STAGE_ID', (array)$columns, true);
	}

	/**
	 * Stage title of every exported row, as STAGE_NAME.
	 *
	 * STAGE_ID and GROUP_ID are read here by primary key instead of being added to the select: the select
	 * is what arParams['COLUMNS'] is built from, so any field taken for a calculation becomes an extra
	 * column of the file.
	 */
	private function mergeWithStages(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$taskIds = array_map(static function (array $el): int {
			return (int)$el['ID'];
		}, $tasks);

		$stageGroupIds = [];
		$meta = [];
		// The page size comes from the request, so the id list is chunked instead of going into one IN
		foreach (array_chunk($taskIds, self::STAGE_DATA_CHUNK_SIZE) as $taskIdsChunk)
		{
			$taskRows = TaskTable::getList([
				'select' => [
					'ID',
					'GROUP_ID',
					'STAGE_ID',
				],
				'filter' => [
					'@ID' => $taskIdsChunk,
				],
			]);
			while ($row = $taskRows->fetch())
			{
				$stageId = (int)$row['STAGE_ID'];
				$groupId = (int)$row['GROUP_ID'];
				$meta[(int)$row['ID']] = [
					'GROUP_ID' => $groupId,
					'STAGE_ID' => $stageId,
				];

				if ($stageId > 0 && $groupId > 0)
				{
					// A stage carried by the tasks of two groups belongs to neither of them for sure
					$knownGroupId = $stageGroupIds[$stageId] ?? $groupId;
					$stageGroupIds[$stageId] = $knownGroupId === $groupId ? $groupId : 0;
				}
			}
		}

		// The number of distinct stages grows with the same page size, so this list is chunked too
		$titles = [];
		foreach (array_chunk($stageGroupIds, self::STAGE_DATA_CHUNK_SIZE, true) as $stageGroupIdsChunk)
		{
			$titles += StagesTable::getTitlesByIds(array_keys($stageGroupIdsChunk), $stageGroupIdsChunk);
		}

		foreach ($tasks as $key => $task)
		{
			$taskId = (int)$task['ID'];
			$groupId = (int)($meta[$taskId]['GROUP_ID'] ?? 0);
			$stageId = (int)($meta[$taskId]['STAGE_ID'] ?? 0);

			if ($groupId <= 0)
			{
				$tasks[$key]['STAGE_NAME'] = '';
				continue;
			}

			if ($stageId <= 0)
			{
				$tasks[$key]['STAGE_NAME'] = StagesTable::getSystemStageTitle();
				continue;
			}

			// A stage of another board prints nothing: the grid leaves the cell of such a task empty too
			$tasks[$key]['STAGE_NAME'] = $titles[$stageId] ?? '';
		}

		return $tasks;
	}

	private function handleAnalytics()
	{
		$section = $this->request->get('ta_sec');

		if ($section === 'left_menu')
		{
			$isDemoEnabled = ProjectLimit::isFeatureEnabledByTrial();
			$analytics = Analytics::getInstance();
			$analytics->onTaskListView(
				event: $analytics::EVENT['tasks_projects_view'],
				params: ['p1' => 'isDemo_' . ($isDemoEnabled ? 'Y' : 'N')],
			);
		}
	}

}
