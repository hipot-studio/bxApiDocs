<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

require_once __DIR__ . '/scrummanager.php';

use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Errorable;
use Bitrix\Main\Config\Feature;
use \Bitrix\Main\Localization\Loc;
use \Bitrix\Main\Config\Option;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\UI\Filter\Options;
use \Bitrix\Main\Type\DateTime;
use \Bitrix\Main\Error;
use \Bitrix\Main\Loader;
use \Bitrix\Main\Application;

use Bitrix\Tasks\Component\Kanban\ScrumManager;
use Bitrix\Tasks\Control\Group\SetStage;
use Bitrix\Tasks\Control\Group\Stage\StageMover;
use Bitrix\Tasks\Control\Group\Stage\StageRelationRepository;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Control\Group\TaskControlFactory;
use Bitrix\Tasks\Feature\KanbanBulkActionsFeature;
use Bitrix\Tasks\GroupAction\ActionRegistry;
use Bitrix\Tasks\Helper\Analytics;
use Bitrix\Tasks\Integration\Bizproc\Listener;
use Bitrix\Tasks\Integration\Pull\PushCommand;
use Bitrix\Tasks\Integration\Socialnetwork\Context\Context;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\Internals\Task\EventGuid;
use Bitrix\Tasks\Internals\Task\Mark;
use Bitrix\Tasks\Internals\Task\MetaStatus;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\Kanban\StageDeletionService;
use \Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Kanban\TaskStageSelectionFilter;
use \Bitrix\Tasks\Kanban\TaskStageTable;
use \Bitrix\Tasks\Kanban\TimeLineTable;
use Bitrix\Tasks\Kanban\ProjectsTable;
use \Bitrix\Tasks\Helper\Filter;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Internals\Counter;
use \Bitrix\Tasks\Internals\Task;
use \Bitrix\Tasks\Internals\UserOption;
use \Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\Role\RoleDictionary;
use Bitrix\Tasks\Access\TaskStageAccessService;

use \Bitrix\Tasks\Integration\SocialNetwork;
use Bitrix\Tasks\Onboarding\DI\OnboardingContainer;
use Bitrix\Tasks\Promotion\KanbanFieldSort;
use Bitrix\Tasks\Promotion\TasksNewCard;
use Bitrix\Tasks\Promotion\TasksNewChatButton;
use Bitrix\Tasks\Provider\Query\TaskFilterBuilder;
use Bitrix\Tasks\Scrum\Form\ItemForm;
use Bitrix\Tasks\Scrum\Service\ItemService;
use Bitrix\Tasks\Scrum\Service\PushService;
use Bitrix\Tasks\Scrum\Service\SprintService;
use Bitrix\Tasks\Scrum\Service\TaskService;
use Bitrix\Tasks\Scrum\Service\KanbanService;
use Bitrix\Tasks\Scrum\Utility\ViewHelper;

use Bitrix\Tasks\V2\Internal\Integration\Socialnetwork\Service\FeatureService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\Service\Display\AbstractDisplayService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\DisplayFactory;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\Service\MemberService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\Service\CheckListService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\Service\TagService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\Service\FileService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\Service\LogService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\Service\TimeService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\Service\CounterService;
use Bitrix\Tasks\V2\Internal\Service\Kanban\Display\ViewModeType;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Task\Completion\TaskCompletionService;
use Bitrix\Tasks\V2\Internal\Service\Task\Completion\CheckListCompletionSnapshotService;
use Bitrix\Tasks\V2\Internal\Service\Task\Completion\CompletionConfig;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskAccessService;
use Bitrix\Tasks\V2\Internal\Access\Task\Status\CompletionAccessRule;

use Bitrix\Tasks\TourGuide;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Public\Command\Task\Kanban\AddTaskStageRelationCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Kanban\DeleteTaskStageRelationCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Kanban\MoveTaskCommand;

class TasksKanbanComponent extends \CBitrixComponent implements Controllerable, Errorable
{
	private const ORDER_OPTION = 'order_new_task_v2';

	/**
	 * Turns the column counters of the timeline view off for the whole portal (Mantis 196453).
	 */
	private const TIMELINE_COUNT_OFF_OPTION = 'timeline_kanban_count_off';
	private const FIELD_SORT_OPTION = 'kanban_field_sort';
	private const ORDER_FIELD = 'field';

	/**
	 * The axis the board falls back to: the menu offers it by an item of its own, above the rest.
	 */
	private const SORT_FIELD_ACTIVITY = 'ACTIVITY_DATE';

	/**
	 * Sorting axes of the personal views in menu order: selection key, value type and empty values policy.
	 */
	private const SORT_FIELDS = [
		'ACTIVITY_DATE' => ['select' => 'ACTIVITY_DATE', 'type' => 'datetime', 'emptyLast' => false],
		'ID' => ['select' => 'ID', 'type' => 'int', 'emptyLast' => false],
		'TITLE' => ['select' => 'TITLE', 'type' => 'string', 'emptyLast' => false],
		'DEADLINE' => ['select' => 'DEADLINE', 'type' => 'datetime', 'emptyLast' => true],
		'ORIGINATOR_NAME' => ['select' => 'CREATED_BY_LAST_NAME', 'type' => 'string', 'emptyLast' => true],
		'RESPONSIBLE_NAME' => ['select' => 'RESPONSIBLE_LAST_NAME', 'type' => 'string', 'emptyLast' => true],
		'PRIORITY' => ['select' => 'PRIORITY', 'type' => 'int', 'emptyLast' => false],
		'MARK' => ['select' => 'MARK', 'type' => 'mark', 'emptyLast' => true],
		'CREATED_DATE' => ['select' => 'CREATED_DATE', 'type' => 'datetime', 'emptyLast' => false],
		'START_DATE_PLAN' => ['select' => 'START_DATE_PLAN', 'type' => 'datetime', 'emptyLast' => true],
		'END_DATE_PLAN' => ['select' => 'END_DATE_PLAN', 'type' => 'datetime', 'emptyLast' => true],
	];

	/**
	 * Date axes whose value fillData() has already parsed into a card field.
	 */
	private const SORT_DATE_CARD_FIELDS = [
		'DEADLINE' => 'date_deadline',
		'CREATED_DATE' => 'date_view',
	];
	const TASK_TYPE_USER = 'user';
	const TASK_TYPE_GROUP = 'group';

	const DEF_PAGE_SIZE = 20;
	private const BULK_REFRESH_TASK_LIMIT = 50;

	const SESS_DATA_KEY = 'KANBAN_DATA';

	protected $filterInstance;

	protected $userId = 0;
	protected $timeOffset = 0;
	protected $taskType = '';
	protected $application = null;
	protected $select = array();
	protected $filter = array();
	protected $order = array();
	protected $listParams = array();
	protected $errors = array();
	protected $avatarSize = array('width' => 38, 'height' => 38);
	protected $previewSize = array('width' => 1000, 'height' => 1000);
	private ?array $activeFieldSort = null;
	private bool $activeFieldSortLoaded = false;
	private ?string $newTaskOrder = null;
	protected AbstractDisplayService $displayService;
	protected TimeService $timeService;
	protected TagService $tagsService;
	protected LogService $logsService;
	protected FileService $filesService;
	protected MemberService $membersService;
	protected CounterService $countersService;
	protected CheckListService $checkListService;

	/**
	 * Init class' vars, check conditions.
	 * @return bool
	 */
	protected function init()
	{
		static $init = null;

		if ($init !== null)
		{
			return $init;
		}

		$init = true;
		$params =& $this->arParams;
		$result =& $this->arResult;
		$this->application = $GLOBALS['APPLICATION'];
		$this->timeOffset = \CTimeZone::GetOffset();

		Loc::loadMessages($this->getFile());

		// check fatal errors
		if ($init && !$this->application)
		{
			$this->addError('TASK_LIST_TASK_NOT_INSTALLED');
			$init = false;
		}
		if ($init && !Loader::includeModule('tasks'))
		{
			$this->addError('TASK_LIST_TASK_NOT_INSTALLED');
			$init = false;
		}
		if ($init && !\CBXFeatures::IsFeatureEnabled('Tasks'))
		{
			$this->addError('TASK_LIST_NOT_AVAILABLE_IN_THIS_EDITION');
			$init = false;
		}
		if ($init && ($this->userId = (int) \Bitrix\Tasks\Util\User::getId()) <= 0)
		{
			$this->addError('TASK_LIST_ACCESS_DENIED_V2');
			$init = false;
		}

		// init vars or exit on fatal
		if (!$init)
		{
			return $init;
		}

		$projectFeatureService = new FeatureService();

		$this->initVars();

		// get data of user or group
		if ($this->taskType === static::TASK_TYPE_USER)
		{
			$result['USER'] = \CUser::GetByID($params['USER_ID'])->fetch();
			if (!$result['USER'])
			{
				$this->addError('TASK_LIST_USER_NOT_FOUND');
				$init = false;
			}
		}
		elseif ($this->taskType === static::TASK_TYPE_GROUP)
		{
			$result['GROUP'] = \CSocNetGroup::GetByID($params['GROUP_ID']);
			if (!$result['GROUP'])
			{
				$this->addError('TASK_LIST_GROUP_NOT_FOUND');
				$init = false;
			}
			// check sonet perms
			elseif (!$this->canReadGroupTasks($params['GROUP_ID']))
			{
				$messageAccessDeniedSuffix = (
					$projectFeatureService->isNewProjectsOn()
						? '_V3'
						: '_V2'
				);

				$this->addError('TASK_LIST_ACCESS_TO_GROUP_DENIED' . $messageAccessDeniedSuffix);
				$init = false;
			}
		}

		if (
			isset($this->arParams['GROUP_ID'])
			&& (int)$this->arParams['GROUP_ID'] > 0
			&& Loader::includeModule('socialnetwork')
		)
		{
			SocialNetwork::setLogDestinationLast(['SG' => [$this->arParams['GROUP_ID']]]);
		}

		$this->tagsService = new TagService();
		$this->timeService = new TimeService($this->userId);
		$this->checkListService = new CheckListService();
		$this->logsService = new LogService($this->userId);
		$this->filesService = new FileService($this->previewSize);
		$this->membersService = new MemberService();
		$this->countersService = new CounterService($this->userId, (int)$this->arParams['USER_ID']);

		$this->displayService = DisplayFactory::getInstance()->createDisplayService(
			$this->getViewModeType(),
			$this->userId,
		);

		return $init;
	}

	/**
	 * Set some vars.
	 */
	protected function initVars()
	{
		$params =& $this->arParams;

		// set from request
		$request = $this->request('params');
		$allowFromRequest = [
			'USER_ID', 'GROUP_ID', 'GROUP_ID_FORCED',
			'PERSONAL', 'TIMELINE_MODE', 'SPRINT_ID' , 'IS_COMPLETED_SPRINT'
		];
		foreach ($allowFromRequest as $code)
		{
			if (isset($request[$code]))
			{
				$params[$code] = $request[$code];
			}
		}

		// vars
		$params['SONET_LOAD'] = $sonetOn = Loader::includeModule('socialnetwork');
		$params['GROUP_ID_FORCED'] = $params['GROUP_ID_FORCED'] ?? false;
		$params['IS_AJAX'] = isset($params['IS_AJAX']) && $params['IS_AJAX'] === 'Y' ? 'Y' : 'N';
		$params['SET_TITLE'] = isset($params['SET_TITLE']) && $params['SET_TITLE'] === 'Y' ? 'Y' : 'N';
		$params['PERSONAL'] = isset($params['PERSONAL']) && $params['PERSONAL'] === 'Y' ? 'Y' : 'N';
		$params['TIMELINE_MODE'] = isset($params['TIMELINE_MODE']) && $params['TIMELINE_MODE'] === 'Y' ? 'Y' : 'N';
		$params['USER_ID'] = !isset($params['USER_ID']) || (int)$params['USER_ID'] <= 0 ? $this->userId : (int)$params['USER_ID'];
		$params['GROUP_ID'] = !isset($params['GROUP_ID']) || !$sonetOn ? 0 : max(0, (int)$params['GROUP_ID']);
		$params['SPRINT_ID'] = !isset($params['SPRINT_ID']) ? -1 : (int)$params['SPRINT_ID'];
		$params['IS_COMPLETED_SPRINT'] = ((isset($params['IS_COMPLETED_SPRINT']) && $params['IS_COMPLETED_SPRINT'] === 'Y') ? 'Y' : 'N');
		$params['~NAME_TEMPLATE'] = !isset($params['~NAME_TEMPLATE'])
									? \CSite::GetNameFormat(false)
									: str_replace(array('#NOBR#', '#/NOBR#'), array('', ''), trim($params['~NAME_TEMPLATE']));

		$params['IS_SCRUM'] = false;

		$scrumManager = new ScrumManager($params['GROUP_ID']);
		if ($scrumManager->isScrumProject())
		{
			StagesTable::setWorkMode(StagesTable::WORK_MODE_ACTIVE_SPRINT);

			if ($params['SPRINT_ID'] >= 0)
			{
				$params['SPRINT_SELECTED'] = 'Y';
			}
			else
			{
				$params['SPRINT_ID'] = 0;
				$params['SPRINT_SELECTED'] = 'N';
			}

			$params['IS_SCRUM'] = true;

			$viewHelper = new ViewHelper($this->getSiteId());

			$params['IS_ACTIVE_SPRINT'] = ($viewHelper->getActiveView($params['GROUP_ID']) === 'active_sprint' ? 'Y' : 'N');
		}

		// force set last user group
		if ($params['PERSONAL'] === 'Y')
		{
			if ($params['GROUP_ID'] > 0)
			{
				$params['GROUP_ID_FORCED'] = true;
			}
			$this->arParams['STAGES_ENTITY_ID'] = $params['USER_ID'];
			if ($this->arParams['TIMELINE_MODE'] === 'Y')
			{
				StagesTable::setWorkMode(StagesTable::WORK_MODE_TIMELINE);
			}
			else
			{
				StagesTable::setWorkMode(StagesTable::WORK_MODE_USER);
			}
		}
		else if ($params['SPRINT_ID'] >= 0)
		{
			$this->arParams['STAGES_ENTITY_ID'] = $params['SPRINT_ID'];
		}
		else
		{
			if ($params['GROUP_ID'] == 0 && $sonetOn)
			{
				$params['GROUP_ID'] = $this->getLastGroupId();
				$params['GROUP_ID_FORCED'] = true;
			}
			else
			{
				if (isset($params['GROUP_ID_FORCED']))
				{
					$params['GROUP_ID_FORCED'] = (boolean)$params['GROUP_ID_FORCED'];
				}
			}
			$this->arParams['STAGES_ENTITY_ID'] = $params['GROUP_ID'];
			StagesTable::setWorkMode(StagesTable::WORK_MODE_GROUP);
		}

		// preview sizes
		if (isset($params['PREVIEW_WIDTH']) && $params['PREVIEW_WIDTH'] > 0)
		{
			$this->previewSize['width'] = $params['PREVIEW_WIDTH'];
		}
		if (isset($params['PREVIEW_HEIGHT']) && $params['PREVIEW_HEIGHT'] > 0)
		{
			$this->previewSize['height'] = $params['PREVIEW_HEIGHT'];
		}

		// sonet group
		if ($params['GROUP_ID'] > 0)
		{
			$this->taskType = static::TASK_TYPE_GROUP;
		}
		else
		{
			$this->taskType = static::TASK_TYPE_USER;
		}

		if (StagesTable::getWorkMode() === StagesTable::WORK_MODE_ACTIVE_SPRINT)
		{
			$taskService = new TaskService($params['USER_ID'], $this->application);
			$this->filterInstance = $taskService->getFilterInstance(
				$this->arParams['GROUP_ID'],
				$this->arParams['IS_COMPLETED_SPRINT'] === 'Y' ? 'complete' : 'active'
			);
		}
		else
		{
			$this->filterInstance = Filter::getInstance($this->arParams["USER_ID"], $this->arParams["GROUP_ID"]);
		}

		$this->arParams['DEFAULT_ROLEID'] = $this->filterInstance->getDefaultRoleId();
		$this->arResult['DEFAULT_PRESET_KEY'] = $this->filterInstance->getDefaultPresetKey();


		// navigation
		if (!isset($params['ITEMS_COUNT']))
		{
			$params['ITEMS_COUNT'] = static::DEF_PAGE_SIZE;
		}
		// temporary we set DEF_PAGE_SIZE always
		$params['ITEMS_COUNT'] = static::DEF_PAGE_SIZE;
		if (!isset($params['ITEMS_PAGE']))
		{
			$params['ITEMS_PAGE'] = 1;
		}

		// external filter
		if (isset($params['FILTER']) && is_array($params['FILTER']))
		{
			$this->filter = $params['FILTER'];
		}

		// pathes
		$params['~PATH_TO_USER_PROFILE'] = !isset($params['~PATH_TO_USER_PROFILE']) || trim($params['~PATH_TO_USER_PROFILE']) == ''
									? $this->getPage() . '?page=user_profile&user_id=#user_id#'
									: trim($params['~PATH_TO_USER_PROFILE']);
		$params['~PATH_TO_USER_TASKS'] = !isset($params['~PATH_TO_USER_TASKS']) || trim($params['~PATH_TO_USER_TASKS']) == ''
									? Option::get('tasks', 'paths_task_user', null, SITE_ID)
									: trim($params['~PATH_TO_USER_TASKS']);
		$params['~PATH_TO_USER_TASKS_TASK'] = !isset($params['~PATH_TO_USER_TASKS_TASK']) || trim($params['~PATH_TO_USER_TASKS_TASK']) == ''
									? Option::get('tasks', 'paths_task_user_action', null, SITE_ID)
									: trim($params['~PATH_TO_USER_TASKS_TASK']);
		$params['~PATH_TO_USER_TASKS_TEMPLATES'] = !isset($params['~PATH_TO_USER_TASKS_TEMPLATES']) || trim($params['~PATH_TO_USER_TASKS_TEMPLATES']) == ''
									? $this->getPage() . '?page=user_templates&user_id=#user_id#'
									: trim($params['~PATH_TO_USER_TASKS_TEMPLATES']);
		$params['~PATH_TO_GROUP_TASKS'] = !isset($params['~PATH_TO_GROUP_TASKS']) || trim($params['~PATH_TO_GROUP_TASKS']) == ''
									? Option::get('tasks', 'paths_task_group', null, SITE_ID)
									: trim($params['~PATH_TO_GROUP_TASKS']);
		$params['~PATH_TO_GROUP_TASKS_TASK'] = !isset($params['~PATH_TO_GROUP_TASKS_TASK']) || trim($params['~PATH_TO_GROUP_TASKS_TASK']) == ''
									? Option::get('tasks', 'paths_task_group_action', null, SITE_ID)
									: trim($params['~PATH_TO_GROUP_TASKS_TASK']);

		// replace for id
		if ($this->taskType == static::TASK_TYPE_USER || $params['GROUP_ID_FORCED'])
		{
			$params['~PATH_TO_TASKS'] = str_replace('#user_id#', $params['USER_ID'], $params['~PATH_TO_USER_TASKS']);
			$params['~PATH_TO_TASKS_TASK'] = str_replace('#user_id#', $params['USER_ID'], $params['~PATH_TO_USER_TASKS_TASK']);
		}
		elseif ($this->taskType == static::TASK_TYPE_GROUP)
		{
			$params['~PATH_TO_TASKS'] = str_replace('#group_id#', $params['GROUP_ID'], $params['~PATH_TO_GROUP_TASKS']);
			$params['~PATH_TO_TASKS_TASK'] = str_replace('#group_id#', $params['GROUP_ID'], $params['~PATH_TO_GROUP_TASKS_TASK']);
		}
		$params['~PATH_TO_TEMPLATES'] = str_replace('#user_id#', $this->userId, $params['~PATH_TO_USER_TASKS_TEMPLATES']);

		$this->arResult['CALENDAR_SETTINGS'] = [];
		$deadlineTimeSettings = \CUserOptions::getOption('tasks.bx.calendar.deadline', 'time_visibility', []);
		$this->arResult['CALENDAR_SETTINGS']['deadlineTimeVisibility'] = (
			(isset($deadlineTimeSettings['visibility']) && $deadlineTimeSettings['visibility'] == 'Y') ? 'Y' : 'N'
		);

		$this->arResult['IS_TOOL_AVAILABLE'] = $this->isToolAvailable();
		$this->setPromoParams();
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

	private function isToolAvailable(): bool
	{
		return Container::getInstance()->getToolService()->isBaseTasksAvailable();
	}

	/**
	 * Returns all members of tasks.
	 * @param array $taskData Task data (single item from $this->getData).
	 * @return array
	 */
	protected function getMembersTask(array $taskData): array
	{
		$members = [];

		// author and responsible
		$members[] = $taskData['data']['author']['id'] ?? null;
		$members[] = $taskData['data']['responsible']['id'] ?? null;

		// other task members
		$res = \CTaskMembers::getList(
			[],
			['TASK_ID' => $taskData['id']]
		);
		while ($row = $res->fetch())
		{
			$members[] = $row['USER_ID'];
		}

		// group members
		if ($this->arParams['GROUP_ID'])
		{
			$groupMembers = SocialNetwork\User::getUsersCanPerformOperation(
				$this->arParams['GROUP_ID'],
				'view_all'
			);
			$members = array_unique(array_merge($members, $groupMembers));
		}

		return $members;
	}

	/**
	 * Check access to group tasks for current user.
	 * @param int $groupId Id of group.
	 * @return boolean
	 */
	protected function canReadGroupTasks($groupId)
	{
		return \Bitrix\Tasks\Integration\SocialNetwork\Group::canReadGroupTasks($this->userId, $groupId);
	}

	/**
	 * Check access to sort tasks for current user.
	 * @return boolean
	 */
	protected function canSortTasks()
	{
		static $access = null;

		if ($access !== null)
		{
			return $access;
		}

		$groupId = $this->arParams['GROUP_ID'];

		if ($this->arParams['PERSONAL'] === 'Y')
		{
			$access = $this->isAdmin();
		}
		elseif ($groupId > 0)
		{
			$featurePerms = \CSocNetFeaturesPerms::CurrentUserCanPerformOperation(SONET_ENTITY_GROUP, array($groupId), 'tasks', 'sort');
			$access = is_array($featurePerms) && isset($featurePerms[$groupId]) && $featurePerms[$groupId];
		}
		else
		{
			$access = $this->isAdmin();
		}

		return $access;
	}

	protected function canEditTaskStage(int $taskId): bool
	{
		return (new TaskStageAccessService())->canMove(
			$this->userId,
			$taskId,
			$this->arParams['PERSONAL'] === 'Y',
		);
	}

	/**
	 * Check access to create tasks for current user.
	 * @return boolean
	 */
	protected function canCreateTasks()
	{
		if (!\Bitrix\Tasks\Util\Restriction::canManageTask())
		{
			return false;
		}
		if ($this->taskType == static::TASK_TYPE_GROUP)
		{
			$groupId = $this->arParams['GROUP_ID'];
			$featurePerms = \CSocNetFeaturesPerms::CurrentUserCanPerformOperation(SONET_ENTITY_GROUP, array($groupId), 'tasks', 'create_tasks');
			return is_array($featurePerms) && isset($featurePerms[$groupId]) && $featurePerms[$groupId];
		}
		return true;
	}

	/**
	 * Get admins and group moderators.
	 * @return array
	 */
	protected function getAdmins()
	{
		$users = array();
		// site admins
		$res = \Bitrix\Main\UserGroupTable::getList(array(
			'filter' => array(
				'GROUP_ID' => 1
			)
		));
		while ($row = $res->fetch())
		{
			$users[] = $row['USER_ID'];
		}
		// group admins
		if ($this->arParams['SONET_LOAD'])
		{
			$res = \CSocNetUserToGroup::GetList(
				array(),
				array(
					'GROUP_ID' => $this->arParams['GROUP_ID'],
					'ROLE' => array(
						SONET_ROLES_OWNER,
						SONET_ROLES_MODERATOR
					),
					'USER_ACTIVE' => 'Y',
					'GROUP_ACTIVE' => 'Y'
				),
				false, false,
				array(
					'USER_ID'
				)
			);
			while ($row = $res->fetch())
			{
				$users[] = $row['USER_ID'];
			}
		}

		if (!empty($users))
		{
			$res = \CUser::GetList(
					'timestamp_x',
					'desc',
					array(
						'ID' => implode(' | ', $users),
						'ACTIVE' => 'Y',
						'!ID' => $this->userId
					),
					[
						'FIELDS' => [
							'ID',
							'PERSONAL_PHOTO',
							'LOGIN', 'NAME', 'LAST_NAME',
							'SECOND_NAME', 'TITLE', 'EMAIL'
						]
					]
			);
			$users = array();
			while ($row = $res->fetch())
			{
				if ($row['PERSONAL_PHOTO'])
				{
					$row['PERSONAL_PHOTO'] = \CFile::ResizeImageGet(
						$row['PERSONAL_PHOTO'],
						$this->avatarSize,
						BX_RESIZE_IMAGE_EXACT
					);
					if ($row['PERSONAL_PHOTO'])
					{
						$row['PERSONAL_PHOTO'] = $row['PERSONAL_PHOTO']['src'];
					}
				}
				$users[$row['ID']] = array(
					'id' => $row['ID'],
					'name' => \CUser::FormatName(
						$this->arParams['~NAME_TEMPLATE'],
						$row, true, false
					),
					'img' => $row['PERSONAL_PHOTO']
				);
			}
		}

		return $users;
	}

	/**
	 * Get last by activity group id.
	 * @return int
	 */
	protected function getLastGroupId()
	{
		$lastGroupId = 0;

		if (!$this->arParams['SONET_LOAD'])
		{
			return $lastGroupId;
		}

		return \Bitrix\Tasks\Integration\SocialNetwork\Group::getLastViewedProject($this->userId);
	}

	/**
	 * Is debug hit?
	 * @return boolean
	 */
	protected function isDebug()
	{
		return $this->request('debug') == 'Y';
	}

	/**
	 * Get request-var for http-hit.
	 * @param string $var Request-var code.
	 * @return mixed
	 */
	protected function request($var)
	{
		static $request = null;

		if ($request === null)
		{
			$context = Application::getInstance()->getContext();
			$request = $context->getRequest();
		}

		return $request->get($var);
	}

	/**
	 * Reload current page.
	 * @param array $deleteParams Params to delete from uri.
	 * @return void
	 */
	protected function reloadPage(array $deleteParams = array())
	{
		$context = Application::getInstance()->getContext();
		$uri = new \Bitrix\Main\Web\Uri($context->getRequest()->getRequestUri());
		\LocalRedirect($uri->deleteParams($deleteParams)->getUrl(), true);
	}

	/**
	 * Get current page.
	 * @return string
	 */
	protected function getPage()
	{
		static $page = null;
		if ($page === null)
		{
			$context = Application::getInstance()->getContext();
			$request = $context->getRequest();
			$uri = new \Bitrix\Main\Web\Uri($request->getRequestUri());
			$page = $uri->getPath();
		}
		return $page;
	}

	/**
	 * Get current URI.
	 * @return string
	 */
	protected function getURI()
	{
		static $uri = null;
		if ($uri === null)
		{
			$context = Application::getInstance()->getContext();
			$request = $context->getRequest();
			$uri = new \Bitrix\Main\Web\Uri($request->getRequestUri());
		}
		return $uri;
	}

	/**
	 * Get __FILE__.
	 * @return string
	 */
	protected function getFile()
	{
		return __FILE__;
	}

	/**
	 * Get current errors.
	 * @param bool $string Convert Errors to string.
	 * @return array
	 */
	protected function getErrorsOld($string = true)
	{
		if ($string)
		{
			$errors = array();
			foreach ($this->errors as $error)
			{
				$errors[] = $error->getMessage();
			}
			return $errors;
		}

		return $this->errors;
	}

	/**
	 * Add one more error.
	 * @param string $code Code of error (lang code).
	 * @return void
	 */
	protected function addError($code)
	{
		$message = Loc::getMessage($code);
		$this->errors[] = new Error(!empty($message) ? $message : $code, $code);
	}

	/**
	 * Copy error from other instance.
	 * @param array $errors Array of Error.
	 * @return void
	 */
	protected function copyError(array $errors)
	{
		foreach ($errors as $error)
		{
			$this->errors[] = new Error(
				$error->getMessage(),
				$error->getCode()
			);
		}
	}

	/**
	 * I am the owner of this list?
	 * @return bool
	 */
	protected function itsMyTasks()
	{
		return (
					$this->taskType == static::TASK_TYPE_USER &&
					$this->userId == $this->arParams['USER_ID']
				)
				||
				(
					$this->userId == $this->arParams['USER_ID'] &&
					$this->arParams['GROUP_ID_FORCED']
				);
	}

	/**
	 * Current user is admin for this Kanban?
	 * @return bool
	 */
	protected function isAdmin()
	{
		if ($this->arParams['PERSONAL'] == 'Y')
		{
			return $this->itsMyTasks();
		}

		if ($this->taskType == static::TASK_TYPE_GROUP)
		{
			$right = \CSocNetUserToGroup::GetUserRole($this->userId, $this->arParams['GROUP_ID']);
			if ($right == SONET_ROLES_OWNER || $right == SONET_ROLES_MODERATOR)
			{
				return true;
			}
		}

		return $GLOBALS['USER']->isAdmin() || \Bitrix\Tasks\Integration\Bitrix24\User::isAdmin();
	}

	/**
	 * Get select array.
	 * @return array
	 */
	protected function getSelect()
	{
		// by default
		$this->select[] = 'ID';
		$this->select = array_merge(
			$this->select,
			[
				'TITLE',
				'REAL_STATUS',
				'PRIORITY',
				'DEADLINE',
				'DATE_START',
				'END_DATE_PLAN',
				'CREATED_DATE',
				'CREATED_BY',
				'RESPONSIBLE_ID',
				'AUDITORS',
				'ACCOMPLICES',
				'ALLOW_CHANGE_DEADLINE',
				'ALLOW_TIME_TRACKING',
				'TIME_SPENT_IN_LOGS',
				'TIME_ESTIMATE',
				'STAGE_ID',
				'IS_MUTED',
				'GROUP_ID',
				'FLOW_ID',
				'PARENT_ID',
				'MARK',
				'UF_CRM_TASK',
			]
		);

		if (($fieldSort = $this->getActiveFieldSort()))
		{
			$this->select[] = self::SORT_FIELDS[$fieldSort['field']]['select'];
		}

		$this->select = array_unique($this->select);

		return $this->select;
	}

	/**
	 * Add one item to the filter.
	 * @param string $key Key for select.
	 * @return void
	 */
	protected function addSelect($key)
	{
		$this->filter[] = $key;
	}

	/**
	 * Get filter array.
	 * @return array
	 */
	protected function getFilter(): array
	{
		static $filling = false;

		if ($filling)
		{
			return $this->filter;
		}

		$filling = true;

		$params =& $this->arParams;
		$filter =& $this->filter;

		$uiFilter = $this->filterInstance->process();
		$filter = array_merge($filter, $uiFilter);
		$filter = (new TaskStageSelectionFilter())->buildBoardFilter(
			$filter,
			StageBoardContext::fromComponentParams($params),
		);

		return $filter;
	}

	/**
	 * Add one item to the filter.
	 * @param string $key Key for filter.
	 * @param string $value Value for filter.
	 * @return void
	 */
	protected function addFilter($key, $value)
	{
		$this->filter[$key] = $value;
	}

	/**
	 * Remove one item to the filter.
	 * @param string $key Key for filter.
	 * @return void
	 */
	protected function deleteFilter(string $key): void
	{
		if (isset($this->filter[$key]))
		{
			unset($this->filter[$key]);
		}
	}

	/**
	 * Set page id / page number.
	 * @param int $id Page id.
	 * @return void
	 */
	protected function setPageId($id)
	{
		$this->arParams['ITEMS_PAGE'] = $id;
	}

	/**
	 * Returns order array.
	 * @return array
	 */
	protected function getOrder()
	{
		$fieldSort = $this->getActiveFieldSort();

		if ($fieldSort)
		{
			$this->order = static::getFieldOrder($fieldSort['field'], $fieldSort['direction']);
		}
		elseif (in_array($this->getNewTaskOrder(), ['actual', self::ORDER_FIELD], true))
		{
			$this->order = [
				'ACTIVITY_DATE' => 'desc',
				'ID' => 'asc'
			];
		}
		else
		{
			$this->order = [
				'SORTING_ORDER' => 'ASC',
				'STATUS_COMPLETE' => 'ASC',
				'DEADLINE' => 'ASC,NULLS',
				'ID' => 'ASC'
			];
		}

		return $this->order;
	}

	/**
	 * Returns selection order for the field sort mode.
	 * @param string $field Sort axis.
	 * @param string $direction asc or desc.
	 * @return array
	 */
	protected static function getFieldOrder(string $field, string $direction): array
	{
		$sort = self::SORT_FIELDS[$field]['emptyLast']
			? $direction . ',' . TaskQuery::SORT_MODIFIER_EMPTY_LAST
			: $direction;

		$order = [$field => $sort];
		if ($field !== 'ID')
		{
			$order['ID'] = 'asc';
		}

		return $order;
	}

	/**
	 * Get nav and other list params.
	 * @return array
	 */
	protected function getListParams()
	{
		$this->listParams['NAV_PARAMS'] = array(
			'nPageSize' => $this->arParams['ITEMS_COUNT'],
			'iNumPage' => $this->arParams['ITEMS_PAGE'],
			'bDescPageNumbering' => false,
			'NavShowAll' => false,
			'bShowAll' => false
		);
		// personl sort
		if (
			$this->arParams['PERSONAL'] !== 'Y' &&
			$this->taskType == static::TASK_TYPE_GROUP
		)
		{
			$this->listParams['SORTING_GROUP_ID'] = $this->arParams['GROUP_ID'];
		}
		return $this->listParams;
	}

	/**
	 * Make query like ORM.
	 * @param array $params Params with order, filter, nav, select keys.
	 * @param bolean $asIs Return result as is.
	 * @return array
	 */
	protected function getList(array $params, $asIs = false)
	{
		// if personal, we look at another field
		if (
			(
				$this->arParams['PERSONAL'] === 'Y' ||
				$this->arParams['SPRINT_ID'] > 0
			)
			&&
			isset($params['filter']['STAGE_ID'])
		)
		{
			$params['filter']['STAGES_ID'] = $params['filter']['STAGE_ID'];
			unset($params['filter']['STAGE_ID']);
		}

		if (array_key_exists('USER_ID', $this->arParams))
		{
			$params['navigate']['TARGET_USER_ID'] = $this->arParams['USER_ID'];
		}


		[$rows, $res] = CTaskItem::fetchList(
			$this->userId,
			($params['order'] ?? []),
			($params['filter'] ?? []),
			($params['navigate'] ?? []),
			($params['select'] ?? [])
		);

		$taskIds = [];
		foreach ($rows as $row)
		{
			$id = $row->getId();
			$taskIds[$id] = $id;
		}

		(new \Bitrix\Tasks\Access\AccessCacheLoader())->preload($this->userId, $taskIds);

		return ($asIs ? [$rows, $res] : $rows);
	}

	private function preparePersonalUnplannedFilter(
		array $filter,
		array $column,
		int $newStageId,
		array $ownerStageIds
	): array
	{
		if (
			$this->arParams['PERSONAL'] !== 'Y'
			|| $this->arParams['TIMELINE_MODE'] === 'Y'
			|| StagesTable::getWorkMode() !== StagesTable::WORK_MODE_USER
			|| $column['SYSTEM_TYPE'] !== StagesTable::SYS_TYPE_NEW
		)
		{
			return $filter;
		}

		return (new TaskStageSelectionFilter())->buildPersonalUnplannedFilter(
			$filter,
			$newStageId,
			$ownerStageIds,
		);
	}

	/**
	 * Fill data-array with files count and background.
	 * @param array $items Task items.
	 * @return array
	 */
	protected function getFiles(array $items)
	{
		return $this->filesService->getFiles($items);
	}

	/**
	 * Fill data-array with checklist counts.
	 * @param array $items Task items.
	 * @return array
	 */
	protected function getCheckList(array $items)
	{
		return $this->checkListService->getCheckList($items);
	}

	/**
	 * Fill data-array with tags.
	 * @param array $items Task items.
	 * @return array
	 */
	protected function getTags(array $items)
	{
		return $this->tagsService->getTags($items);
	}

	/**
	 * Fill data-array with time starting delta.
	 * @param array $items Task items.
	 * @return array
	 */
	protected function getTimeStarted(array $items)
	{
		return $this->timeService->getTimeStarted($items);
	}

	/**
	 * Fill data-array with new log-data.
	 * @param array $items Task items.
	 * @return array
	 */
	protected function getNewLog(array $items)
	{
		return $this->logsService->getNewLog($items);
	}

	/**
	 * Get info about users.
	 * @param array $items Task items.
	 * @return array
	 */
	protected function getUsers(array $items)
	{
		return $this->membersService->getUsers($items);
	}

	/**
	 * @param array $taskData
	 * @return array
	 */
	protected function getDeadlineProps(array $taskData): array
	{
		$deadline = new Bitrix\Tasks\Grid\Task\Row\Content\Date\Deadline($taskData);

		$rawValue = $deadline->formatDate($taskData['DEADLINE']);

		$state = $deadline->getDeadlineStateData();

		return [
			'rawValue' => $rawValue,
			'value' => $state['text'] ?? $rawValue,
			'design' => $state['design'] ?? 'outline',
			'clickable' => $state['clickable'] ?? true,
		];
	}

	/**
	 * @param int $userId
	 * @param array $taskData
	 * @return bool
	 */
	protected function isMember(int $userId, array $taskData): bool
	{
		$members = array_unique(
			array_merge(
				[$taskData['CREATED_BY'], $taskData['RESPONSIBLE_ID']],
				$taskData['ACCOMPLICES'],
				$taskData['AUDITORS']
			)
		);
		$members = array_map('intval', $members);

		return in_array($userId, $members, true);
	}

	/**
	 * @param string $date
	 * @return int
	 */
	protected function getDateTimestamp($date): int
	{
		$timestamp = MakeTimeStamp($date);

		if ($timestamp === false && isset($date))
		{
			$timestamp = strtotime($date);
			if ($timestamp !== false)
			{
				$timestamp += CTimeZone::GetOffset()
					- \Bitrix\Tasks\Util\Type\DateTime::createFromTimestamp($timestamp)->getSecondGmt();
			}
		}

		return $timestamp;
	}

	/**
	 * @param int $timestamp
	 * @return bool
	 */
	protected function isExpired(int $timestamp): bool
	{
		return $timestamp && ($timestamp <= $this->getNow());
	}

	/**
	 * @return int
	 */
	protected function getNow(): int
	{
		return (new \Bitrix\Tasks\Util\Type\DateTime())->getTimestamp() + CTimeZone::GetOffset($this->userId);
	}

	/**
	 * Send handler event.
	 * @param string $codeEvent Code of event.
	 * @param mixed $data Data for event.
	 * @return array
	 */
	protected function sendEvent($codeEvent, $data)
	{
		$event = new \Bitrix\Main\Event('tasks', $codeEvent, array(
			'DATA' => $data,
		));
		$event->send();
		foreach ($event->getResults() as $result)
		{
			if ($result->getResultType() != \Bitrix\Main\EventResult::ERROR)
			{
				if (($modified = $result->getModified()))
				{
					if (isset($modified['DATA']))
					{
						$data = $modified['DATA'];
					}
				}
			}
		}

		return $data;
	}

	/**
	 * Get demo columns.
	 * @param int $viewId View id.
	 * @return array
	 */
	protected function getDemoColumns($viewId)
	{
		$columns = array();

		foreach (StagesTable::getStages($viewId) as $stage)
		{
			$columns[] = array(
				'id' => -1 * $stage['ID'],
				'name' => $stage['TITLE'],
				'color' => $stage['COLOR'],
				'type' => $stage['SYSTEM_TYPE'],
				'sort' => $stage['SORT'],
				'total' => 0,
				'canSort' => true
			);
		}

		return $columns;
	}

	/**
	 * Whether the portal turned the column counters of the timeline view off.
	 *
	 * Without a total the column has to page by asking for the next page until an empty one comes back,
	 * which only the autoPagination mode of the kanban column does. That mode came with main 25.700.0
	 * (Mantis 196538), and the update declares it in version_control.txt, so the option needs no
	 * version check here: where this code runs, the mode is there.
	 */
	private function isTimelineCountDisabled(): bool
	{
		return Option::get('tasks', self::TIMELINE_COUNT_OFF_OPTION, 'N') === 'Y';
	}

	/**
	 * Base method for getting columns.
	 * @param bool $assoc Return as associative.
	 * @return array
	 */
	protected function getColumns(bool $assoc = false): array
	{
		$columns = [];
		$counts = [];
		$filteredStages = [];
		$timeLineMode = $this->arParams['TIMELINE_MODE'] === 'Y';
		$viewModeForAnalytics = Analytics::getInstance($this->arParams['USER_ID'], $this->arParams['GROUP_ID'] ?? 0)->getViewStateName();
		$filter = $this->getFilter();
		$stageList = StagesTable::getStages($this->arParams['STAGES_ENTITY_ID']);
		$ownerStageIds = array_map(
			static fn (array $stage): int => (int)$stage['ID'],
			array_values($stageList)
		);

		if (
			StagesTable::getWorkMode() === StagesTable::WORK_MODE_GROUP
			|| StagesTable::getWorkMode() === StagesTable::WORK_MODE_ACTIVE_SPRINT
		)
		{
			if (!empty($filter['::SUBFILTER-STAGE_ID']) && is_array($filter['::SUBFILTER-STAGE_ID']['STAGE_ID']))
			{
				$filteredStages = $this->getFilteredStages(
					$filter['::SUBFILTER-STAGE_ID']['STAGE_ID'],
					$stageList
				);

				// the counter and the cards must be built on the same set of stages
				$filter['::SUBFILTER-STAGE_ID']['STAGE_ID'] = $filteredStages;
				$this->filter['::SUBFILTER-STAGE_ID']['STAGE_ID'] = $filteredStages;
			}
		}

		// get counts
		$countDisabled = $timeLineMode && $this->isTimelineCountDisabled();
		$timeLineCounts = null;
		if ($timeLineMode)
		{
			$timeLineCounts = $countDisabled
				? null
				: StagesTable::getTimelineStagesCount($stageList, $filter, $this->userId);
		}
		else
		{
			$counts = StagesTable::getStagesCount(
				$stageList,
				$filter,
				$this->arParams['USER_ID'] ?: false
			);
		}

		// get columns
		foreach ($stageList as $stage)
		{
			$count = 0;

			if (!empty($filteredStages) && !in_array($stage['ID'], $filteredStages))
			{
				continue;
			}

			// nothing is counted while the counters are off: the column goes to the client without a total
			if (!$countDisabled)
			{
				if ($stage['ADDITIONAL_FILTER'])
				{
					if ($timeLineCounts === null)
					{
						$filterTmp = array_merge(
							$filter,
							$stage['ADDITIONAL_FILTER']
						);
						$count = CTasks::GetCountInt($filterTmp);
					}
					else
					{
						$count = $timeLineCounts[(int)$stage['ID']] ?? 0;
					}
				}
				else
				{
					$stages = (array)StagesTable::getStageIdByCode(
						$stage['ID'],
						$this->arParams['STAGES_ENTITY_ID']
					);
					foreach ($stages as $stId)
					{
						if (isset($counts[$stId]))
						{
							$count += $counts[$stId];
						}
					}
				}
			}

			$personalUnplannedFilter = $this->preparePersonalUnplannedFilter(
				$filter,
				$stage,
				(int)$stage['ID'],
				$ownerStageIds
			);
			if (isset($personalUnplannedFilter[TaskFilterBuilder::FILTER_PERSONAL_KANBAN_UNPLANNED]))
			{
				$count = StagesTable::getPersonalUnplannedCount(
					$personalUnplannedFilter,
					$this->userId,
					(int)$this->arParams['USER_ID']
				);
			}

			$canAddItem = (isset($this->arParams['SPRINT_SELECTED']) && $this->arParams['SPRINT_SELECTED'] === 'Y')
				? $stage['TO_UPDATE_ACCESS'] !== false
				&& empty($this->arResult['MANDATORY_EXISTS'])
				&& (isset($this->arParams['IS_ACTIVE_SPRINT']) && $this->arParams['IS_ACTIVE_SPRINT'] === 'Y')
				: $stage['TO_UPDATE_ACCESS'] !== false
			;

			$column = [
				'id' => $stage['ID'],
				'name' => $stage['TITLE'],
				'color' => $stage['COLOR'],
				'type' => $stage['SYSTEM_TYPE'],
				'sort' => $stage['SORT'],
				'canSort' => $this->isAdmin() && $this->arParams['TIMELINE_MODE'] !== 'Y',
				'canAddItem' => $canAddItem,
				'viewStateName'=> $viewModeForAnalytics,
				'canSortItems' => $stage['CAN_SORT_ITEMS'] ?? true,
			];

			if ($countDisabled)
			{
				// no total at all: a zero would be a real zero and would stop the paging of the column
				$column['autoPagination'] = true;
			}
			else
			{
				$column['total'] = $count;
			}

			$columns[$stage['ID']] = $column;
		}

		$columns = $this->sendEvent('KanbanComponentGetColumns', $columns);

		return $assoc ? $columns : array_values($columns);
	}

	/**
	 * Drops stages that don't belong to the current entity, keeping the zero stage
	 * of the tasks that were stored before the system stage became mandatory.
	 */
	private function getFilteredStages(array $stageFilter, array $stageList): array
	{
		$filteredStages = [];

		foreach ($stageFilter as $filteredStage)
		{
			if (array_key_exists($filteredStage, $stageList))
			{
				$filteredStages[] = $filteredStage;
			}
		}

		if ($this->isSystemStageFiltered($filteredStages, $stageList))
		{
			$filteredStages[] = '0';
		}

		return $filteredStages;
	}

	private function isSystemStageFiltered(array $filteredStages, array $stageList): bool
	{
		if (StagesTable::getWorkMode() !== StagesTable::WORK_MODE_GROUP)
		{
			return false;
		}

		foreach ($filteredStages as $stageId)
		{
			if (($stageList[$stageId]['SYSTEM_TYPE'] ?? null) === StagesTable::SYS_TYPE_NEW)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Fill one item with task data.
	 * @param object $task Task item.
	 * @return array
	 * @throws \Bitrix\Main\ObjectException
	 */
	protected function fillData(CTaskItem $task)
	{
		static $endDayTime = null;
		static $date = null;

		if ($date === null)
		{
			$date = new DateTime;
		}

		if ($endDayTime === null)
		{
			$endDayTime = Option::get('calendar', 'work_time_end', 19);
		}

		try
		{
			$item = $task->getData();
		}
		catch (TasksException $e)
		{
			return null;
		}

		$activityDate = $item['ACTIVITY_DATE'] ?? null;

		$canEdit = $task->isActionAllowed(CTaskItem::ACTION_EDIT);
		$item['MARK_PROP_MESSAGE'] = Mark::getMessage((string)($item['MARK'] ?? ''));

		$data = [
			// base
			'id' => $item['ID'],
			'parentId' => $item['PARENT_ID'],
			'stage_id' => $item['STAGE_ID'],
			'groupId' => $item['GROUP_ID'],
			'background' => '',
			'author' => $item['CREATED_BY'],
			'responsible' => $item['RESPONSIBLE_ID'],
			'tags' => [],
			'counter' => 0,
			'deadline' => $this->getDeadlineProps($item),
			// time
			'time_tracking' => $item['ALLOW_TIME_TRACKING'] === 'Y',
			'time_logs' => (int)$item['TIME_SPENT_IN_LOGS'],
			'time_logs_start' => (int)$item['TIME_SPENT_IN_LOGS'],
			'time_estimate' => $item['TIME_ESTIMATE'],
			// rights

			'allow_change_deadline' => $task->isActionAllowed(CTaskItem::ACTION_CHANGE_DEADLINE),
			'allow_delegate' => $task->isActionAllowed(CTaskItem::ACTION_DELEGATE) || $canEdit,
			'allow_complete' => $task->isActionAllowed(CTaskItem::ACTION_COMPLETE),
			'allow_start' => $task->isActionAllowed(CTaskItem::ACTION_START) || $task->isActionAllowed(CTaskItem::ACTION_PAUSE),
			'allow_time_tracking' => $task->isActionAllowed(CTaskItem::ACTION_START_TIME_TRACKING),
			'allow_edit' => $canEdit,
			// dates
			'date_activity' => $activityDate,
			'date_activity_ts' => MakeTimeStamp($activityDate),
			'date_deadline' => !is_null($item['DEADLINE']) ? (MakeTimeStamp($item['DEADLINE']) - \CTimeZone::GetOffset()) : null,
			'date_deadline_parse' => ParseDateTime($item['DEADLINE']),
			'date_start' => $item['DATE_START'] != '' ? new DateTime($item['DATE_START']) : '',
			'date_view' => new DateTime($item['CREATED_DATE']),
			'date_day_end' => mktime((int)((int)$endDayTime - $this->timeOffset / 3600), 0, 0),
			// counts
			'count_comments' => 0,
			'count_files' => 0,
			'count_members' => count(array_unique(array_merge(
				$item['AUDITORS'],
				$item['ACCOMPLICES']
			))),
			'check_list' => array(
				'work' => 0,
				'complete' => 0
			),
			'log' => array(
				'comment' => 0,
				'file' => 0,
				'checklist' => 0
			),
			// statuses
			'overdue' => false,
			'is_expired' => $this->isExpired($this->getDateTimestamp($item['DEADLINE'])),
			'high' => (int)$item['PRIORITY'] === Task\Priority::HIGH,
			'new' => (int)$item['STATUS'] === MetaStatus::UNSEEN,
			'in_progress' => (int)$item['REAL_STATUS'] === Status::IN_PROGRESS,
			'deferred' => (int)$item['STATUS'] === Status::DEFERRED,
			'completed' => (int)$item['STATUS'] === Status::COMPLETED,
			'completed_supposedly' => (int)$item['STATUS'] === Status::SUPPOSEDLY_COMPLETED,
			'muted' => $item['IS_MUTED'] === 'Y',
		];

		if ($data['date_start'])
		{
			$data['date_start'] = $data['date_start']->getTimestamp();
		}

		if (($fieldSort = $this->getActiveFieldSort()))
		{
			$data['sort_field'] = $fieldSort['field'];
			$data['sort_value'] = static::getSortValue($item, $fieldSort['field'], $data);
		}

		$displayItem = $item;
		$displayItem['TITLE'] = $item['~TITLE'];

		return array_merge_recursive($data, $this->displayService->fill($displayItem, $this->userId));
	}

	/**
	 * Comparable value of the sort axis for one task, null when the task has no value.
	 * A key to compare by, never markup: strings are taken unescaped and case folded,
	 * because the database orders them by a case insensitive collation.
	 * @param array $item Task data.
	 * @param string $field Sort axis.
	 * @param array $card Card data already built for the task.
	 * @return int|string|null
	 */
	protected static function getSortValue(array $item, string $field, array $card = [])
	{
		$config = self::SORT_FIELDS[$field] ?? null;
		if ($config === null)
		{
			return null;
		}

		$value = $item[$config['select']] ?? null;
		if ($config['type'] === 'mark')
		{
			return self::getMarkSortValues()[(string)$value] ?? null;
		}

		if ($value === null || $value === '')
		{
			return null;
		}

		switch ($config['type'])
		{
			case 'int':
				return (int)$value;

			case 'datetime':
				return static::getDateSortValue($field, $value, $card);

			default:
				return mb_strtolower((string)($item['~' . $config['select']] ?? $value));
		}
	}

	/**
	 * Marks as numbers, in the order the database sorts the stored codes.
	 * A method and not a class constant: the ajax router instantiates the component before the tasks
	 * module is included, and PHP evaluates constant expressions of a class right at instantiation,
	 * so a constant referencing Mark would break every ajax action of the component.
	 * @return array<string, int>
	 */
	private static function getMarkSortValues(): array
	{
		return [
			Mark::NEGATIVE => 1,
			Mark::POSITIVE => 2,
		];
	}

	/**
	 * @param string $field Sort axis.
	 * @param mixed $value Task data value of the axis.
	 * @param array $card Card data already built for the task.
	 * @return int|null
	 */
	protected static function getDateSortValue(string $field, mixed $value, array $card): ?int
	{
		$cardField = self::SORT_DATE_CARD_FIELDS[$field] ?? null;
		$parsed = $cardField === null ? null : ($card[$cardField] ?? null);

		if ($parsed instanceof DateTime)
		{
			return $parsed->getTimestamp();
		}

		if (is_int($parsed))
		{
			return $parsed;
		}

		$timestamp = MakeTimeStamp($value);

		return $timestamp === false ? null : $timestamp;
	}

	/**
	 * Get one task item.
	 * @param int $id Item id.
	 * @param string|int $columnId Code of stage (if know).
	 * @param bool $bCheckPermission Check permissions.
	 * @return array
	 */
	protected function getRawData($taskId, $columnId = false, $bCheckPermission = true)
	{
		if ($columnId === null)
		{
			$columnId = false;
		}
		$row = $this->getList(array(
			'select' => $this->getSelect(),
			'filter' => array(
				'ID' => $taskId,
				'CHECK_PERMISSIONS' => $bCheckPermission ? 'Y' : 'N'
			),
			'order' => $this->getOrder()
		));
		if (!empty($row))
		{
			$row = array_pop($row);
			if (($task = $this->fillData($row)))
			{
				$task = array(
					$task['id'] => array(
						'id' => $task['id'],
						'parentId' => $task['parentId'],
						'columnId' => $task['stage_id'] > 0 ? $task['stage_id'] : $columnId,
						'data' => $task,
						'isSprintView' => ($this->arParams['SPRINT_ID'] > 0 ? 'Y' : 'N'),
						'calendarSettings' => $this->arResult['CALENDAR_SETTINGS'],
						'networkEnabled' => \Bitrix\Tasks\Integration\Network\MemberSelector::isNetworkEnabled(),
					)
				);

				// get other data
				$task = $this->getUsers($task);
				$task = $this->getNewLog($task);
				$task = $this->getCounters($task);
				$task = $this->displayService->fillBatch($task);

				$task = $this->sendEvent('TimelineComponentGetItems', $task);

				return array_pop($task);
			}
		}

		return array();
	}

	/**
	 * Returns stages by task Id.
	 * @param int $taskId
	 * @return array
	 */
	protected function getStages(int $taskId): array
	{
		$stages = [];
		$res = TaskStageTable::getList([
			'select' => [
				'STAGE_ID'
			],
			'filter' => [
				'TASK_ID' => $taskId
			]
		]);
		while ($row = $res->fetch())
		{
			$stages[] = (int)$row['STAGE_ID'];
		}

		return $stages;
	}

	protected function getTasksByStages(int ...$stageIds): array
	{
		if ([] === $stageIds)
		{
			return [];
		}

		$stages = StagesTable::query()
			->setSelect(['*']) // compatability
			->whereIn('ID', $stageIds)
			->exec()
			->fetchAll();

		return $this->getData(stages: $stages);
	}

	/**
	 * Base method for getting data.
	 * @param array $additionalFilter Additional filter.
	 * @param bool $skipCommonFilter Skip merge with common filter.
	 * @return array
	 */
	protected function getData(array $additionalFilter = [], $skipCommonFilter = false, array $stages = [], bool $byExplicitIds = false)
	{
		$items = [];
		$filteredStages = [];
		$order = $this->getOrder();
		$filter = $this->getFilter();
		$listParams = $this->getListParams();
		$select = $this->getSelect();

		if ($skipCommonFilter)
		{
			$filter = $additionalFilter;
		}
		else if ($additionalFilter)
		{
			$filter = array_merge(
				$filter,
				$additionalFilter
			);
		}

		if (
			StagesTable::getWorkMode() === StagesTable::WORK_MODE_GROUP
			|| StagesTable::getWorkMode() === StagesTable::WORK_MODE_ACTIVE_SPRINT
		)
		{
			if (!empty($filter['::SUBFILTER-STAGE_ID']))
			{
				$filteredStages = $filter['::SUBFILTER-STAGE_ID']['STAGE_ID'];
			}
		}


		$listParams['MAKE_ACCESS_FILTER'] = true;

		$stages = [] === $stages ? StagesTable::getStages($this->arParams['STAGES_ENTITY_ID']) : $stages;
		$ownerStageIds = array_map(
			static fn (array $stage): int => (int)$stage['ID'],
			array_values($stages)
		);

		$onlyStageId = null;
		if (isset($filter['ONLY_STAGE_ID']))
		{
			$onlyStageId = (int)$filter['ONLY_STAGE_ID'];
			unset($filter['ONLY_STAGE_ID']);
		}

		$idCount = $byExplicitIds ? count((array)($filter['ID'] ?? [])) : 0;
		if ($this->canMergeStageQueries($stages, $byExplicitIds, $idCount))
		{
			$items = $this->getMergedStageData($filter, $filteredStages, $select, $order, $listParams, $stages);
		}
		else
		{
			$items = $this->getStagesData(
				$filter,
				$filteredStages,
				$select,
				$order,
				$listParams,
				$stages,
				$ownerStageIds,
				$onlyStageId
			);
		}

		// get other data
		$items = $this->getUsers($items);
		$items = $this->getNewLog($items);
		$items = $this->getTimeStarted($items);
		$items = $this->getCounters($items);
		$items = $this->displayService->fillBatch($items);

		$items = $this->sendEvent('KanbanComponentGetItems', $items);

		$this->validateCounters($items);

		return array_values($items);
	}

	private function canMergeStageQueries(array $stages, bool $byExplicitIds, int $idCount): bool
	{
		// Allow-list: merge only in the known-safe shape and fall back to the per-stage path
		// for anything else. New board modes or column types stay on the slower but correct
		// path until they are explicitly proven mergeable.
		if (!$byExplicitIds)
		{
			return false;
		}
		if ($idCount < 1 || $idCount > self::BULK_REFRESH_TASK_LIMIT)
		{
			return false;
		}
		if (StagesTable::getWorkMode() !== StagesTable::WORK_MODE_GROUP)
		{
			return false;
		}
		if ($this->arParams['TIMELINE_MODE'] === 'Y')
		{
			return false;
		}
		foreach ($stages as $column)
		{
			if (!empty($column['ADDITIONAL_FILTER']))
			{
				return false;
			}
		}

		return true;
	}

	private function getMergedStageData(
		array $filter,
		array $filteredStages,
		$select,
		$order,
		array $listParams,
		array $stages
	): array
	{
		$items = [];
		$ids = array_slice(array_values((array)$filter['ID']), 0, self::BULK_REFRESH_TASK_LIMIT);
		$filter['ID'] = $ids;
		$listParams['NAV_PARAMS']['nPageSize'] = max(count($ids), 1);
		$listParams['NAV_PARAMS']['iNumPage'] = 1;

		[$rows] = $this->getList([
			'select' => $select,
			'filter' => $filter,
			'order' => $order,
			'navigate' => $listParams,
		], true);

		$entityId = (int)$this->arParams['STAGES_ENTITY_ID'];
		$map = $this->buildStageColumnMap($stages, $entityId);

		foreach ($rows as $row)
		{
			$item = $this->fillData($row);
			if (!$item)
			{
				continue;
			}
			$column = $this->resolveColumn((int)$item['stage_id'], $map, $filteredStages, $entityId);
			if ($column === null)
			{
				continue;
			}
			$items[$item['id']] = $this->buildRowEnvelope($item, $column['ID']);
		}

		return $items;
	}

	private function getStagesData(
		array $filter,
		array $filteredStages,
		$select,
		$order,
		array $listParams,
		array $stages,
		array $ownerStageIds,
		?int $onlyStageId
	): array
	{
		$items = [];
		$boardContext = $this->getStageBoardContext();
		$stageFilterBuilder = new TaskStageSelectionFilter();

		// get tasks by stages
		foreach ($stages as $column)
		{
			$stageId = StagesTable::getStageIdByCode(
				$column['ID'],
				$this->arParams['STAGES_ENTITY_ID']
			);

			$realStageId = is_array($stageId) ? (int)$stageId[0] : $stageId;
			if ($onlyStageId !== null && $onlyStageId !== $realStageId)
			{
				continue;
			}

			if (!empty($filteredStages) && !in_array($realStageId, $filteredStages))
			{
				continue;
			}

			if ($boardContext->isGroupBoard() || $boardContext->isPersonal())
			{
				$filterTmp = $stageFilterBuilder->buildStageFilter(
					$filter,
					$boardContext,
					$stages,
					$realStageId,
				);
			}
			// todo have subtask then not get
			elseif ($column['ADDITIONAL_FILTER'])
			{
				$filterTmp = array_merge(
					$filter,
					$column['ADDITIONAL_FILTER']
				);
			}
			else
			{
				$filterTmp = array_merge(
					$filter,
					array(
						'STAGE_ID' => $stageId
					)
				);
			}

			if ($this->arParams['TIMELINE_MODE'] === 'Y' && isset($filterTmp['STAGE_ID']))
			{
				unset($filterTmp['STAGE_ID']);
			}

			if (!$boardContext->isPersonal())
			{
				$filterTmp = $this->preparePersonalUnplannedFilter(
					$filterTmp,
					$column,
					$realStageId,
					$ownerStageIds
				);
			}

			[$rows, $res] = $this->getList(array(
				'select' => $select,
				'filter' => $filterTmp,
				'order' => $order,
				'navigate' => $listParams
			), true);
			// something wrong
			if (
				count($rows) > 0 && $res->NavPageNomer !=
				$listParams['NAV_PARAMS']['iNumPage']
			)
			{
				break;
			}

			foreach ($rows as $row)
			{
				$item = $this->fillData($row);
				if (!$item)
				{
					continue;
				}
				$items[$item['id']] = $this->buildRowEnvelope($item, $column['ID']);
				if (
					isset($filterTmp['ID'], $item['ID'])
					&& (int)$filterTmp['ID'] === (int)$item['ID']
				)
				{
					break 2;
				}
			}
		}

		return $items;
	}

	private function buildRowEnvelope(array $item, $columnId): array
	{
		return [
			'id' => $item['id'],
			'parentId' => empty($item['parentId']) ? null : $item['parentId'],
			'columnId' => $columnId,
			'data' => $item,
			'isSprintView' => (isset($this->arParams['SPRINT_SELECTED']) && $this->arParams['SPRINT_SELECTED'] === 'Y' ? 'Y' : 'N'),
			'calendarSettings' => $this->arResult['CALENDAR_SETTINGS'],
			'networkEnabled' => \Bitrix\Tasks\Integration\Network\MemberSelector::isNetworkEnabled(),
		];
	}

	private function buildStageColumnMap(array $stages, int $entityId): array
	{
		$map = [];
		foreach ($stages as $column)
		{
			$stageId = StagesTable::getStageIdByCode($column['ID'], $entityId);
			foreach ((array)$stageId as $id)
			{
				$map[(int)$id] = $column;
			}
		}

		return $map;
	}

	private function resolveColumn(int $stageId, array $map, array $filteredStages, int $entityId): ?array
	{
		$column = $map[$stageId] ?? null;
		if ($column === null)
		{
			return null;
		}

		if (!empty($filteredStages))
		{
			$allowed = array_map('intval', (array)$filteredStages);
			if (!in_array($this->realStageId($column, $entityId), $allowed, true))
			{
				return null;
			}
		}

		return $column;
	}

	private function realStageId(array $column, int $entityId): int
	{
		$stageId = StagesTable::getStageIdByCode($column['ID'], $entityId);

		return is_array($stageId) ? (int)$stageId[0] : (int)$stageId;
	}

	/**
	 * @return bool
	 */
	protected function isMyList(): bool
	{
		return (int)$this->arParams['USER_ID'] === (int)$this->userId;
	}

	/**
	 * @param array $items
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\DB\SqlQueryException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	protected function validateCounters(array $items): void
	{
		$userId = (int) $this->arParams['USER_ID'];
		if (!$this->isMyList())
		{
			return;
		}

		$gridValue = count($items);

		if ($gridValue > 0)
		{
			return;
		}

		$filter = $this->filterInstance->getOptions()->getFilter($this->filterInstance->getFilters());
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

		$counter = \Bitrix\Tasks\Internals\Counter::getInstance($userId);
		$counterValue = $counter->get(\Bitrix\Tasks\Internals\Counter\CounterDictionary::COUNTER_EXPIRED, $groupId);

		if ($gridValue === $counterValue)
		{
			return;
		}

		if (\Bitrix\Tasks\Internals\Counter\Queue\Queue::isInQueue($userId))
		{
			return;
		}

		if (\Bitrix\Tasks\Internals\Counter\Event\EventTable::hasLostEvents())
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
	 * @param array $items
	 * @return array
	 */
	protected function getCounters(array $items): array
	{
		return $this->countersService->getCounters($items);
	}

	/**
	 * Exist or not mandatory fields in the task.
	 * @return boolean
	 */
	protected function mandatoryExists()
	{
		static $result = null;

		if ($result === null)
		{
			$res = \CUserTypeEntity::getList(
				array(),
				array(
					'ENTITY_ID' => 'TASKS_TASK',
					'MANDATORY' => 'Y'
				)
			);
			if ($res->fetch())
			{
				$result = true;
			}
			else
			{
				$result = false;
			}
		}

		return $result;
	}

	/**
	 * Set title.
	 * @return void
	 */
	protected function setTitle()
	{
		$params = $this->arParams;

		if (
			isset($params['SET_TITLE'])
			&& $params['SET_TITLE'] === 'Y'
		)
		{
			if ($this->arResult['IS_COLLAB'])
			{
				$this->application->setTitle(Loc::getMessage('TASK_LIST_TITLE'));
			}
			elseif (
				isset($params['PROJECT_VIEW'])
				&& $params['PROJECT_VIEW'] === 'Y'
			)
			{
				$this->application->setTitle(Loc::getMessage('TASK_PROJECT_TITLE'));
			}
			else if (
				isset($params['TIMELINE_MODE'])
				&& $params['TIMELINE_MODE'] === 'Y'
			)
			{
				$this->application->setTitle(Loc::getMessage('TASK_LIST_TITLE_TIMELINE'));
			}
			else if ($this->itsMyTasks())
			{
				$this->application->setTitle(Loc::getMessage('TASK_KANBAN'.($params['PERSONAL']!='N'?'_PERSONAL':'').'_TITLE'));
			}
			elseif (
				isset($params['SPRINT_SELECTED'])
				&& $params['SPRINT_SELECTED'] === 'Y'
			)
			{
				$this->application->setTitle(Loc::getMessage('TASK_LIST_TITLE_SPRINT'));
			}
			elseif (
				$this->taskType == static::TASK_TYPE_GROUP
				&& (
					!array_key_exists('GROUP_ID_FORCED', $params)
					|| !$params['GROUP_ID_FORCED']
				)
			)
			{
				$this->application->setTitle(Loc::getMessage('TASK_LIST_TITLE_GROUP'));
			}
			else
			{
				$userName = \CUser::FormatName($params['~NAME_TEMPLATE'], $this->arResult['USER'], true, false);
				$userName = \htmlspecialcharsbx($userName);
				$this->application->setPageProperty('title', $userName . ': ' . Loc::getMessage('TASK_KANBAN'.($params['PERSONAL']!='N'?'_PERSONAL':'').'_TITLE'));
				$this->application->setTitle(Loc::getMessage('TASK_KANBAN'.($params['PERSONAL']!='N'?'_PERSONAL':'').'_TITLE'));
			}
		}
	}

	/**
	 * Check views for current Kanban. Ask admin for create default.
	 * @return boolean
	 */
	protected function checkViews()
	{
		$params = $this->arParams;
		$this->arResult['MP_CONVERTER'] = 0;

		// for sprint's kanban create by default
		if ($params['IS_SCRUM'])
		{
			return true;
		}

		// for personal - create defaults and copy tasks to default stage
		if ($params['PERSONAL'] == 'Y')
		{
			$checkStages = StagesTable::getStages($params['STAGES_ENTITY_ID'], true);
			if ($params['TIMELINE_MODE'] == 'Y')
			{
				return true;
			}
			if (empty($checkStages))
			{
				$this->arResult['MP_CONVERTER'] = 1;
			}
			// for new versions of personal we need to insert sone new tasks
			else
			{
				$userVersion = \CUserOptions::getOption(
					'tasks',
					'personal_kanban_version',
					1,
					$params['STAGES_ENTITY_ID']
				);
				if ($userVersion < StagesTable::MY_PLAN_VERSION)
				{
					$this->arResult['MP_CONVERTER'] = 1;
				}
			}
			return true;
		}

		// stages is empty - ask admin for copy stages
		if ($this->isAdmin() && $params['SONET_LOAD'])
		{
			$checkStages = StagesTable::getStages($params['STAGES_ENTITY_ID'], true);
			if (empty($checkStages))
			{
				if ($params['IS_AJAX'] === 'Y')
				{
					return false;
				}

				if (
					$this->taskType == static::TASK_TYPE_GROUP &&
					!\CSocNetGroup::GetByID($params['GROUP_ID'])
				)
				{
					return true;
				}

				$views = array();
				if (empty($views))
				{
					// create default view, if not exists
					StagesTable::getStages(0);
					// get all stages views
					$res = StagesTable::getList(array(
						'select' => array(
							'ENTITY_ID'
						),
						'filter' => array(
							'=ENTITY_TYPE' => StagesTable::WORK_MODE_GROUP
						),
						'group' => array(
							'ENTITY_ID'
						)
					));
					while ($row = $res->fetch())
					{
						$views[$row['ENTITY_ID']] = array();
					}
					// get current user groups
					if (!empty($views))
					{
						$res = \CSocNetUserToGroup::GetList(
							array(
								'GROUP_DATE_ACTIVITY' => 'DESC'
							),
							array(
								'GROUP_ID' => array_keys($views),
								'USER_ID' => $this->userId
							),
							false, false,
							array(
								'ID', 'GROUP_NAME', 'GROUP_ID' , 'GROUP_SCRUM_MASTER_ID'
							)
						);
						while ($row = $res->fetch())
						{
							if (
								$this->canReadGroupTasks($row['GROUP_ID'])
								&& (empty($row['GROUP_SCRUM_MASTER_ID']))
							)
							{
								$views[$row['GROUP_ID']] = array(
									'ID' => $row['GROUP_ID'],
									'NAME' => $row['GROUP_NAME']
								);
							}
						}
					}
					// check disable views for current user
					$viewsTmp = array();
					foreach ($views as $vId => $view)
					{
						if (!empty($view))
						{
							$viewsTmp[$vId] = $view;
						}
					}
					$views = $viewsTmp;
					unset($viewsTmp);
					// if view not exists - copy from default
					if (empty($views))
					{
						StagesTable::copyView(0, $params['GROUP_ID']);
						$this->reloadPage();
					}
					// if user submit view, what he want
					$setView = $this->request('set_view_id');
					if ($setView !== null && ($setView == 0 || isset($views[$setView])))
					{
						StagesTable::copyView($setView, $params['GROUP_ID']);
						$this->reloadPage();
					}
					// if default
					if ($params['GROUP_ID'] == 0)
					{
						$this->reloadPage();
					}
					// else ask user
					$this->arResult['VIEWS'] = $views;
					$this->arResult['DATA'] = array(
						'columns' => $this->getDemoColumns(0),
						'items' => array(),
						'demo' => true
					);
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Get order for new tasks.
	 * @return string
	 */
	protected function getNewTaskOrder()
	{
		if ($this->newTaskOrder === null)
		{
			$this->newTaskOrder = $this->loadNewTaskOrder();
		}

		return $this->newTaskOrder;
	}

	/**
	 * Read order for new tasks from its storage.
	 * @return string
	 */
	private function loadNewTaskOrder(): string
	{
		$groupId = $this->arParams['GROUP_ID'];

		if ($groupId > 0 && $this->arParams['PERSONAL'] != 'Y')
		{
			if (($row = ProjectsTable::getById($groupId)->fetch()))
			{
				return $row['ORDER_NEW_TASK'] ? $row['ORDER_NEW_TASK'] : 'actual';
			}
			else
			{
				return 'actual';
			}
		}
		else
		{
			return \CUserOptions::getOption('tasks', self::ORDER_OPTION, 'actual');
		}
	}

	/**
	 * Get personal sort axis and direction.
	 * @return array|null ['field' => string, 'direction' => string] or null if not set.
	 */
	protected function getFieldSort(): ?array
	{
		$option = \CUserOptions::getOption('tasks', self::FIELD_SORT_OPTION, null);
		if (!is_array($option))
		{
			return null;
		}

		return static::prepareFieldSort($option['field'] ?? null, $option['direction'] ?? null);
	}

	/**
	 * Get sort axis and direction applied to the selection, null when the field sort mode is off.
	 * @return array|null
	 */
	protected function getActiveFieldSort(): ?array
	{
		if (!$this->activeFieldSortLoaded)
		{
			$this->activeFieldSort = $this->getNewTaskOrder() === self::ORDER_FIELD
				? $this->getFieldSort()
				: null;
			$this->activeFieldSortLoaded = true;
		}

		return $this->activeFieldSort;
	}

	/**
	 * Validate sort axis and direction, null if any of them is not allowed.
	 * @param mixed $field Sort axis.
	 * @param mixed $direction Sort direction.
	 * @return array|null
	 */
	protected static function prepareFieldSort($field, $direction): ?array
	{
		if (!is_string($field) || !isset(self::SORT_FIELDS[$field]))
		{
			return null;
		}

		$direction = is_string($direction) ? mb_strtolower($direction) : '';
		if (!in_array($direction, ['asc', 'desc'], true))
		{
			return null;
		}

		return [
			'field' => $field,
			'direction' => $direction
		];
	}

	/**
	 * Sort axes in menu order, without the activity one: the menu offers it by an item of its own.
	 * @return string[]
	 */
	public static function getSortFields(): array
	{
		return array_values(array_diff(array_keys(self::SORT_FIELDS), [self::SORT_FIELD_ACTIVITY]));
	}

	/**
	 * Check that the field sort is offered here: the same conditions setNewTaskOrderAction() saves it under.
	 * @return bool
	 */
	private function canSortByField(): bool
	{
		$isGroupOrder = (int)$this->arParams['GROUP_ID'] > 0 && $this->arParams['PERSONAL'] !== 'Y';

		return !$isGroupOrder && $this->canSortTasks();
	}

	/**
	 * Init arResult.
	 * @return void
	 */
	protected function initResult()
	{
		$this->arResult['ERRORS'] = $this->getErrorsOld();
		$this->arResult['ERRORS_COLLECTION'] = $this->getErrorsOld(false);
		$this->arResult['TASK_TYPE'] = $this->taskType;
		$this->arResult['PAGE'] = $this->getURI();
		$this->arResult['CURRENT_USER_ID'] = $this->userId;
		$this->arResult['ACCESS_CONFIG_PERMS'] = $this->isAdmin();
		$this->arResult['ACCESS_CREATE_PERMS'] = $this->canCreateTasks();
		$this->arResult['ACCESS_SORT_PERMS'] = $this->canSortTasks();
		$this->arResult['NEW_TASKS_ORDER'] = $this->getNewTaskOrder();
		$fieldSort = $this->getActiveFieldSort();
		$this->arResult['SORT_FIELD'] = $fieldSort['field'] ?? null;
		$this->arResult['SORT_DIRECTION'] = $fieldSort['direction'] ?? null;
		$this->arResult['SORT_FIELDS'] = static::getSortFields();
		$this->arResult['CAN_SORT_BY_FIELD'] = $this->canSortByField();
		// the direction outlives the mode, so the menu can offer it again when an axis is picked
		$this->arResult['SAVED_SORT_DIRECTION'] = $this->getFieldSort()['direction'] ?? null;
		$this->arResult['SHOW_SORT_ONBOARDING'] = $this->shouldShowSortOnboarding();
		$this->arResult['ITS_MY_TASKS'] = $this->itsMyTasks();
		$this->arResult['TOURS'] = $this->processTours();
		$this->arResult['ADMINS'] = [];
		$this->arResult['CONTEXT'] = $this->arParams['CONTEXT'] ?? Context::getDefault();
		$this->arResult['POPUP_FIELDS_SECTIONS'] = $this->displayService->getPopupSections($this->userId);

		$this->arResult['DEFAULT_PRESET_KEY'] = (
			$this->filterInstance ? $this->filterInstance->getDefaultPresetKey() : ''
		);

		if (
			!array_key_exists('VIEWS', $this->arResult)
			|| !$this->arResult['VIEWS']
		)
		{
			$this->arResult['VIEWS'] = array();
		}

		if (
			!array_key_exists('ACCESS_CONFIG_PERMS', $this->arResult)
			|| !$this->arResult['ACCESS_CONFIG_PERMS']
		)
		{
			$this->arResult['ADMINS'] = $this->getAdmins();
		}

		$this->arResult['IS_COLLAB'] = isset($this->arResult['CONTEXT']) && $this->arResult['CONTEXT'] === Context::getCollab();
		if ($this->arResult['IS_COLLAB'])
		{
			$group = SocialNetwork\Group::getGroupData((int) $this->arParams['GROUP_ID']);
			$this->arResult["COLLAB_NAME"] = $group["NAME"] ?? '';
			$this->arResult["COLLAB_IMAGE"] = $group["IMAGE"] ?? '';
		}

		$this->arResult['IS_FAVORITE_STAR_ALLOWED'] =
			$this->arResult['IS_TOOL_AVAILABLE']
			&& $this->arResult['IS_COLLAB']
			&& ($this->arParams['ALLOW_FAVORITE_STAR'] ?? false) === true
		;
	}

	private function shouldShowSortOnboarding(): bool
	{
		if ($this->arParams['PERSONAL'] !== 'Y' && $this->arParams['TIMELINE_MODE'] !== 'Y')
		{
			return false;
		}

		// the promo is shown once for good, so it must not burn where the sort menu is closed
		return $this->canSortTasks() && (new KanbanFieldSort())->shouldShow($this->userId);
	}

	private function processTours(): array
	{
		$tours = [
			'firstTimelineTaskCreation' => [
				'show' => false,
				'popupData' => [],
			],
			'expiredTasksDeadlineChange' => [
				'show' => false,
				'popupData' => [],
				'backgroundCheck' => false,
			],
		];

		if ($this->canProceedTours())
		{
			/** @var TourGuide\FirstTimelineTaskCreation $firstTimelineTaskTour */
			$firstTimelineTaskTour = TourGuide\FirstTimelineTaskCreation::getInstance($this->userId);
			$currentStepPopupData = $firstTimelineTaskTour->getCurrentStepPopupData();
			$showFirstTimelineTaskTour = $firstTimelineTaskTour->proceed();

			$tours['firstTimelineTaskCreation'] = [
				'show' => $showFirstTimelineTaskTour,
				'popupData' => $currentStepPopupData,
			];

			if (!$showFirstTimelineTaskTour && $this->canProceedExpiredTour())
			{
				/** @var TourGuide\ExpiredTasksDeadlineChange $expiredTour */
				$expiredTour = TourGuide\ExpiredTasksDeadlineChange::getInstance($this->userId);
				$currentStepPopupData = $expiredTour->getCurrentStepPopupData();
				$showExpiredTour = $expiredTour->proceed();

				$tours['expiredTasksDeadlineChange'] = [
					'show' => $showExpiredTour,
					'popupData' => $currentStepPopupData,
					'backgroundCheck' => !$showExpiredTour && $expiredTour->canPotentiallyProceed(),
					'counterToCheck' => $expiredTour->getNeededExpiredTasksCount(),
				];
			}
		}

		return $tours;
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

		if ($filterOptions = $this->filterInstance->getOptions())
		{
			$filterFields = $filterOptions->getFilter($this->filterInstance->getFilters());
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

	/**
	 * Checks session key.
	 */
	protected function checkSessionDataKey()
	{
		if (
			!isset($_SESSION[$this::SESS_DATA_KEY]) ||
			!is_array($_SESSION[$this::SESS_DATA_KEY])
		)
		{
			$_SESSION[$this::SESS_DATA_KEY] = [];
		}
	}

	/**
	 * Stores data in session.
	 * @param string $key Data key.
	 * @param mixed $value Key payload.
	 * @return void
	 */
	protected function setSessionData($key, $value)
	{
		if (!is_string($key) && !is_int($key))
		{
			return;
		}
		$this->checkSessionDataKey();
		$_SESSION[$this::SESS_DATA_KEY][$key] = $value;
	}

	/**
	 * Returns data from session by key.
	 * @param string $key Data key.
	 * @return mixed
	 */
	protected function getSessionData($key)
	{
		if (is_string($key) || is_int($key))
		{
			$this->checkSessionDataKey();
			if (array_key_exists($key, $_SESSION[$this::SESS_DATA_KEY]))
			{
				return $_SESSION[$this::SESS_DATA_KEY][$key];
			}
		}
		return null;
	}

	protected function getBulkActionsData(?ActionRegistry $actionRegistry = null): array
	{
		if (!$this->areBulkActionsEnabled())
		{
			return [
				'enabled' => false,
				'items' => [],
			];
		}

		Loc::loadMessages(
			$_SERVER['DOCUMENT_ROOT'] . BX_ROOT . '/modules/tasks/lib/grid/task/groupaction.php',
		);
		$items = [];
		foreach (($actionRegistry ?? new ActionRegistry())->getAvailableActions() as $action)
		{
			$items[] = [
				'id' => $action['id'],
				'text' => (string)Loc::getMessage($action['messageKey']),
				'parameters' => array_map(
					fn(array $parameter): array => $this->prepareBulkActionParameter($parameter),
					$action['parameters'],
				),
			];
		}

		return [
			'enabled' => true,
			'items' => $items,
			'stage' => $this->getBulkStageActionData(),
		];
	}

	/**
	 * Board of the stage item. The variants are built by the client from the board columns, so the
	 * stage catalogue is not part of the payload.
	 */
	private function getBulkStageActionData(): array
	{
		$board = $this->getStageBoardContext();

		return [
			'action' => ActionRegistry::ACTION_SET_STAGE,
			'stagesEntityId' => $board->stagesEntityId,
			'boardMode' => $board->boardMode,
			'sprintId' => $board->sprintId,
		];
	}

	protected function areBulkActionsEnabled(): bool
	{
		if (!$this->isKanbanBulkActionsFeatureEnabled())
		{
			return false;
		}

		if (($this->arParams['IS_SCRUM'] ?? false) !== true)
		{
			return true;
		}

		return
			($this->arParams['IS_ACTIVE_SPRINT'] ?? 'N') === 'Y'
			&& ($this->arParams['IS_COMPLETED_SPRINT'] ?? 'N') !== 'Y'
		;
	}

	protected function isKanbanBulkActionsFeatureEnabled(): bool
	{
		return Feature::isEnabled(KanbanBulkActionsFeature::class);
	}

	private function prepareBulkActionParameter(array $parameter): array
	{
		$result = [
			'name' => $parameter['name'],
			'type' => $parameter['type'],
			'text' => isset($parameter['messageKey'])
				? (string)Loc::getMessage($parameter['messageKey'])
				: $parameter['name'],
		];

		if (isset($parameter['options']))
		{
			$result['options'] = array_map(
				static fn(array $option): array => [
					'value' => $option['value'],
					'text' => (string)Loc::getMessage($option['messageKey']),
				],
				$parameter['options'],
			);
		}

		return $result;
	}

	/**
	 * Base executable method.
	 * @return void
	 */
	public function executeComponent()
	{
		$init = $this->init();

		// if ajax, go to the actions
		if ($this->arParams['IS_AJAX'] === 'Y')
		{
			$this->executeComponentAjax();
			return;
		}

		$this->arResult['NEED_SET_CLIENT_DATE'] = true;
		/*$clientTimeTTL = $this->getSessionData('clientTimeTTL');
		$clientTimeStored = $this->getSessionData('clientTimeStored');
		$this->arResult['NEED_SET_CLIENT_DATE'] = (time() > $clientTimeTTL) ||
													(time() - $clientTimeStored > 600);*/

		if (!$this->arResult['NEED_SET_CLIENT_DATE'])
		{
			TimeLineTable::setDateClient(
				$this->getSessionData('clientDate')
			);
			TimeLineTable::setDateTimeClient(
				$this->getSessionData('clientTime')
			);
		}

		$this->arResult['MANDATORY_EXISTS'] = $this->mandatoryExists();

		// if all right, get data
		if ($init && $this->checkViews())
		{
			$columns = $this->getColumns();

			$this->arResult['DATA'] = array(
				'columns' => $columns,
				'items' => $this->getData(),
				'bulkActions' => $this->getBulkActionsData(),
				'demo' => false,
			);
		}

		// if need converter, check current task count
		if (isset($this->arResult['MP_CONVERTER']) && $this->arResult['MP_CONVERTER'] > 0)
		{
			$res = \CTasks::GetList(array(
				//
			), array(
				'MEMBER' => $this->arParams['STAGES_ENTITY_ID']
			), array(
				'ID'
			), array(
				'nPageSize' => 1
			));
			if ($res->fetch())
			{
				$this->arResult['MP_CONVERTER'] = 1;//some bug in tasks
			}
			else
			{
				$this->arResult['MP_CONVERTER'] = 0;
				\CUserOptions::setOption(
					'tasks',
					'personal_kanban_version',
					StagesTable::MY_PLAN_VERSION,
					false,
					$this->arParams['STAGES_ENTITY_ID']
				);
			}
		}

		$this->arResult['FATAL'] = !$init;

		$this->initResult();
		$this->setTitle();
		$this->IncludeComponentTemplate();
	}

	/**
	 * Ajax-hit, make some actions.
	 * @return void
	 */
	public function executeComponentAjax()
	{
		$fatal = false;
		// call action
		if ($this->init())
		{
			if (check_bitrix_sessid())
			{
				$action = $this->request('action');
				if ($action && is_callable(array($this, 'action' . $action)))
				{
					try
					{
						$this->setSessionData('clientTimeTTL', 0);
						$return = $this->{'action' . $action}();
					}
					catch (TasksException $e)
					{
						$fatal = true;
						$return = array();
						$this->addError($e->getMessage());
					}

				}
			}
			else
			{
				$fatal = true;
				$return = array();
				$this->addError('TASK_LIST_SESS_EXPIRED');
			}
		}
		if (!isset($return))
		{
			$fatal = true;
			$return = array();
			$this->addError('TASK_LIST_UNKNOWN_ACTION');
		}
		// if is array, output as a json
		if (is_array($return))
		{
			if ($errors = $this->getErrorsOld())
			{
				$return = array(
					'error' => implode("\n", $errors),
					'fatal' => $fatal
				);
			}
			$this->application->RestartBuffer();
			header('Content-Type: application/json');
			echo \Bitrix\Main\Web\Json::encode($return);
		}
		// else simple html
		else
		{
			echo $return;
		}
	}

	/**
	 * Creates a personal stage relation for an explicit move or persistent sorting.
	 *
	 * @param int $taskId
	 * @param int $currentStageId
	 * @param int $targetStageId
	 * @param int $beforeItemId
	 * @param int $afterItemId
	 * @return void
	 */
	private function materializePersonalStageRelation(
		int $taskId,
		int $currentStageId,
		int $targetStageId,
		int $beforeItemId,
		int $afterItemId,
		?array &$taskStageRelations,
	): void
	{
		if (
			$this->arParams['PERSONAL'] !== 'Y'
			|| $this->arParams['TIMELINE_MODE'] === 'Y'
			|| StagesTable::getWorkMode() !== StagesTable::WORK_MODE_USER
			|| ($currentStageId === $targetStageId && $beforeItemId <= 0 && $afterItemId <= 0)
		)
		{
			return;
		}

		if ($taskStageRelations === null)
		{
			$relationsByTaskId = $this->getTaskStageRelationsByTaskIds([$taskId]);
			$taskStageRelations = $relationsByTaskId[$taskId] ?? [];
		}
		if ($taskStageRelations)
		{
			return;
		}

		$result = (new AddTaskStageRelationCommand(
			taskId: $taskId,
			stageId: $targetStageId,
		))->run();
		if (!$result->isSuccess())
		{
			return;
		}

		$taskStageRelations[] = [
			'ID' => (int)$result->getId(),
			'TASK_ID' => $taskId,
			'STAGE_ID' => $targetStageId,
		];

		Listener::onPlanTaskStageUpdate(
			(int)$this->arParams['STAGES_ENTITY_ID'],
			$taskId,
			$targetStageId
		);
	}

	/**
	 * Set sorting to task.
	 * @param int $taskId
	 * @param int $beforeId
	 * @param int $afterId
	 * @return void
	 */
	protected function setSorting($taskId, $beforeId, $afterId = 0, $userId = false)
	{
		if ($userId === false)
		{
			$userId = $this->userId;
		}
		if ($beforeId > 0)
		{
			Task\SortingTable::setSorting(
				$userId,
				$this->arParams['GROUP_ID'],
				$taskId,
				$beforeId,
				true
			);
		}
		elseif ($afterId > 0)
		{
			Task\SortingTable::setSorting(
				$userId,
				$this->arParams['GROUP_ID'],
				$taskId,
				$afterId,
				false
			);
		}
	}

	protected function checkBeforeAction(): bool
	{
		if (!$this->init())
		{
			return false;
		}

		if (
			$this->arParams['PERSONAL'] !== 'Y'
			&& !$this->isScrum()
			&& (int)$this->arParams['STAGES_ENTITY_ID'] !== (int)$this->arParams['GROUP_ID']
		)
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

			return false;
		}

		return true;
	}

	private function checkActiveScrumSprint(): bool
	{
		if (!$this->isScrum())
		{
			return true;
		}

		$sprintId = (int)($this->arParams['SPRINT_ID'] ?? 0);
		$stagesEntityId = (int)($this->arParams['STAGES_ENTITY_ID'] ?? 0);
		$activeSprint = (new SprintService())->getActiveSprintByGroupId((int)$this->arParams['GROUP_ID']);
		if (
			$sprintId > 0
			&& $sprintId === $stagesEntityId
			&& $activeSprint->isActiveSprint()
			&& (int)$activeSprint->getId() === $sprintId
		)
		{
			return true;
		}

		$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

		return false;
	}

	/**
	 * Add new task.
	 */
	public function addTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}
		if (!$this->checkActiveScrumSprint())
		{
			return [];
		}

		$columnId = $this->request('columnId');
		$taskName = $this->request('taskName');
		if (!$columnId || trim($taskName) === '')
		{
			return [];
		}

		if ($this->mandatoryExists())
		{
			$this->addError('TASK_LIST_TASK_MANDATORY_EXISTS');

			return [];
		}

		if (!$this->canCreateTasks())
		{
			$this->addError('TASK_LIST_TASK_CREATE_DENIED_V2');

			return [];
		}

		$params = $this->arParams;

		$scrumProject = false;

		$responsibleId = $params['USER_ID'];
		if (
			StagesTable::getWorkMode() === StagesTable::WORK_MODE_ACTIVE_SPRINT
			&& Loader::includeModule('socialnetwork')
		)
		{
			$scrumManager = new ScrumManager($params['GROUP_ID']);
			$responsibleId = $scrumManager->getScrumTaskResponsible($params['USER_ID']);
			$scrumProject = true;
		}

		$stages = StagesTable::getStages($params['STAGES_ENTITY_ID']);
		if ($scrumProject && !isset($stages[$columnId]))
		{
			Loc::loadMessages(
				$_SERVER['DOCUMENT_ROOT'] . BX_ROOT . '/modules/tasks/lib/dispatcher/publicaction/task/stages.php',
			);
			$this->addError('STAGES_ERROR_NOT_FOUND');

			return [];
		}

		$fields = [
			'TITLE' => $taskName,
			'CREATED_BY' => $this->userId,
			'RESPONSIBLE_ID' => $responsibleId,
			'GROUP_ID' => $params['GROUP_ID'],
			'STAGE_ID' => isset($stages[$columnId]) ? $columnId : 0,
		];

		if ($scrumProject)
		{
			$parentTaskId = (int)$this->request('parentTaskId');
			if ($parentTaskId)
			{
				try
				{
					$taskItemObject = CTaskItem::getInstance($parentTaskId, $this->userId);
					$taskInfo = $taskItemObject->getData(false, [
						'select' => ['TAGS'],
					]);
					$fields['PARENT_ID'] = $parentTaskId;
					$fields['TAGS'] = $taskInfo['TAGS'] ? : [];
				}
				catch (Exception $exception)
				{
					LogFacade::logThrowable($exception);
					$this->addError('TASK_LIST_TASK_MANDATORY_EXISTS');
					return [];
				}
			}
		}

		if (isset($stages[$columnId]['TO_UPDATE']))
		{
			$fields = array_merge(
				$fields,
				$stages[$columnId]['TO_UPDATE']
			);
		}
		if (
			$params['PERSONAL'] === 'Y'
			|| $params['SPRINT_ID'] > 0
		)
		{
			unset($fields['STAGE_ID']);
		}
		// disable sort / link - its set below here
		if ((int)$params['GROUP_ID'] === 0)
		{
			StagesTable::disablePinForUser($this->userId);
		}
		if (
			$params['PERSONAL'] === 'Y'
			&& $params['TIMELINE_MODE'] !== 'Y'
		)
		{
			StagesTable::disableLinkForUser($params['USER_ID']);
		}
		try
		{
			$task = CTaskItem::add($fields, $this->userId, [
				'DISABLE_BIZPROC_RUN' => true,
			]);
		}
		catch (Exception $e)
		{
			$error = $e->getMessage();
			if (
				$e instanceof TasksException
				&& $e->isSerialized()
			)
			{
				$errors = unserialize($e->getMessage(), ['allowed_classes' => false]);
				$error = $errors[0]['text'] ?? '';
			}

			$this->errors[] = new Error($error);

			return [];
		}

		if ($task->getId() > 0)
		{
			$newId = $task->getId();
			// set link
			if (
				($params['PERSONAL'] === 'Y'
					|| $params['SPRINT_ID'] > 0)
				&& $params['TIMELINE_MODE'] !== 'Y'
			)
			{
				if ($params['SPRINT_ID'] > 0)
				{
					$kanbanService = new KanbanService();
					$kanbanService->removeTasksFromKanban($params['SPRINT_ID'], [$newId]);
				}
				(new AddTaskStageRelationCommand(
					taskId: $newId,
					stageId: (int)$columnId,
				))->run();
			}
			// set sort
			if ((int)$params['GROUP_ID'] === 0)
			{
				$this->setSorting(
					$newId,
					$this->request('beforeItemId'),
					$this->request('afterItemId')
				);
			}

			try
			{
				Listener::onTaskAdd($newId, $task->getData());
			}
			catch (TasksException $e)
			{
				LogFacade::logThrowable($e);
			}

			if ($scrumProject)
			{
				$this->updateScrumItem($params['SPRINT_ID'], $newId, $fields);

				$taskObject = new \CTasks();
				$taskObject->update($newId, ['STAGE_ID' => $columnId]);
			}

			// output
			return $this->getRawData($newId, $columnId);
		}

		if (($e = $this->application->GetException()))
		{
			$this->addError($e->getString());
		}

		return [];
	}

	private function updateScrumItem(int $sprintId, int $taskId, array $fields): void
	{
		try
		{
			$itemService = new ItemService();
			$pushService = (Loader::includeModule('pull') ? new PushService() : null);

			$taskItem = new ItemForm();

			$taskItem->setSourceId($taskId);
			$taskItem->setEntityId($sprintId);
			$taskItem->setCreatedBy($fields['CREATED_BY']);

			$createdItem = $itemService->getItemBySourceId($taskId);
			$taskItem->setId($createdItem->getId());

			$itemService->changeItem($taskItem, $pushService);
			if ($itemService->getErrors())
			{
				$this->addError($itemService->getErrors()[0]);
			}
		}
		catch(Exception $exception)
		{
			$this->addError($exception->getMessage());
		}
	}

	/**
	 * Move item from one stage to another.
	 * @return array
	 */
	public function moveTaskAction(bool $completeWithChecklist = false): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}
		if (!$this->checkActiveScrumSprint())
		{
			return [];
		}

		$columnId = (int)$this->request('columnId');
		$taskId = $this->request('itemId');
		if (!$taskId)
		{
			$taskId = $this->request('taskId');
		}
		$groupAction = $this->request('groupAction') === 'Y';
		if ($groupAction && !$this->areBulkActionsEnabled())
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

			return [];
		}
		if (
			$completeWithChecklist
			&& (!$taskId || !$columnId || !$this->canSortTasks())
		)
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

			return [];
		}

		if (!$taskId || !$columnId || !$this->canSortTasks())
		{
			if ($groupAction)
			{
				$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
			}

			$this->sendMoveTaskAnalytics();

			return [];
		}

		$stages = $this->getMoveTaskStages();
		if (!isset($stages[$columnId]))
		{
			if ($groupAction)
			{
				$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
			}

			$this->sendMoveTaskAnalytics();

			return [];
		}

		$requestedTaskIds = array_values(array_unique(array_map('intval', (array)$taskId)));
		if ($groupAction && count($requestedTaskIds) > SetStage::SELECTION_LIMIT)
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
			$this->sendMoveTaskAnalytics();

			return [];
		}

		if ($groupAction)
		{
			return $this->moveTasksToStage($requestedTaskIds, $columnId, $stages, $completeWithChecklist);
		}

		$singleTaskId = (int)($requestedTaskIds[0] ?? 0);
		if (!$this->moveTaskToStage($singleTaskId, $columnId, $stages, $completeWithChecklist))
		{
			return [];
		}

		$response = $this->getMovedTaskResponse($singleTaskId);
		if (!$response)
		{
			$this->sendMoveTaskAnalytics();
		}

		return $response;
	}

	/**
	 * Group branch of the move, kept for compatibility: it collects the board from arParams and runs
	 * the same lib action as the group action controller, so the batch semantics exist in one place.
	 */
	private function moveTasksToStage(
		array $taskIds,
		int $columnId,
		array $stages,
		bool $completeWithChecklist,
	): array
	{
		$rows = $this->getTaskRowsByIds($taskIds, true, $stages);
		foreach ($rows as $data)
		{
			if (
				(int)$data['columnId'] !== $columnId
				&& (
					!$this->canEditTaskStage((int)$data['id'])
					|| !$this->canMoveCompletedScrumTaskToStage($data, $columnId, $stages)
				)
			)
			{
				$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

				return [];
			}
		}

		$results = $this->getSetStage()->runBatch(
			$this->userId,
			$taskIds,
			$columnId,
			$this->getStageBoardContext(),
			$completeWithChecklist,
		);

		$notAllowedTaskIds = [];
		foreach ($results as $result)
		{
			if (!$result[0]->isSuccess())
			{
				$notAllowedTaskIds[] = $result['taskId'];
			}
		}

		$this->sendMoveTaskAnalytics();

		return [
			'notAllowedTaskIds' => $notAllowedTaskIds,
			'warningText' => empty($notAllowedTaskIds)
				? ''
				: (string)Loc::getMessage('TASK_LIST_TASK_ACTION_DENIED_V2'),
		];
	}

	protected function getSetStage(): SetStage
	{
		return new SetStage(new TaskControlFactory($this->getEventGuid() ?: null));
	}

	protected function getStageBoardContext(): StageBoardContext
	{
		return StageBoardContext::fromComponentParams($this->arParams);
	}

	protected function getMoveTaskStages(): array
	{
		return StagesTable::getStages($this->arParams['STAGES_ENTITY_ID']);
	}

	private function getTaskStageRelationsByTaskIds(array $taskIds): array
	{
		return (new StageRelationRepository())->getByTaskIds($taskIds, $this->getStageBoardContext());
	}

	private function getTaskRowsByIds(
		array $taskIds,
		bool $skipCommonFilter,
		array $stages = [],
		bool $byExplicitIds = false
	): array
	{
		$itemsCount = $this->arParams['ITEMS_COUNT'] ?? null;
		$this->arParams['ITEMS_COUNT'] = count($taskIds);
		try
		{
			return $this->getData(['ID' => $taskIds], $skipCommonFilter, $stages, $byExplicitIds);
		}
		finally
		{
			if ($itemsCount === null)
			{
				unset($this->arParams['ITEMS_COUNT']);
			}
			else
			{
				$this->arParams['ITEMS_COUNT'] = $itemsCount;
			}
		}
	}

	private function moveTaskToStage(
		int $taskId,
		int $columnId,
		array $stages,
		bool $completeWithChecklist,
	): bool
	{
		$rows = $this->getData(['ID' => $taskId], true);
		if (!$rows)
		{
			$this->sendMoveTaskAnalytics();

			return false;
		}

		foreach ($rows as $data)
		{
			if (!$this->moveTaskDataToStage($data, $columnId, $stages, $completeWithChecklist))
			{
				return false;
			}
		}

		return true;
	}

	private function moveTaskDataToStage(
		array $data,
		int $columnId,
		array $stages,
		bool $completeWithChecklist,
	): bool
	{
		$taskId = (int)$data['id'];
		if (
			(int)$data['columnId'] !== $columnId
			&& (
				!$this->canEditTaskStage($taskId)
				|| !$this->canMoveCompletedScrumTaskToStage($data, $columnId, $stages)
			)
		)
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

			return false;
		}

		$taskStageRelations = null;
		$beforeItemId = (int)$this->request('beforeItemId');
		$afterItemId = (int)$this->request('afterItemId');
		$this->materializePersonalStageRelation(
			$taskId,
			(int)$data['columnId'],
			$columnId,
			$beforeItemId,
			$afterItemId,
			$taskStageRelations,
		);

		if ($beforeItemId || $afterItemId)
		{
			$this->setSorting($taskId, $beforeItemId, $afterItemId);
		}
		else
		{
			Task\SortingTable::deleteByTaskId($taskId);
		}

		if ((int)$data['columnId'] === $columnId)
		{
			return true;
		}

		$targetStage = $stages[$columnId];
		$isFinishingScrumTask = (
			$this->arParams['SPRINT_ID'] > 0
			&& $targetStage['SYSTEM_TYPE'] === StagesTable::SYS_TYPE_FINISH
		);

		$task = new \CTasks();
		$updateParameters = $this->getMoveTaskUpdateParameters();
		if (isset($targetStage['TO_UPDATE']))
		{
			if (!$this->canApplyStageUpdate($taskId, $targetStage))
			{
				$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

				return false;
			}

			$task->update($taskId, $targetStage['TO_UPDATE'], $updateParameters);
		}

		if ($this->arParams['TIMELINE_MODE'] === 'Y')
		{
			return true;
		}

		if ($this->arParams['PERSONAL'] === 'Y' || $this->arParams['SPRINT_ID'] > 0)
		{
			StagesTable::setWorkMode(
				$this->arParams['PERSONAL'] === 'Y'
					? StagesTable::WORK_MODE_USER
					: StagesTable::WORK_MODE_ACTIVE_SPRINT,
			);

			if ($taskStageRelations === null)
			{
				$relationsByTaskId = $this->getTaskStageRelationsByTaskIds([$taskId]);
				$taskStageRelations = $relationsByTaskId[$taskId] ?? [];
			}

			if ($isFinishingScrumTask)
			{
				if (!$this->moveScrumTaskStageRelationsAndComplete(
					$taskId,
					$taskStageRelations,
					$columnId,
					$completeWithChecklist,
				))
				{
					return false;
				}
			}
			else
			{
				foreach ($taskStageRelations as $taskStageRelation)
				{
					$this->moveTaskStageRelation((int)$taskStageRelation['ID'], $columnId);

					if (
						$this->arParams['PERSONAL'] === 'Y'
						&& $columnId !== (int)$taskStageRelation['STAGE_ID']
					)
					{
						Listener::onPlanTaskStageUpdate(
							$this->arParams['STAGES_ENTITY_ID'],
							$taskStageRelation['TASK_ID'],
							$columnId,
						);
					}
				}
			}

			if (StagesTable::getWorkMode() === StagesTable::WORK_MODE_ACTIVE_SPRINT)
			{
				if ($targetStage['SYSTEM_TYPE'] !== StagesTable::SYS_TYPE_FINISH)
				{
					$this->renewTask($taskId);
				}

				StagesTable::setWorkMode(StagesTable::WORK_MODE_ACTIVE_SPRINT);
				$task->update($taskId, ['STAGE_ID' => $columnId], $updateParameters);
				$this->sendTaskStageUpdatedEvent($data);
			}
		}
		else
		{
			$task->update($taskId, ['STAGE_ID' => $columnId], $updateParameters);
			$this->sendTaskStageUpdatedEvent($data);
		}

		return true;
	}

	private function canMoveCompletedScrumTaskToStage(array $data, int $columnId, array $stages): bool
	{
		if (
			(int)$data['columnId'] === $columnId
			|| (int)($this->arParams['SPRINT_ID'] ?? 0) <= 0
			|| ($this->arParams['PERSONAL'] ?? 'N') === 'Y'
			|| ($this->arParams['TIMELINE_MODE'] ?? 'N') === 'Y'
			|| ($stages[$columnId]['SYSTEM_TYPE'] ?? null) === StagesTable::SYS_TYPE_FINISH
			|| empty($data['data']['completed'])
		)
		{
			return true;
		}

		try
		{
			return CTaskItem::getInstance((int)$data['id'], $this->userId)
				->checkAccess(ActionDictionary::ACTION_TASK_RENEW);
		}
		catch (Exception)
		{
			return false;
		}
	}

	private function getMoveTaskUpdateParameters(): array
	{
		$eventGuid = $this->getEventGuid();

		return $eventGuid === '' ? [] : ['META::EVENT_GUID' => $eventGuid];
	}

	private function getEventGuid(): string
	{
		return EventGuid::normalize((string)$this->request('eventGuid'));
	}

	private function canApplyStageUpdate(int $taskId, array $stage): bool
	{
		return StageMover::canApplyStageUpdate($this->userId, $taskId, $stage);
	}

	private function getMovedTaskResponse(int $taskId): array
	{
		$rows = $this->getData(['ID' => $taskId], true);
		if (!$rows)
		{
			return [];
		}

		$row = array_shift($rows);
		if (!$this->getData(['ID' => $taskId]))
		{
			$row['data']['hiddenByFilter'] = true;
		}

		return $row;
	}

	protected function sendTaskStageUpdatedEvent(array $data, ?array $members = null): void
	{
		$params = [
			'taskId' => $data['id'],
			'USER_ID' => $this->userId,
		];
		$eventGuid = $this->getEventGuid();
		if ($eventGuid !== '')
		{
			$params['event_GUID'] = $eventGuid;
		}

		\Bitrix\Tasks\Integration\Pull\PushService::addEvent($members ?? $this->getMembersTask($data), [
			'module_id' => 'tasks',
			'command' => PushCommand::TASK_STAGE_UPDATED,
			'params' => $params,
		]);
	}

	protected function sendMoveTaskAnalytics(): void
	{
		$isDemo = (Loader::includeModule('bitrix24') && \CBitrix24::IsDemoLicense()) ? 'Y' : 'N';

		Analytics::getInstance($this->userId)->onTaskUpdate(
			event: Analytics::EVENT['task_update'],
			subSection: Analytics::SUB_SECTION['task_card'],
			params: [
				'p1' => 'isDemo_' . $isDemo,
			],
		);
	}

	public function completeParentTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}
		if (!$this->checkActiveScrumSprint())
		{
			return [];
		}

		$taskId = (int)$this->request('taskId');
		$finishColumnId = $this->request('finishColumnId');

		$stages = StagesTable::getStages($this->arParams['STAGES_ENTITY_ID']);

		if (!$taskId || !isset($stages[$finishColumnId]))
		{
			return [];
		}

		if (!$this->canSortTasks())
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

			return [];
		}

		if (!$this->canCompleteParentTask($taskId))
		{
			return [];
		}

		$rows = $this->getData(['ID' => $taskId], true);
		$taskData = array_shift($rows);

		$taskStageTable = TaskStageTable::getList([
			'filter' => [
				'TASK_ID' => $taskData['id'],
				'=STAGE.ENTITY_TYPE' => StagesTable::getWorkMode(),
				'STAGE.ENTITY_ID' => $this->arParams['STAGES_ENTITY_ID']
			]
		]);

		while ($taskStage = $taskStageTable->fetch())
		{
			(new MoveTaskCommand(
				relationId: (int)$taskStage['ID'],
				stageId: (int)$finishColumnId
			))->run();
		}

		$this->completeParentTask($taskId);

		// bizproc set with mode to another value...
		StagesTable::setWorkMode(StagesTable::WORK_MODE_ACTIVE_SPRINT);

		return [];
	}

	public function renewParentTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}
		if (!$this->checkActiveScrumSprint())
		{
			return [];
		}

		$taskId = (int)$this->request('taskId');
		$newColumnId = $this->request('newColumnId');

		$stages = StagesTable::getStages($this->arParams['STAGES_ENTITY_ID']);

		if (!$taskId || !isset($stages[$newColumnId]))
		{
			return [];
		}

		if (!$this->canSortTasks())
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

			return [];
		}

		if (!$this->canRenewParentTask($taskId))
		{
			return [];
		}

		$rows = $this->getData(['ID' => $taskId], true);
		$taskData = array_shift($rows);

		$taskStageTable = TaskStageTable::getList([
			'filter' => [
				'TASK_ID' => $taskData['id'],
				'=STAGE.ENTITY_TYPE' => StagesTable::getWorkMode(),
				'STAGE.ENTITY_ID' => $this->arParams['STAGES_ENTITY_ID'],
			]
		]);

		while ($taskStage = $taskStageTable->fetch())
		{
			(new MoveTaskCommand(
				relationId: (int)$taskStage['ID'],
				stageId: (int)$newColumnId
			))->run();
		}

		$this->renewTask($taskId);

		// bizproc set with mode to another value...
		StagesTable::setWorkMode(StagesTable::WORK_MODE_ACTIVE_SPRINT);

		return [];
	}

	public function proceedParentTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$taskId = (int)$this->request('taskId');

		if (!$taskId)
		{
			return [];
		}

		$this->addFilter('ID', $taskId);
		$data = $this->getData();
		if ($data)
		{
			return array_pop($data);
		}

		return [];
	}

	/**
	 * Get new task info.
	 * @return array
	 */
	public function parentTaskHeaderAction(): array
	{
		if (!$this->checkBeforeAction() || !$this->isScrum())
		{
			return [];
		}

		$taskId = (int)$this->request('taskId');
		if (
			$taskId <= 0
			|| !\Bitrix\Tasks\Access\TaskAccessController::can(
				$this->userId,
				ActionDictionary::ACTION_TASK_READ,
				$taskId,
			)
		)
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

			return [];
		}

		$taskRegistry = TaskRegistry::getInstance();
		$taskRegistry->load([$taskId], true);

		return (new ScrumManager((int)$this->arParams['GROUP_ID']))->getParentTaskHeader($taskId, $taskRegistry);
	}

	public function newTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (($taskId = $this->request('taskId')))
		{
			$this->addFilter('ID', $taskId);
			$data = $this->getData();
			if ($data)
			{
				return array_pop($data);
			}
		}

		return array();
	}

	public function refreshListTasksAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (($taskIds = $this->request('taskIds')))
		{
			$taskIds = $this->normalizeTaskIds($taskIds);
			if (empty($taskIds))
			{
				return [];
			}

			$isScrum = $this->request('isScrum') === 'Y';
			if ($isScrum)
			{
				$taskIds = $this->sortTaskIdsByScrumFilter(
					$taskIds,
					(int) $this->request('parentId'),
					$this->arParams['GROUP_ID'],
					$this->arParams['USER_ID']
				);
				if (empty($taskIds))
				{
					return [];
				}
			}
			if ($this->arParams['TIMELINE_MODE'] === 'Y')
			{
				return $this->getTaskRowsByIds($taskIds, true);
			}

			return $this->getTaskRowsByIds($taskIds, false, [], true);
		}

		return [];
	}

	private function normalizeTaskIds($taskIds): array
	{
		$result = [];
		foreach ((array)$taskIds as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$result[$id] = $id;
			}
		}

		return array_slice(array_values($result), 0, self::BULK_REFRESH_TASK_LIMIT);
	}

	/**
	 * Just refresh task info.
	 * @return array
	 */
	public function refreshTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (($taskId = $this->request('taskId')))
		{
			$isScrum = $this->request('isScrum') === 'Y';
			if ($isScrum)
			{
				$taskIds = $this->sortTaskIdsByScrumFilter(
					[$taskId],
					(int) $this->request('parentId'),
					$this->arParams['GROUP_ID'],
					$this->arParams['USER_ID']
				);
				$taskId = empty($taskIds) ? null : current($taskIds);
				if (!$taskId)
				{
					return [];
				}
			}

			if ($this->arParams['TIMELINE_MODE'] === 'Y')
			{
				$rows = $this->getData(
					['ID' => $taskId],
					true
				);
				if ($rows)
				{
					return array_shift($rows);
				}
			}
			else
			{
				$rows = $this->getData(['ID' => $taskId]);
				$data = array_shift($rows);
				if (!empty($data))
				{
					$data['columns'] = $this->getStages($taskId);

					return $data;
				}
			}
		}

		return [];
	}

	/**
	 * Get items from one column.
	 * @return array
	 */
	public function getColumnItemsAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$items = [];

		if (($columnId = $this->request('columnId')))
		{
			$this->addFilter('ONLY_STAGE_ID', $columnId);
			if (($pageId = $this->request('pageId')))
			{
				$this->setPageId($pageId);
			}

			$items = $this->getData();

			$isSprintView = (($this->arParams['SPRINT_SELECTED'] ?? null) === 'Y');
			if ($isSprintView)
			{
				$scrumManager = new ScrumManager($this->arParams['GROUP_ID']);

				$mapOfExistenceOfSubtasks = $scrumManager->buildMapOfExistenceOfSubtasks(
					$this->arParams['SPRINT_ID'],
					array_column($items, 'id')
				);

				foreach ($items as $key => $item)
				{
					$item['isParentTask'] = (!empty($mapOfExistenceOfSubtasks[$item['id']]));
					$item['isSubTask'] = ($item['parentId'] !== null);

					$items[$key] = $item;
				}

				return $items;
			}
		}

		return $items;
	}

	/**
	 * Modify stage in Kanban.
	 * @return array
	 */
	public function modifyColumnAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if ($this->arParams['TIMELINE_MODE'] === 'Y')
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
			return [];
		}

		$fields = $this->request('fields');
		if (is_array($fields))
		{
			if ($this->isAdmin())
			{
				// check rights
				if (isset($fields['id']))
				{
					$stages = StagesTable::getStages($this->arParams['STAGES_ENTITY_ID']);
					if (!isset($stages[$fields['id']]))
					{
						unset($fields['id']);
					}
				}
				// delete
				if (
					isset($fields['id'])
					&& isset($fields['delete'])
					&& $fields['delete']
				)
				{
					$stage = $stages[$fields['id']];
					$res = (new StageDeletionService())->deleteIfEmpty(
						(int)$stage['ID'],
						(int)$stage['ENTITY_ID'],
						(string)$stage['ENTITY_TYPE'],
						fn (): bool => $this->isAdmin(),
					);
					if (!$res->isSuccess())
					{
						if ($res->getError()?->getCode() === StageDeletionService::ERROR_NOT_EMPTY)
						{
							$this->addError('TASK_LIST_COLUMN_NOT_EMPTY');
						}
						else
						{
							$this->copyError($res->getErrors());
						}
					}
				}
				// add / update
				else if (isset($fields['columnName']) && trim($fields['columnName']) != '')
				{
					$fields = array(
						'ID' => isset($fields['id']) ? (int)$fields['id'] : 0,
						'COLOR' => $fields['columnColor'] ?? '',
						'TITLE' => $fields['columnName'],
						'AFTER_ID' => $fields['afterColumnId'] ?? null,
						'ENTITY_ID' => $this->arParams['STAGES_ENTITY_ID']
					);
					if ($fields['AFTER_ID'] === null)
					{
						unset($fields['AFTER_ID']);
					}
					$res = StagesTable::updateByCode($fields['ID'], $fields);
					if ((int)$fields['ID'] === 0 && $res && $res->isSuccess())
					{
						$filter = $this->getFilter();
						if (
							!empty($filter['::SUBFILTER-STAGE_ID'])
							&& is_array($filter['::SUBFILTER-STAGE_ID']['STAGE_ID'])
						)
						{
							$this->filter['::SUBFILTER-STAGE_ID']['STAGE_ID'][] = (string)$res->getId();
						}

						$columns = $this->getColumns(true);

						return is_array($columns[$res->getId()]) ? $columns[$res->getId()] : [];
					}
				}
				else
				{
					$this->addError('TASK_LIST_COLUMN_TITLE_EMPTY');
				}
			}
			else
			{
				$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
			}
		}
		return array();
	}

	/**
	 * Move column.
	 * @return array
	 */
	public function moveColumnAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if ($this->arParams['TIMELINE_MODE'] === 'Y')
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
		}
		else if ($this->isAdmin() && ($columnId = $this->request('columnId')))
		{
			$afterColumnId = $this->request('afterColumnId');
			StagesTable::updateByCode($columnId, array(
				'AFTER_ID' => $afterColumnId,
				'ENTITY_ID' => $this->arParams['STAGES_ENTITY_ID']
			));
		}
		else
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
		}

		return array();
	}

	private function setCurrentFilterPreset(?string $presetId): void
	{
		if ($presetId === null || $presetId === '' || !$this->filterInstance)
		{
			return;
		}

		$options = $this->filterInstance->getOptions();
		$knownPresets = $options->getPresets();

		if ($presetId === Options::DEFAULT_FILTER || isset($knownPresets[$presetId]))
		{
			$options->setCurrentFilterPresetId($presetId);
		}
	}

	/**
	 * Apply filter and restart.
	 * @return array
	 */
	public function applyFilterAction(?string $presetId = null): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$this->setCurrentFilterPreset($presetId);

		$columns = $this->getColumns();

		$items = $this->getData();
		$parentTasks = [];

		$groupId = (int) $this->arParams['GROUP_ID'];

		$scrumManager = new ScrumManager($groupId);
		if ($scrumManager->isScrumProject())
		{
			$taskRegistry = TaskRegistry::getInstance();

			[$items, $columns, $parentTasks] = $scrumManager->groupBySubTasks($taskRegistry, $items, $columns);
		}

		return [
			'columns' => $columns,
			'items' => $items,
			'parentTasks' => $parentTasks,
		];
	}

	public function changeSprintAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$groupId = (int) $this->arParams['GROUP_ID'];
		$sprintId = (int) $this->arParams['SPRINT_ID'];

		StagesTable::setWorkMode(StagesTable::WORK_MODE_ACTIVE_SPRINT);

		$this->arParams['SPRINT_SELECTED'] = 'Y';
		$this->arParams['STAGES_ENTITY_ID'] = $sprintId;

		$columns = $this->getColumns();
		$items = $this->getData();
		$parentTasks = [];

		$scrumManager = new ScrumManager($groupId);
		if ($scrumManager->isScrumProject())
		{
			$taskRegistry = TaskRegistry::getInstance();

			[$items, $columns, $parentTasks] = $scrumManager->groupBySubTasks($taskRegistry, $items, $columns);
		}

		return [
			'columns' => $columns,
			'items' => $items,
			'parentTasks' => $parentTasks
		];
	}

	/**
	 * Set client date and time.
	 * @return array
	 */
	public function setClientDateAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$clientDate = $this->request('clientDate');
		$clientTime = $this->request('clientTime');

		// calc ttl for this data
		$clientTimeTS = \MakeTimeStamp($clientTime);
		$clientTimeTTL = time() +
						 (24 - 1 - date('H', $clientTimeTS)) * 3600 +
						 (60 - date('i', $clientTimeTS)) * 60 + 60;

		// save in session
		$this->setSessionData('clientDate', $clientDate);
		$this->setSessionData('clientTime', $clientTime);
		$this->setSessionData('clientTimeTTL', $clientTimeTTL);
		$this->setSessionData('clientTimeStored', time());

		// set for timeline stages
		TimeLineTable::setDateClient(
			$this->request('clientDate')
		);
		TimeLineTable::setDateTimeClient(
			$this->request('clientTime')
		);

		return array(
			'columns' => $this->getColumns(),
			'items' => $this->getData()
		);
	}

	/**
	 * Change demo view to other.
	 * @return array
	 */
	public function changeDemoViewAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$viewId = (int)$this->request('viewId');

		return array(
			'columns' => $this->canReadGroupTasks($viewId)
						? $this->getDemoColumns($viewId)
						: array(),
			'items' => array(),
			'demo' => true
		);
	}

	/**
	 * Notify admin for get access.
	 * @return array
	 */
	public function notifyAdminAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (
			($userId = $this->request('userId')) &&
			Loader::includeModule('im')
		)
		{
			$admins = $this->getAdmins();
			if (isset($admins[$userId]))
			{
				$params = $this->arParams;
				$groupId = $params['GROUP_ID'];
				\CIMNotify::Add(array(
					'TO_USER_ID' => $userId,
					'FROM_USER_ID' => $this->userId,
					'NOTIFY_TYPE' => IM_NOTIFY_FROM,
					'NOTIFY_MODULE' => 'tasks',
					'NOTIFY_EVENT' => 'admin_notification',
					'NOTIFY_TAG' => 'TASKS|NOTIFY_ADMIN|'.$userId.'|'.$this->userId,
					'NOTIFY_MESSAGE' => Loc::getMessage('TASK_ACCESS_NOTIFY_MESSAGE', array(
						'#URL#' => $groupId > 0
									? str_replace('#group_id#', $groupId, $params['~PATH_TO_GROUP_TASKS'])
									: $params['~PATH_TO_TASKS']
					))
				));
			}
		}
		return array(
			'status' => 'success'
		);
	}

	/**
	 * Set order for new task (desc, asc, actual) or sort by field (field).
	 * @return array
	 */
	public function setNewTaskOrderAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$order = $this->request('order');
		$groupId = $this->arParams['GROUP_ID'];
		$isGroupOrder = $groupId > 0 && $this->arParams['PERSONAL'] !== 'Y';

		if ($order && $this->canSortTasks())
		{
			if ($order === self::ORDER_FIELD)
			{
				$fieldSort = $isGroupOrder
					? null
					: static::prepareFieldSort($this->request('field'), $this->request('direction'));

				if ($fieldSort)
				{
					\CUserOptions::setOption('tasks', self::FIELD_SORT_OPTION, $fieldSort);
					\CUserOptions::setOption('tasks', self::ORDER_OPTION, $order);
				}
			}
			elseif (in_array($order, ['asc', 'desc', 'actual']))
			{
				if ($isGroupOrder)
				{
					ProjectsTable::set($groupId, array(
						'ORDER_NEW_TASK' => $order
					));
				}
				else
				{
					\CUserOptions::setOption('tasks', self::ORDER_OPTION, $order);
				}
			}

			$this->newTaskOrder = null;
		}

		$newTaskOrder = $this->getNewTaskOrder();
		$fieldSort = $newTaskOrder === self::ORDER_FIELD ? $this->getFieldSort() : null;

		return array(
			'newTaskOrder' => $newTaskOrder,
			'sortField' => $fieldSort['field'] ?? null,
			'sortDirection' => $fieldSort['direction'] ?? null,
		);
	}

	/**
	 * Delegate task to other.
	 * @return array
	 */
	public function delegateTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (
			($taskId = $this->request('taskId')) &&
			($responsible = $this->request('userId'))
		)
		{
			$groupAction = $this->request('groupAction') === 'Y';
			$taskIds = (array) $taskId;
			foreach ($taskIds as $taskId)
			{
				$task = CTaskItem::getInstance($taskId, $this->userId);

				try
				{
					$taskData = $task->getData();
				}
				catch (TasksException $e)
				{
					$this->addError('TASK_LIST_ERROR_CHANGE_DEADLINE');
					return [];
				}

				try
				{
					if (
						$taskData['CREATED_BY'] == $this->userId
						&& $task->checkAccess(ActionDictionary::ACTION_TASK_EDIT)
					)
					{
						$task->update([
							'RESPONSIBLE_ID' => $responsible,
						]);
					}
					elseif ($task->checkAccess(ActionDictionary::ACTION_TASK_DELEGATE, \Bitrix\Tasks\Access\Model\TaskModel::createFromId((int) $taskId)))
					{
						$task->delegate($responsible);
					}
					elseif ($task->checkAccess(ActionDictionary::ACTION_TASK_EDIT))
					{
						$task->update([
							'RESPONSIBLE_ID' => $responsible,
						]);
					}
				}
				catch (TasksException $e)
				{
					$this->errors[] = new Error($e->getMessage());

					return [];
				}

				$analytics = Analytics::getInstance($this->userId);

				$params = $this->request('params');

				$groupId = isset($params['GROUP_ID']) ? (int)$params['GROUP_ID'] : 0;
				$isPersonal = isset($params['PERSONAL']) && $params['PERSONAL'] === 'Y';
				$isTimelineMode = isset($params['TIMELINE_MODE']) && $params['TIMELINE_MODE'] === 'Y';
				$sprintId = isset($params['SPRINT_ID']) ? (int)$params['SPRINT_ID'] : -1;

				$subSection = 'list';
				if ($isPersonal)
				{
					if ($isTimelineMode)
					{
						$subSection = 'deadline';
					}
					else
					{
						$subSection = 'planner';
					}
				}
				elseif ($groupId > 0 || $sprintId > 0)
				{
					$subSection = 'kanban';
				}


				$analytics->onTaskUpdate(
					event: Analytics::EVENT['assignee_change'],
					section: Analytics::SECTION[$analytics->getTaskContext($taskId)],
					element: Analytics::ELEMENT['context_menu'],
					subSection: $subSection,
				);


				//tmp, bug #85959
				if (false && ($e = $this->application->GetException()))
				{
					$this->addError($e->getString());
				}
				else if (!$groupAction)
				{
					return $this->getRawData($taskId, $this->request('columnId'));
				}
			}
		}

		return array();
	}

	/**
	 * Provides some actions with task members.
	 * @param string $subAction Sub action code.
	 * @return array
	 */
	protected function addMemberTask(string $subAction): array
	{
		if (
			($taskId = $this->request('taskId')) &&
			($userId = $this->request('userId'))
		)
		{
			$taskIds = (array) $taskId;
			if ($subAction === 'addAccomplice')
			{
				TaskRegistry::getInstance()->load($taskIds, true);
			}
			foreach ($taskIds as $taskId)
			{
				$task = CTaskItem::getInstance($taskId, $this->userId);
				if ($subAction === 'addAccomplice')
				{
					if ($task->isActionAllowed(CTaskItem::ACTION_EDIT))
					{
						$taskModel = TaskModel::createFromId((int)$taskId);
						$members = $taskModel->getMembers();
						$members[RoleDictionary::ROLE_ACCOMPLICE][] = (int)$userId;
						$newTask = clone $taskModel;
						$newTask->setMembers($members);

						if ($task->checkAccess(ActionDictionary::ACTION_TASK_CHANGE_ACCOMPLICES, $newTask))
						{
							\CTasks::addAccomplices($taskId, [$userId]);
						}
					}
				}
				else if ($subAction === 'addAuditor')
				{
					if (
						$task->isActionAllowed(CTaskItem::ACTION_EDIT)
						&& $task->checkAccess(ActionDictionary::ACTION_TASK_ADD_AUDITORS, [(int)$userId])
					)
					{
						\CTasks::addAuditors($taskId, [$userId]);
					}
				}
			}
		}
		return [];
	}

	/**
	 * Provides action to add accomplice for task.
	 * @return array
	 */
	public function addAccompliceTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		return $this->addMemberTask('addAccomplice');
	}

	/**
	 * Provides action to add auditor for task.
	 * @return array
	 */
	public function addAuditorTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		return $this->addMemberTask('addAuditor');
	}

	/**
	 * Provides action to add to favorite task or to remove from.
	 * @param string $subAction Sub action code.
	 * @return array
	 */
	protected function favoriteTask(string $subAction): array
	{
		if ($taskId = $this->request('taskId'))
		{
			$taskIds = (array) $taskId;
			foreach ($taskIds as $taskId)
			{
				$task = CTaskItem::getInstance($taskId, $this->userId);
				if ($subAction === 'add')
				{
					$task->addToFavorite();
				}
				else if ($subAction === 'delete')
				{
					$task->deleteFromFavorite();
				}
			}
		}
		return [];
	}

	/**
	 * Provides action to add to favorite task.
	 * @return array
	 */
	public function addFavoriteTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		return $this->favoriteTask('add');
	}

	/**
	 * Provides action to delete from favorite task.
	 * @return array
	 */
	public function deleteFavoriteTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		return $this->favoriteTask('delete');
	}

	/**
	 * Delegate author's rights of task to others.
	 * @return array
	 */
	public function changeAuthorTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (
			($taskId = $this->request('taskId')) &&
			($author = $this->request('userId'))
		)
		{
			$groupAction = $this->request('groupAction') === 'Y';
			$taskIds = (array) $taskId;
			foreach ($taskIds as $taskId)
			{
				$task = CTaskItem::getInstance($taskId, $this->userId);
				if ($task->checkAccess(ActionDictionary::ACTION_TASK_EDIT))
				{
					try
					{
						$task->update(array('CREATED_BY' => $author));
					}
					catch (\TasksException $e)
					{
						if (!$groupAction)
						{
							$this->addError($e->getMessageOrigin());
							return array();
						}
					}
				}
				//tmp, bug #85959
				if (false && ($e = $this->application->GetException()))
				{
					$this->addError($e->getString());
				}
				else if (!$groupAction)
				{
					return $this->getRawData($taskId, $this->request('columnId'), false);
				}
			}
		}

		return array();
	}

	/**
	 * Set deadline to the task.
	 * @return array
	 */
	public function deadlineTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (
			($taskId = $this->request('taskId')) &&
			($deadline = $this->request('deadline'))
		)
		{
			$groupAction = $this->request('groupAction') === 'Y';
			$deadlineDT = new DateTime($deadline);
			$taskIds = (array) $taskId;
			foreach ($taskIds as $taskId)
			{
				$task = CTaskItem::getInstance($taskId, $this->userId);
				if (
					$task->checkAccess(
						ActionDictionary::ACTION_TASK_DEADLINE,
						['DEADLINE' => $deadline],
					)
				)
				{
					$update = array(
						'DEADLINE' => $deadline
					);
					try
					{
						$fields = $task->getData();
					}
					catch (TasksException $e)
					{
						$this->addError('TASK_LIST_ERROR_CHANGE_DEADLINE');
						return array();
					}

					// if date start great then deadline
					if ($fields['START_DATE_PLAN'] != '')
					{
						$fields['START_DATE_PLAN'] = new DateTime($fields['START_DATE_PLAN']);
						if ($fields['START_DATE_PLAN']->getTimestamp() >= $deadlineDT->getTimestamp())
						{
							$update['START_DATE_PLAN'] = DateTime::createFromTimestamp($deadlineDT->getTimestamp() - $this->timeOffset - 3600);
						}
					}
					// update
					try
					{
						$task->update($update);
					}
					catch (\TasksException $e)
					{
						if (!$groupAction)
						{
							$message = $e->getMessage();
							$data = current(unserialize($message, ['allowed_classes' => false]));
							$this->addError($data['text']);
							return array();
						}
					}
				}
				else if (!$groupAction)
				{
					$this->addError('TASK_LIST_ERROR_CHANGE_DEADLINE');
					return array();
				}

				/*if (($e = $this->application->GetException()))
				{
					$this->addError($e->getString());
					return array();
				}*/

				if (!$groupAction)
				{
					if ($this->arParams['TIMELINE_MODE'] == 'Y')
					{
						$rows = $this->getData(
							['ID' => $taskId]
						);
						if ($rows)
						{
							return array_shift($rows);
						}
					}
					else
					{
						return $this->getRawData($taskId, $this->request('columnId'));
					}
				}
			}
		}

		return array();
	}

	/**
	 * Changes task group.
	 * @return array
	 */
	public function changeGroupTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (
			($taskId = $this->request('taskId')) &&
			($groupId = $this->request('groupId')) &&
			Loader::includeModule('socialnetwork')
		)
		{
			$userInGroup = \CSocNetUserToGroup::getUserRole(
				$this->userId,
				$groupId
			) !== false;
			if (!$userInGroup)
			{
				return [];
			}
			$taskIds = (array) $taskId;
			foreach ($taskIds as $taskId)
			{
				$task = CTaskItem::getInstance($taskId, $this->userId);
				if ($task->isActionAllowed(CTaskItem::ACTION_EDIT))
				{
					$task->update([
						'GROUP_ID' => $groupId
					]);
				}
			}
		}

		return [];
	}

	/**
	 * Deletes task.
	 * @return array
	 */
	public function deleteTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if ($taskId = $this->request('taskId'))
		{
			$taskIds = (array) $taskId;
			foreach ($taskIds as $taskId)
			{
				$task = CTaskItem::getInstance($taskId, $this->userId);
				if ($task->isActionAllowed(CTaskItem::ACTION_REMOVE))
				{
					$task->delete();
				}
			}
		}

		return [];
	}

	/**
	 * Group similar actions.
	 * @param string $code Code of action.
	 * @return array
	 */
	protected function actionsSimilar(string $code): array
	{
		if (($taskId = $this->request('taskId')))
		{
			$groupAction = $this->request('groupAction') === 'Y';
			$taskIds = (array) $taskId;
			foreach ($taskIds as $taskId)
			{
				switch ($code)
				{
					case 'start':
					case 'pause':
						$task = CTaskItem::getInstance($taskId, $this->userId);
						if ($task->checkAccess($code === 'start' ? ActionDictionary::ACTION_TASK_START : ActionDictionary::ACTION_TASK_PAUSE))
						{
							if ($code === 'start')
							{
								$task->startExecution();
							}
							else
							{
								$task->pauseExecution();
							}
						}
						break;
					case 'complete':
						$this->completeTask($taskId);
						break;
					case 'mute':
						try
						{
							UserOption::add($taskId, $this->userId, UserOption\Option::MUTED);
						}
						catch (\Bitrix\Main\DB\DuplicateEntryException)
						{
						}
						break;
					case 'unmute':
						UserOption::delete($taskId, $this->userId, UserOption\Option::MUTED);
						break;
				}
				//tmp, bug #85959
				if (false && ($e = $this->application->GetException()))
				{
					$this->addError($e->getString());
				}
				else if (!$groupAction)
				{
					return $this->getRawData($taskId, $this->request('columnId'));
				}
			}
		}

		return [];
	}

	private function completeTask(int $taskId): void
	{
		try
		{
			$task = CTaskItem::getInstance($taskId, $this->userId);
			if (!$task->checkAccess(ActionDictionary::ACTION_TASK_COMPLETE_RESULT))
			{
				$this->addError('TASKS_KANBAN_RESULT_REQUIRED');
				return;
			}

			if (
				$task->checkAccess(ActionDictionary::ACTION_TASK_COMPLETE)
				|| $task->checkAccess(ActionDictionary::ACTION_TASK_APPROVE)
			)
			{
				$task->complete();
				$this->onTaskComplete();
			}
		}
		catch(Exception $exception)
		{
			$this->addError($exception->getMessage());
		}
	}

	private function completeParentTask(int $taskId): void
	{
		try
		{
			if ($this->getTaskCompletionService()->hasFinalStatus($taskId))
			{
				return;
			}
		}
		catch (Exception $exception)
		{
			$this->addError($exception->getMessage());

			return;
		}

		$this->completeTask($taskId);
	}

	private function canCompleteParentTask(int $taskId): bool
	{
		try
		{
			if ($this->getTaskCompletionService()->hasFinalStatus($taskId))
			{
				return true;
			}

			$task = CTaskItem::getInstance($taskId, $this->userId);
			if (!$task->checkAccess(ActionDictionary::ACTION_TASK_COMPLETE_RESULT))
			{
				$this->addError('TASKS_KANBAN_RESULT_REQUIRED');

				return false;
			}

			if (!$this->getTaskCompletionService()->canCompleteWithChecklist($taskId, $this->userId))
			{
				$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

				return false;
			}
		}
		catch (Exception $exception)
		{
			$this->addError($exception->getMessage());

			return false;
		}

		return true;
	}

	protected function completeTaskWithChecklist(int $taskId): bool
	{
		return $this->completeTaskStrict($taskId, true);
	}

	protected function completeTaskStrict(int $taskId, bool $completeWithChecklist): bool
	{
		$result = $this->getTaskCompletionService()->complete(
			$taskId,
			new UpdateConfig(
				userId: $this->userId,
				useConsistency: true,
			),
			withCheckList: $completeWithChecklist,
		);
		if (!$result->isSuccess())
		{
			$this->copyError($result->getErrors());

			return false;
		}

		return true;
	}

	protected function moveScrumTaskStageRelationsAndComplete(
		int $taskId,
		array $taskStageRelations,
		int $stageId,
		bool $completeWithChecklist = true,
	): bool
	{
		if ($taskStageRelations === [])
		{
			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');

			return false;
		}

		$movedStageRelations = [];
		try
		{
			foreach ($taskStageRelations as $taskStageRelation)
			{
				$moveResult = $this->moveTaskStageRelation(
					(int)$taskStageRelation['ID'],
					$stageId,
				);
				if (!$moveResult->isSuccess())
				{
					$this->copyError($moveResult->getErrors());
					$this->rollbackTaskStageRelations($movedStageRelations);

					return false;
				}

				$movedStageRelations[] = $taskStageRelation;
			}

			$isCompleted = $completeWithChecklist
				? $this->completeTaskWithChecklist($taskId)
				: $this->completeTaskStrict($taskId, false)
			;
			if ($isCompleted)
			{
				return true;
			}
		}
		catch (\Throwable $operationException)
		{
			$this->rollbackTaskStageRelations($movedStageRelations);

			throw $operationException;
		}

		$this->rollbackTaskStageRelations($movedStageRelations);

		return false;
	}

	protected function rollbackTaskStageRelations(array $taskStageRelations): void
	{
		foreach (array_reverse($taskStageRelations) as $taskStageRelation)
		{
			try
			{
				$rollbackResult = $this->moveTaskStageRelation(
					(int)$taskStageRelation['ID'],
					(int)$taskStageRelation['STAGE_ID'],
				);
				if (!$rollbackResult->isSuccess())
				{
					$this->copyError($rollbackResult->getErrors());
				}
			}
			catch (\Throwable)
			{
				$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
			}
		}
	}

	protected function moveTaskStageRelation(int $relationId, int $stageId): \Bitrix\Main\Result
	{
		return (new MoveTaskCommand(
			relationId: $relationId,
			stageId: $stageId,
		))->run();
	}

	protected function getTaskCompletionService(): TaskCompletionService
	{
		return Container::getInstance()->get(TaskCompletionService::class);
	}

	private function renewTask(int $taskId): void
	{
		try
		{
			$task = CTaskItem::getInstance($taskId, $this->userId);
			if (
				$task->checkAccess(ActionDictionary::ACTION_TASK_RENEW)
				|| $task->checkAccess(ActionDictionary::ACTION_TASK_APPROVE)
			)
			{
				$queryObject = \CTasks::getList(
					[],
					['ID' => $taskId, '=STATUS' => Status::COMPLETED],
					['ID'],
					['USER_ID' => $this->userId]
				);
				if ($queryObject->fetch())
				{
					$task->renew();
				}
			}
		}
		catch(Exception $exception)
		{
			$this->addError($exception->getMessage());
		}
	}

	private function canRenewParentTask(int $taskId): bool
	{
		try
		{
			$queryObject = \CTasks::getList(
				[],
				['ID' => $taskId, 'STATUS' => Status::getCompletedStatuses()],
				['ID'],
				['USER_ID' => $this->userId]
			);
			if (!$queryObject->fetch())
			{
				return true;
			}

			$task = CTaskItem::getInstance($taskId, $this->userId);
			if (
				$task->checkAccess(ActionDictionary::ACTION_TASK_RENEW)
				|| $task->checkAccess(ActionDictionary::ACTION_TASK_APPROVE)
			)
			{
				return true;
			}

			$this->addError('TASK_LIST_TASK_ACTION_DENIED_V2');
		}
		catch (Exception $exception)
		{
			$this->addError($exception->getMessage());
		}

		return false;
	}

	/**
	 * Start task exection.
	 * @return array
	 */
	public function startTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		return $this->actionsSimilar('start');
	}

	/**
	 * Pause task exection.
	 * @return array
	 */
	public function pauseTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		return $this->actionsSimilar('pause');
	}

	/**
	 * Mute task.
	 * @return array
	 */
	public function muteTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		return $this->actionsSimilar('mute');
	}

	/**
	 * Unmute task.
	 * @return array
	 */
	public function unmuteTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		return $this->actionsSimilar('unmute');
	}

	/**
	 * Prepare completion without changing the task or its checklist.
	 */
	public function prepareMyPlanTaskCompletionAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$request = $this->getMyPlanCompletionRequest();
		$taskId = $this->getMyPlanCompletionTaskId($request);
		if ($taskId === null)
		{
			return [];
		}

		try
		{
			$access = $this->getTaskAccessService();
			if (!$access->can($this->userId, ActionDictionary::ACTION_TASK_READ, $taskId))
			{
				$this->copyError([$access->getUserError() ?? new Error('Access denied', 'ACCESS_DENIED')]);

				return [];
			}

			if ($this->getTaskCompletionService()->hasFinalStatus($taskId))
			{
				return ['isFinal' => true, 'snapshot' => null];
			}

			$resultRequired = false;
			$canComplete = CompletionAccessRule::isSatisfiedBy(
				function (string $action) use ($access, $taskId, &$resultRequired): bool {
					$allowed = $access->can($this->userId, $action, $taskId);
					$resultRequired = !$allowed && $action === ActionDictionary::ACTION_TASK_COMPLETE_RESULT;

					return $allowed;
				},
			);
			if (!$canComplete)
			{
				if ($resultRequired)
				{
					$this->addError('TASKS_KANBAN_RESULT_REQUIRED');
				}
				else
				{
					$this->copyError([$access->getUserError() ?? new Error('Access denied', 'ACCESS_DENIED')]);
				}

				return [];
			}

			return [
				'isFinal' => false,
				'snapshot' => $this->getCheckListCompletionSnapshotService()->getByTaskId($taskId),
			];
		}
		catch (\Throwable $exception)
		{
			$this->copyError([new Error($exception->getMessage(), $exception->getCode())]);

			return [];
		}
	}

	public function completeTaskAction(bool $completeChecklist = false): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		if (!$completeChecklist)
		{
			return $this->actionsSimilar('complete');
		}

		$request = $this->getMyPlanCompletionRequest();

		$taskId = $this->getMyPlanCompletionTaskId($request);
		if ($taskId === null)
		{
			return [];
		}

		try
		{
			$result = $this->getTaskCompletionService()->complete(
				taskId: $taskId,
				config: new UpdateConfig(userId: $this->userId, useConsistency: true),
				withCheckList: true,
				completionConfig: new CompletionConfig(
					completeCheckListForFinalTask: false,
					useBatchCheckListCompletion: false,
				),
			);
			if (!$result->isSuccess())
			{
				$this->copyError($result->getErrors());

				return [];
			}
		}
		catch (\Throwable $exception)
		{
			$this->copyError([new Error($exception->getMessage(), $exception->getCode())]);

			return [];
		}

		return $this->getAcceptedMyPlanCompletionResponse($taskId, $request);
	}

	public function approveMyPlanTaskAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$request = $this->getMyPlanCompletionRequest();
		$taskId = $this->getMyPlanCompletionTaskId($request);
		if ($taskId === null)
		{
			return [];
		}

		try
		{
			$result = $this->getTaskCompletionService()->approve(
				$taskId,
				new UpdateConfig(userId: $this->userId, useConsistency: true),
			);
			if (!$result->isSuccess())
			{
				$this->copyError($result->getErrors());

				return [];
			}
		}
		catch (\Throwable $exception)
		{
			$this->copyError([new Error($exception->getMessage(), $exception->getCode())]);

			return [];
		}

		return $this->getAcceptedMyPlanCompletionResponse($taskId, $request);
	}

	private function getAcceptedMyPlanCompletionResponse(int $taskId, array $request): array
	{
		$errorsBeforeRead = $this->errors;
		try
		{
			$item = $this->getRawData($taskId, $request['columnId'] ?? false) ?: null;
			if (!$this->isConsistentMyPlanCard($item, $taskId) || $this->errors !== $errorsBeforeRead)
			{
				$item = null;
			}
		}
		catch (\Throwable)
		{
			$item = null;
		}
		finally
		{
			$this->errors = $errorsBeforeRead;
		}

		return ['operationAccepted' => true, 'item' => $item];
	}

	/**
	 * The grid draws the returned card over the completed task without checking it, so a card of
	 * another task or with an unusable status has to stay out of the accepted response.
	 */
	private function isConsistentMyPlanCard(mixed $item, int $taskId): bool
	{
		return is_array($item)
			&& (is_int($item['id'] ?? null) || is_string($item['id'] ?? null))
			&& (string)$item['id'] === (string)$taskId
			&& (is_int($item['columnId'] ?? null) || is_string($item['columnId'] ?? null))
			&& $item['columnId'] !== ''
			&& is_array($item['data'] ?? null)
			&& is_bool($item['data']['completed'] ?? null)
			&& is_bool($item['data']['completed_supposedly'] ?? null)
			&& !($item['data']['completed'] && $item['data']['completed_supposedly'])
		;
	}

	protected function getMyPlanCompletionRequest(): array
	{
		$request = Application::getInstance()->getContext()->getRequest();

		return $request->getJsonList()->toArray() + $request->toArray();
	}

	private function getMyPlanCompletionTaskId(array $request): ?int
	{
		$taskId = $request['taskId'] ?? null;
		$validId = (is_int($taskId) || (is_string($taskId) && preg_match('/^[0-9]+$/D', $taskId) === 1))
			&& (int)$taskId > 0;
		$groupAction = $request['groupAction'] ?? null;
		$groupMode = $request['groupMode'] ?? null;
		$inactiveFlags = [null, false, 0, '', '0', 'N'];
		if (
			!$validId
			|| ($this->arParams['PERSONAL'] ?? null) !== 'Y'
			|| ($this->arParams['TIMELINE_MODE'] ?? null) === 'Y'
			|| !in_array($groupAction, $inactiveFlags, true)
			|| !in_array($groupMode, $inactiveFlags, true)
		)
		{
			$this->addInvalidMyPlanCompletionContextError();

			return null;
		}

		return (int)$taskId;
	}

	private function addInvalidMyPlanCompletionContextError(): void
	{
		$this->errors[] = new Error(
			Loc::getMessage('TASK_LIST_TASK_ACTION_DENIED'),
			'TASKS_KANBAN_INVALID_COMPLETION_CONTEXT',
		);
	}

	protected function getTaskAccessService(): TaskAccessService
	{
		return Container::getInstance()->getTaskAccessService();
	}

	protected function getCheckListCompletionSnapshotService(): CheckListCompletionSnapshotService
	{
		return Container::getInstance()->get(CheckListCompletionSnapshotService::class);
	}

	/**
	 * Converter tasks of My Plan.
	 * @return array
	 */
	public function converterMPAction(): array
	{
		if (!$this->checkBeforeAction())
		{
			return [];
		}

		$params = $this->arParams;

		if ($params['PERSONAL'] === 'Y')
		{
			$lastId = $this->request('last');
			$checkStages = StagesTable::getStages(
				$params['STAGES_ENTITY_ID'],
				true
			);
			[$rows, $res] = $this->getList(array(
				'select' => array(
					'ID'
				),
				'navigate' => array(
					'NAV_PARAMS' => array(
						'nTopCount' => 50
					)
				),
				'filter' => array(
					'MEMBER' => $params['STAGES_ENTITY_ID'],
					'>ID' => $lastId
				),
				'order' => array(
					'ID' => 'ASC'
				)
			), true);
			if (!empty($rows))
			{
				$defaultStageId = StagesTable::getDefaultStageId(
					$params['STAGES_ENTITY_ID']
				);
				// check for each task that it exists in TaskStageTable
				$ids = array();
				$checkTS = array();
				foreach ($rows as $row)
				{
					$ids[] = $row['ID'];
				}
				$resTS = TaskStageTable::getList(array(
					'filter' => array(
						'STAGE_ID' => array_keys($checkStages),
						'TASK_ID' => $ids
					)
				));
				while ($rowTS = $resTS->fetch())
				{
					if (!isset($checkTS[$rowTS['TASK_ID']]))
					{
						$checkTS[$rowTS['TASK_ID']] = array();
					}
					$checkTS[$rowTS['TASK_ID']][] = $rowTS['ID'];
				}
				foreach ($rows as $row)
				{
					// if double exists, remove all excepts last
					if (is_array($checkTS[$row['ID']] ?? null) && count($checkTS[$row['ID']] ?? []) > 1)
					{
						array_pop($checkTS[$row['ID']]);

						$toDelete = $checkTS[$row['ID']];
						Collection::normalizeArrayValuesByInt($toDelete, false);

						(new DeleteTaskStageRelationCommand(
							relationIds: $toDelete
						))->run();
					}
					// not exists in any stage - add in default
					elseif (!isset($checkTS[$row['ID']]))
					{
						(new AddTaskStageRelationCommand(
							taskId: (int)$row['ID'],
							stageId: $defaultStageId,
						))->run();
					}
					$lastId = $row['ID'];
				}
				$finish = false;
			}
			else
			{
				$finish = true;
			}
			// flag that all right
			if ($finish)
			{
				\CUserOptions::setOption(
					'tasks',
					'personal_kanban_version',
					StagesTable::MY_PLAN_VERSION,
					false,
					$params['STAGES_ENTITY_ID']
				);
			}

			return array(
				'processed' => count($rows),
				'last' => $lastId,
				'finish' => $finish
			);
		}

		return [];
	}

	/**
	 * Save user selected fields for tasks view in kanban.
	 */
	public function saveUserSelectedFieldsAction(): bool
	{
		if (!$this->checkBeforeAction())
		{
			return false;
		}

		$fields = $this->request('fields');
		if (empty($fields))
		{
			return false;
		}

		return $this->displayService->saveUserSelectedFields($fields);
	}

	private function isScrum(): bool
	{
		if (isset($this->arParams['IS_SCRUM']) && $this->arParams['IS_SCRUM'] === true)
		{
			return true;
		}

		return false;
	}

	private function getViewModeType(): ViewModeType
	{
		if ($this->isScrum())
		{
			return ViewModeType::Scrum;
		}

		$mode = 'kanban';

		if (isset($this->arParams['TIMELINE_MODE']) && $this->arParams['TIMELINE_MODE'] === 'Y')
		{
			$mode .= '_timeline';
		}

		if (isset($this->arParams['PERSONAL']) && $this->arParams['PERSONAL'] === 'Y')
		{
			$mode .= '_personal';
		}

		return ViewModeType::tryFrom($mode);
	}

	/**
	 * The method removes extra task ids from pull that should not be in the current kanban grid.
	 *
	 * @param array $inputTaskIds Input task ids.
	 * @param int $parentId Non-zero if this is a grid of subtasks.
	 * @param int $groupId Group id.
	 * @param int $userId User id.
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	private function sortTaskIdsByScrumFilter(
		array $inputTaskIds,
		int $parentId,
		int $groupId,
		int $userId
	): array
	{
		$isChildScrumGrid = $parentId !== 0;

		$taskService = new TaskService($userId);

		if ($isChildScrumGrid)
		{
			$subTaskIds = $taskService->getSubTaskIds($groupId, $parentId, false);

			return array_intersect($inputTaskIds, $subTaskIds);
		}
		else
		{
			$itemService = new ItemService();
			$sprintService = new SprintService();

			$sprint = $sprintService->getActiveSprintByGroupId($groupId);
			if ($sprint->isEmpty())
			{
				return [];
			}

			$taskIds = [];

			$scrumManager = new ScrumManager($groupId);

			$mapOfExistenceOfSubtasks = $scrumManager->buildMapOfExistenceOfSubtasks(
				$sprint->getId(),
				$itemService->getTaskIdsByEntityId($sprint->getId())
			);

			$queryObject = TaskTable::getList([
				'filter' => [
					'@ID' => $inputTaskIds,
					'GROUP_ID' => $groupId,
				],
				'select' => ['ID', 'PARENT_ID', 'PARENT_GROUP_ID' => 'PARENT.GROUP_ID'],
			]);
			while ($data = $queryObject->fetch())
			{
				$isChildTask = ((int) $data['PARENT_ID']) > 0;
				if ($isChildTask)
				{
					$hasParentTaskInCurrentProject = (int)$data['PARENT_GROUP_ID'] === $groupId;
					if (!$hasParentTaskInCurrentProject)
					{
						$taskIds[] = (int) $data['ID'];
					}
				}
				else
				{
					$isParentTaskInCurrentSprint = !empty($mapOfExistenceOfSubtasks[$data['ID']]);
					if ($isParentTaskInCurrentSprint)
					{
						$scrumItem = current($itemService->getItemsBySourceIds([$data['ID']]));
						$isParentTaskInProcess = (
							$scrumItem
							&& !$scrumItem->getInfo()->isVisibilitySubtasks()
						);
						if ($isParentTaskInProcess)
						{
							$taskIds[] = (int) $data['ID'];
						}
					}
					else
					{
						$taskIds[] = (int) $data['ID'];
					}
				}
			}

			return $taskIds;
		}
	}

	private function onTaskComplete(): void
	{
		if ($this->isScrum())
		{
			Analytics::getInstance($this->userId)->onTaskComplete(
				Analytics::SECTION['scrum'],
				Analytics::SUB_SECTION['kanban'],
				Analytics::ELEMENT['complete_button'],
			);
		}
	}

	private function getStageIdsWithTasks(array $stages): array
	{
		$stagesWithTasks = array_filter($stages, static fn (array $column): bool => (int)$column['total'] > 0 || $column['type'] === StagesTable::SYS_TYPE_NEW);
		$stagesWithTasks = array_column($stagesWithTasks, 'id');

		Collection::normalizeArrayValuesByInt($stagesWithTasks, false);

		return $stagesWithTasks;
	}

	public function configureActions(): array
	{
		return [];
	}

	public function getErrorByCode($code): void
	{
		return;
	}

	public function getErrors()
	{
		return $this->errors;
	}
}
