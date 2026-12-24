<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Api\Data\WorkflowStateService\WorkflowStateFilter;
use Bitrix\Bizproc\Api\Service\TaskService;
use Bitrix\Bizproc\Api\Service\WorkflowCommentService;
use Bitrix\Bizproc\Internal\Config\AirDesignFeature;
use Bitrix\Bizproc\Internal\Config\ConsultationFormFeature;
use Bitrix\Bizproc\Internal\Config\SimilarTasksSuggestionFeature;
use Bitrix\Bizproc\Internal\Service\Approval\AvailabilityService;
use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Grid\Filter\EmployeeSelectorEntities;
use Bitrix\Bizproc\Internal\Integration\UI\ConsultationButtonFactory;
use Bitrix\Bizproc\Internal\Service\Consultation\ConsultationFormConfigProvider;
use Bitrix\Bizproc\Internal\Service\Consultation\ConsultationSource;
use Bitrix\Bizproc\Internal\Service\Approval\RuleChainCoverage;
use Bitrix\Bizproc\Internal\Service\Approval\RuleChainProvider;
use Bitrix\Bizproc\Internal\Service\TaskSuggestion\SuggestionPreferenceService;
use Bitrix\Bizproc\Public\Provider\Approval\RunStatus;
use Bitrix\Bizproc\Public\Provider\Approval\RunStatusProvider;
use Bitrix\Bizproc\Public\Service\Approval\RuleSetAccessService;
use Bitrix\Bizproc\UI\WorkflowUserGridView;
use Bitrix\Lists\Api\Service\ServiceFactory\ProcessService;
use Bitrix\Lists\Api\Service\ServiceFactory\ServiceFactory;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Errorable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Bizproc\Api\Data\WorkflowStateService\WorkflowStateToGet;
use Bitrix\Bizproc\Api\Service\WorkflowStateService;
use Bitrix\Bizproc\Api\Response\WorkflowStateService\GetListResponse;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;

class BizprocUserProcesses extends CBitrixComponent implements Errorable, Controllerable
{
	protected const GRID_ID = 'bizproc_user_processes_v2';
	protected const NAVIGATION_ID = 'page';
	protected const FILTER_ID = self::GRID_ID . '_filter';
	protected const ACTION_PERFORM_GROUP = 'perform_group';
	protected const FILTER_OPTIONS_CATEGORY = 'main.ui.filter';
	protected const PRESET_HASH_OPTION = 'bizproc_user_processes_presets_hash';

	/** The longest list of document types the editor of the rules is offered: a choice, not a catalogue. */
	private const MAX_APPROVAL_DOCUMENT_TYPES = 100;

	private ErrorCollection $errorCollection;
	private \Bitrix\Main\UI\Filter\Options $filterOptions;
	private \Bitrix\Main\Grid\Options $gridOptions;

	private int $targetUserId;

	private ?RuleChainProvider $ruleChain = null;

	private ?RunStatusProvider $runStatusProvider = null;

	/** Whether the rows of this list may carry the mark of automatic approval, once it has been asked for. */
	private ?bool $isAutoApprovalAvailable = null;

	/**
	 * The processes the list is limited to. Empty for the list of the section: it shows everything the
	 * person has. Filled when the list is opened for a group of similar processes - the pass hands the
	 * group over and the list shows that group and nothing else.
	 *
	 * @var string[]
	 */
	private array $filterWorkflowIds = [];

	/**
	 * The tasks the list was opened for. Empty everywhere but the surface of a set of tasks: the offer of
	 * the similar ones shows its set as this list, and a row of the list is a process. A process holding a
	 * second task of the person would otherwise name that other task, and the decision of the group would
	 * reach a task nobody read.
	 *
	 * @var int[]
	 */
	private array $rowTaskIds = [];

	/**
	 * The group action the list opens with already chosen, and whether every row of it starts marked.
	 * Both are filled when the list is opened for a group: the person came from a pass that had already
	 * picked an action, and the group is what the pass asks about - so nothing has to be picked twice.
	 */
	private string $groupAction = '';
	private bool $preselectAll = false;

	private const WORKFLOW_FIELDS_TO_LOAD = [
		'STARTED_BY',
		'STATE_TITLE',
		'MODIFIED',
		'STARTED',
		// the similarity hash of a task is built on the template of its process, so the row must load it
		'WORKFLOW_TEMPLATE_ID',
		'TEMPLATE.NAME',
	];

	public function configureActions()
	{
		return [];
	}

	public function __construct($component = null)
	{
		parent::__construct($component);

		$this->errorCollection = new ErrorCollection();
		$this->filterOptions = new \Bitrix\Main\UI\Filter\Options(static::FILTER_ID);
		$this->gridOptions = new \Bitrix\Main\Grid\Options(static::GRID_ID);
	}

	public function addErrors(array $errors): static
	{
		$this->errorCollection->add($errors);

		return $this;
	}

	public function getErrorByCode($code): ?Error
	{
		return $this->errorCollection->getErrorByCode($code);
	}

	public function getErrors(): array
	{
		return $this->errorCollection->toArray();
	}

	public function setError(Error $error): static
	{
		$this->errorCollection->setError($error);

		return $this;
	}

	public function hasErrors(): bool
	{
		return !$this->errorCollection->isEmpty();
	}

	/**
	 * @param string[] $ids The processes the push named.
	 * @param int[] $taskIds The tasks the rows of those processes stand for, as the list drew them. The
	 *   parameters of the component do not survive a call of an action, so the surface of a set says it
	 *   here; a redrawn row would otherwise fall back to the task its list leads with and stop naming the
	 *   task the decision of the group reaches.
	 */
	public function loadWorkflowsAction(array $ids, array $taskIds = []): ?array
	{
		$this->init();
		if (!$this->hasErrors())
		{
			$this->checkRights();
		}

		if ($this->hasErrors())
		{
			return null;
		}

		$workflowIds = [];
		foreach ($ids as $id)
		{
			if (is_string($id) && $id)
			{
				$workflowIds[] = $id;
			}
		}

		$workflowIds = $this->narrowToRowsThisListMayGrow($workflowIds);

		if (!$workflowIds)
		{
			return null;
		}

		// the filter of the surface is put first and the rows asked for after it: a list limited to a group
		// filters by the whole group, and applied last that filter would answer with the group instead of
		// the rows the push named
		$request = (new WorkflowStateToGet())
			->setAdditionalSelectFields(static::WORKFLOW_FIELDS_TO_LOAD)
		;
		$this->setFilterToRequest($request);
		$request
			->setFilterWorkflowIds($workflowIds)
			->setLimit(count($workflowIds))
		;

		$service = new WorkflowStateService();

		$response = $service->getList($request);

		if (!$response->isSuccess())
		{
			$this->addErrors($response->getErrors());

			return null;
		}

		return [
			'workflows' => $this->getWorkflowsViewData(
				$response,
				static::toTaskIds($taskIds, count($workflowIds)),
			),
		];
	}

	/**
	 * The rows of a push this list is allowed to answer with. A surface of a group is one step of a group
	 * action and shows that group alone, so a process outside the group is not a row it may grow. The
	 * section of the portal answers with no more rows than it draws on a page.
	 *
	 * @param string[] $workflowIds Identifiers the push named.
	 * @return string[]
	 */
	private function narrowToRowsThisListMayGrow(array $workflowIds): array
	{
		if ($this->isGroupSurface())
		{
			return array_values(array_intersect($workflowIds, $this->filterWorkflowIds));
		}

		return array_slice($workflowIds, 0, $this->getPageNavigation()->getLimit());
	}

	/**
	 * The counters as they stand now. The panel of counters is drawn once with the page and lives outside
	 * the grid, so a grid reloaded after a group action leaves it showing what was true before: the push
	 * of the portal is what updates it, and a portal without one would keep the old number on the screen
	 * until the page is reloaded.
	 *
	 * A list limited to a group is not asked about: it counts the rows it shows by itself.
	 */
	public function loadCountersAction(): ?array
	{
		$this->init();
		if (!$this->hasErrors())
		{
			$this->checkRights();
		}

		if ($this->hasErrors())
		{
			return null;
		}

		$userCounters = new \Bitrix\Bizproc\Workflow\WorkflowUserCounters($this->getCurrentUserId());
		$userCounters->sync();

		return [
			'counters' => [
				'task' => $userCounters->getTask(),
				'comment' => $userCounters->getComment(),
			],
		];
	}

	/**
	 * The document types the rules of automatic approval may be written for. Asked for when the editor
	 * is opened and never with the page: the captions are read from the modules the types belong to,
	 * and a person who never opens the editor pays for none of them.
	 */
	public function getApprovalDocumentTypesAction(): ?array
	{
		$this->init();
		if (!$this->hasErrors())
		{
			$this->checkRights();
		}

		if ($this->hasErrors() || !$this->isApprovalRulesEditorAvailable())
		{
			return null;
		}

		return [
			'documentTypes' => $this->readApprovalDocumentTypes(),
		];
	}

	public function delegateTasksAction(array $taskIds, int $toUserId): ?array
	{
		$this->init();
		if (!$this->hasErrors())
		{
			$this->checkRights();
		}

		if (!$this->hasErrors() && $toUserId > 0)
		{
			$preparedTaskIds = [];
			foreach ($taskIds as $id)
			{
				if (is_numeric($id))
				{
					$preparedTaskIds[] = (int)$id;
				}
			}

			$taskService = new TaskService(
				new \Bitrix\Bizproc\Api\Service\TaskAccessService($this->getCurrentUserId()),
			);

			$delegateRequest = new \Bitrix\Bizproc\Api\Request\TaskService\DelegateTasksRequest(
				$preparedTaskIds,
				$this->getTargetUserId(),
				$toUserId,
				$this->getCurrentUserId(),
			);
			$delegationResult = $taskService->delegateTasks($delegateRequest);

			if ($delegationResult->isSuccess())
			{
				return [
					'message' => $delegationResult->getSuccessDelegateTaskMessage(),
				];
			}
			else
			{
				$this->addErrors($delegationResult->getErrors());
			}
		}

		return null;
	}

	public function executeComponent(): void
	{
		global $APPLICATION;

		$this->init();

		// the surface of a group names the group, not the section of the portal it borrows its list from
		$APPLICATION->SetTitle(
			$this->isGroupSurface()
				? Loc::getMessage('BIZPROC_USER_PROCESSES_SIMILAR_TITLE')
				: Loc::getMessage('BIZPROC_USER_PROCESSES_TITLE')
		);

		$this->fillGridInfo();

		if (!$this->hasErrors())
		{
			$this->checkRights();

			$this->addToolbar();
			$this->fillCounters();
			$this->fillGridData();
			$this->fillGridActions();
			$this->fillSuggestionVisibility();
			$this->subscribeToPushes();

			$this->includeComponentTemplate();

			return;
		}

		$this->includeComponentTemplate('error');
	}

	private function subscribeToPushes(): void
	{
		$pageNavigation = $this->getPageNavigation();

		if (Loader::includeModule('pull') && $pageNavigation->getOffset() === 0)
		{
			\Bitrix\Bizproc\Integration\Push\WorkflowPush::subscribeUser($this->getCurrentUserId());
			$this->arResult['mustSubscribeToPushes'] = true;
		}
	}

	private function init(): void
	{
		$this->checkModules();
		$this->arResult['viewData'] = [];
		// the surface of a group is the same list and gets the same view
		$this->arResult['viewData']['useAirDesign'] = AirDesignFeature::isEnabled();
		$this->filterWorkflowIds = $this->readWorkflowIdsParam();
		$this->rowTaskIds = $this->readTaskIdsParam();
		$this->groupAction = is_string($this->arParams['GROUP_ACTION'] ?? null)
			? trim($this->arParams['GROUP_ACTION'])
			: ''
		;
		// rows are marked in advance for a group and for nothing else: the section of the portal is opened
		// to be read, and a request asking for it marked is not the person marking it
		$this->preselectAll = $this->isGroupSurface() && ($this->arParams['PRESELECT_ALL'] ?? null) === 'Y';
	}

	/**
	 * Whether the list was opened as the surface of a group: limited to the processes of that group, with
	 * the group actions ready. Such a list is one step of a group action and not the section of the
	 * portal - there is nothing to search in a group the person is already looking at, and nothing to
	 * start from it.
	 */
	private function isGroupSurface(): bool
	{
		return $this->filterWorkflowIds !== [];
	}

	/**
	 * The group of processes the list was opened for, out of the parameters of the component. Identifiers
	 * of a process are strings; anything else is not one and is dropped rather than searched for.
	 *
	 * The group is no larger than a page of the grid: a group is marked on one page, so a bigger one is
	 * not something a person could have put together. The group reaches here in the address of the
	 * slider, and a request line the portal is willing to carry is what bounds it.
	 *
	 * @return string[]
	 */
	private function readWorkflowIdsParam(): array
	{
		$ids = $this->arParams['WORKFLOW_IDS'] ?? null;

		if (is_string($ids))
		{
			$ids = explode(',', $ids);
		}

		if (!is_array($ids))
		{
			return [];
		}

		$prepared = [];
		foreach ($ids as $id)
		{
			$id = is_string($id) ? trim($id) : '';
			if ($id !== '')
			{
				$prepared[] = $id;
			}
		}

		return array_slice(array_values(array_unique($prepared)), 0, $this->getMaxGroupSize());
	}

	/**
	 * The tasks the rows of the list stand for, out of the parameters of the component. They travel in the
	 * address of the slider beside the group itself and are bounded the same way; the row takes its own out
	 * of them by the identifier, so a set shortened on the way costs a row its task and never gives it a
	 * task of another row.
	 *
	 * @return int[]
	 */
	private function readTaskIdsParam(): array
	{
		$ids = $this->arParams['TASK_IDS'] ?? null;

		if (is_string($ids))
		{
			$ids = explode(',', $ids);
		}

		if (!is_array($ids))
		{
			return [];
		}

		return static::toTaskIds($ids, $this->getMaxGroupSize());
	}

	/**
	 * @param mixed[] $ids
	 * @return int[]
	 */
	private static function toTaskIds(array $ids, int $limit): array
	{
		$prepared = [];
		foreach ($ids as $id)
		{
			if ((is_string($id) || is_int($id)) && (int)$id > 0)
			{
				$prepared[] = (int)$id;
			}
		}

		return array_slice(array_values(array_unique($prepared)), 0, $limit);
	}

	/** The largest page the grid of this list offers: the ceiling of a group it can be limited to. */
	private function getMaxGroupSize(): int
	{
		return max(array_map(static fn(array $size): int => (int)$size['VALUE'], $this->getPageSizes()));
	}

	private function checkModules(): void
	{
		if (!\Bitrix\Main\Loader::includeModule('bizproc'))
		{
			$errorMessage = Loc::getMessage('BIZPROC_USER_PROCESSES_MODULE_ERROR', ['#MODULE#' => 'bizproc']);
			$this->setError(new Error($errorMessage));
		}
	}

	private function checkRights(): void
	{
		$accessService = new \Bitrix\Bizproc\Api\Service\TaskAccessService($this->getCurrentUserId());

		$taskViewAccessResult = $accessService->checkViewTasks($this->getTargetUserId());
		if (!$taskViewAccessResult->isSuccess())
		{
			$this->targetUserId = $this->getCurrentUserId();
			$this->addErrors($taskViewAccessResult->getErrors());
		}
	}

	private function fillGridInfo(): void
	{
		$this->arResult['gridId'] = static::GRID_ID;
		$this->arResult['filterId'] = static::FILTER_ID;
		$this->arResult['navigationId'] = static::NAVIGATION_ID;
		$this->arResult['gridColumns'] = $this->getGridColumns();
		$this->arResult['pageNavigation'] = $this->getListPageNavigation();
		$this->arResult['pageSizes'] = $this->getPageSizes();
		$this->arResult['maxGroupSize'] = $this->getMaxGroupSize();
	}

	/**
	 * What the surface has to know about the offer of the similar tasks: whether the portal serves the
	 * feature at all, and whether this person has anything to bring back. The second one draws the entry
	 * point of the return - somebody who has silenced no type of task has nothing to return and is shown
	 * no way to.
	 *
	 * The flag is asked first so that a portal the feature is off on pays no read for it. Neither answer
	 * stands for the gate of the server: every action of the feature asks the flag itself.
	 */
	private function fillSuggestionVisibility(): void
	{
		$isFeatureEnabled = SimilarTasksSuggestionFeature::isEnabled();

		$this->arResult['viewData']['isSuggestionFeatureEnabled'] = $isFeatureEnabled;
		$this->arResult['viewData']['hasDisabledSuggestionTypes'] =
			$isFeatureEnabled
			&& (new SuggestionPreferenceService())->hasDisabledTypes($this->getCurrentUserId())
		;
	}

	private function fillCounters(): void
	{
		// the surface of a group counts the group it shows; that count is known from the rows themselves
		// and is filled in once they are read (`fillGridData`)
		if ($this->isGroupSurface())
		{
			return;
		}

		$userId = $this->getCurrentUserId();
		$userCounters = new \Bitrix\Bizproc\Workflow\WorkflowUserCounters($userId);
		$userCounters->sync();

		$this->arResult['counters'] = [
			'task' => $userCounters->getTask(),
			'comment' => $userCounters->getComment(),
		];
	}

	private function getGridColumns(): array
	{
		return [
			[
				'id' => 'ID',
				'name' => 'ID',
				'default' => false,
				'sort' => '',
			],
			[
				'id' => 'DOCUMENT_NAME',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_DOCUMENT_NAME'),
				'default' => false,
				'sort' => '',
			],
			[
				'id' => 'TASK_DESCRIPTION',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_DESCRIPTION'),
				'default' => false,
				'sort' => '',
			],
			[
				'id' => 'PROCESS',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_PROCESS_DESC'),
				'default' => true,
				'sort' => '',
			],
			[
				'id' => 'MODIFIED',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_MODIFIED_2_MSGVER_1'),
				'default' => true,
				'sort' => 'MODIFIED',
				'width' => 192,
				//'align' => 'center',
				'first_order' => 'desc',
				'color' => \Bitrix\Main\Grid\Column\Color::BLUE,
			],
			[
				'id' => 'TASK_PROGRESS',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_TASK_FACES'),
				'default' => true,
				'sort' => '',
				'width' => 330,
				'resizeable' => false,
			],
			[
				'id' => 'TASK',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_RESULT'),
				'default' => true,
				'sort' => '',
				'width' => 200,
				'resizeable' => false,
				'prevent_default' => false,
			],
			[
				'id' => 'SUMMARY',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_SUMMARY'),
				'default' => true,
				'sort' => '',
				'width' => 100,
				'resizeable' => false,
			],
			[
				'id' => 'WORKFLOW_TEMPLATE_NAME',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_WORKFLOW_TEMPLATE_NAME'),
				'default' => false,
				'sort' => '',
			],
			[
				'id' => 'WORKFLOW_STATE',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_WORKFLOW_STATE'),
				'default' => false,
				'sort' => '',
			],
			[
				'id' => 'WORKFLOW_STARTED',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_WORKFLOW_STARTED'),
				'default' => false,
				'sort' => 'WORKFLOW_STARTED',
			],
			[
				'id' => 'WORKFLOW_STARTED_BY',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_WORKFLOW_STARTED_BY'),
				'default' => false,
				'sort' => '',
			],
			[
				'id' => 'OVERDUE_DATE',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_GRID_COLUMN_OVERDUE_DATE'),
				'default' => false,
				'sort' => '',
			],
		];
	}

	/**
	 * The navigation of the list as it is drawn. The surface of a group shows the whole group on one page:
	 * the page size of the grid belongs to the person and is shared with the section of the portal, so a
	 * group larger than it would be marked and answered by that page alone - and a group action would then
	 * reach a part of what the person applied it to. The group is already no larger than
	 * `getMaxGroupSize()`.
	 *
	 * The page of a group is wider than the one the person keeps, so it is given to the drawing of the
	 * list and to nothing else: what answers a push asks for the rows it was named, not for a page.
	 */
	private function getListPageNavigation(): \Bitrix\Main\UI\PageNavigation
	{
		$pageNavigation = $this->getPageNavigation();

		if ($this->isGroupSurface())
		{
			$pageNavigation->setPageSize(max(count($this->filterWorkflowIds), 1));
		}

		return $pageNavigation;
	}

	private function getPageNavigation(): \Bitrix\Main\UI\PageNavigation
	{
		$navParams = $this->gridOptions->GetNavParams();

		$pageNavigation = new \Bitrix\Main\UI\PageNavigation(static::NAVIGATION_ID);
		$pageNavigation->setPageSize($navParams['nPageSize'])->initFromUri();

		$currentPage = $this->request->getQuery(static::NAVIGATION_ID);
		if (is_numeric($currentPage))
		{
			$pageNavigation->setCurrentPage((int)$currentPage);
		}

		return $pageNavigation;
	}

	private function getPageSizes(): array
	{
		return [
			['NAME' => '5', 'VALUE' => '5'],
			['NAME' => '10', 'VALUE' => '10'],
			['NAME' => '20', 'VALUE' => '20'],
			['NAME' => '50', 'VALUE' => '50'],
			['NAME' => '100', 'VALUE' => '100'],
		];
	}

	private function fillGridData(): void
	{
		/** @var \Bitrix\Main\UI\PageNavigation $pageNav */
		$pageNav = $this->arResult['pageNavigation'];

		$workflowsResponse = $this->fetchWorkflows($pageNav->getLimit() + 1, $pageNav->getOffset());

		$workflowViews = [];
		if ($workflowsResponse->isSuccess())
		{
			$workflowViews = $this->getWorkflowsViewData($workflowsResponse, $this->rowTaskIds);
			$pageNav->setRecordCount($pageNav->getOffset() + $workflowsResponse->getTotalCount());
		}
		else
		{
			$this->addErrors($workflowsResponse->getErrors());
		}

		$this->arResult['viewData']['preselectAll'] = $this->preselectAll;
		// the surface of a group answers the pass that opened it instead of walking the group itself
		$this->arResult['viewData']['returnsSelection'] = $this->isGroupSurface();
		$this->arResult['viewData']['userId'] = $this->getCurrentUserId();
		$this->arResult['viewData']['targetUserId'] = $this->getTargetUserId();
		$this->arResult['viewData']['workflows'] = $workflowViews;
		$this->arResult['viewData']['approvalRulesEnabled'] = $this->isApprovalRulesEditorAvailable();

		if ($this->isGroupSurface())
		{
			$this->arResult['counters'] = static::countRowCounters($workflowViews);
		}
	}

	/**
	 * The counters of the rows shown: how many processes of them wait for the person to do something, and
	 * how many comments they carry unread. A surface of a group counts itself this way - what waits for
	 * the person elsewhere is not what such a list is about.
	 *
	 * @param array $workflowViews Rows as the grid gets them (`WorkflowUserGridView`).
	 */
	private static function countRowCounters(array $workflowViews): array
	{
		$taskCount = 0;
		$commentCount = 0;

		foreach ($workflowViews as $view)
		{
			$taskCount += ((int)($view['taskCnt'] ?? 0) > 0) ? 1 : 0;
			$commentCount += (int)($view['commentCnt'] ?? 0);
		}

		return ['task' => $taskCount, 'comment' => $commentCount];
	}

	private function setSortingToRequest(WorkflowStateToGet $workflowsRequest): void
	{
		$defaultSorting = ['MODIFIED' => 'DESC'];

		$sortingPayload = $this->gridOptions->getSorting(['sort' => $defaultSorting]);

		$workflowsRequest->setOrder($sortingPayload['sort'] ?? $defaultSorting);
	}

	private function fetchWorkflows(int $limit, int $offset): GetListResponse
	{
		$workflowStateService = new WorkflowStateService();

		$workflowsRequest = (new WorkflowStateToGet())
			->setAdditionalSelectFields(static::WORKFLOW_FIELDS_TO_LOAD)
			->setLimit($limit)
			->setOffset($offset)
		;

		$this->setFilterToRequest($workflowsRequest);

		$this->setSortingToRequest($workflowsRequest);

		return $workflowStateService->getList($workflowsRequest);
	}

	private function setFilterToRequest(WorkflowStateToGet $workflowsRequest): void
	{
		$workflowsRequest->setFilterUserId($this->getTargetUserId());

		// a list opened for a group shows that group whole, and the filter of the section is not applied
		// to it: this surface draws no filter panel, so a filter left on there could neither be seen nor
		// taken off, and the group would be decided on in part
		if ($this->isGroupSurface())
		{
			$workflowsRequest->setFilterWorkflowIds($this->filterWorkflowIds);

			return;
		}

		$userFilter = $this->filterOptions->getFilter($this->getFilterFields());
		if (empty($userFilter) && $this->filterOptions->getCurrentFilterId() === 'default_filter')
		{
			$userFilter['SYSTEM_PRESET'] = WorkflowStateFilter::PRESET_DEFAULT;
		}

		if (isset($userFilter['SYSTEM_PRESET']))
		{
			$workflowsRequest->setFilterPresetId($userFilter['SYSTEM_PRESET']);
		}

		$additionalFilter = [];
		foreach ($this->getFilterMap() as $userKey => $filterKey)
		{
			if (isset($userFilter[$userKey]))
			{
				$additionalFilter[$filterKey] = $userFilter[$userKey];
			}
		}

		if ($additionalFilter)
		{
			$workflowsRequest->setFilter($additionalFilter);
		}

		if (isset($userFilter['FIND']) && is_string($userFilter['FIND']))
		{
			$workflowsRequest->setFilterSearchQuery($userFilter['FIND']);
		}
	}

	private function getFilterMap(): array
	{
		return [
			'MODIFIED_from' => '>=MODIFIED',
			'MODIFIED_to' => '<=MODIFIED',
			'STARTED_from' => '>=FILTER.STARTED',
			'STARTED_to' => '<=FILTER.STARTED',
			'MODULE_ID' => '=FILTER.MODULE_ID',
			'WORKFLOW_TEMPLATE_ID' => '=FILTER.TEMPLATE_ID',
		];
	}

	/**
	 * @param int[] $rowTaskIds The tasks the rows stand for; a row naming none of them is left as it was.
	 */
	private function getWorkflowsViewData(GetListResponse $workflows, array $rowTaskIds = []): array
	{
		$workflowViews = [];
		$userId = $this->getTargetUserId();

		$allColumns = array_column($this->getGridColumns(), 'id');
		$defaultColumns = array_column(
			array_filter($this->getGridColumns(), static fn($column) => $column['default']),
			'id'
		);
		$usedColumns = $this->gridOptions->getUsedColumns($defaultColumns);

		$workflowStates = $workflows->getWorkflowStatesCollection();

		// the badges of the page are counted whole and before the first row asks for one: a row counting
		// by itself asks the base about the discussion of its process, and the page would pay that per row.
		// the badge stands in the column of the date of change, so a page drawn without that column reads
		// nothing of what would be counted here
		if (in_array('MODIFIED', $usedColumns, true))
		{
			(new WorkflowCommentService())->primeUnreadCounters($workflowStates->getIdList(), $userId);
		}

		$rowViews = [];
		foreach ($workflowStates as $workflowState)
		{
			$workflowId = $workflowState->getId();

			$rowViews[$workflowId] = (new WorkflowUserGridView($workflowState, $userId))
				->setUsedColumns(array_intersect($usedColumns, $allColumns))
				->setModified($workflows->getUserModified($workflowId))
				->putRunningTaskFirst($rowTaskIds)
			;
		}

		$this->fillAutoRun($rowViews, $workflowStates);

		foreach ($rowViews as $workflowView)
		{
			$workflowViews[] = $workflowView->toArray();
		}

		return $workflowViews;
	}

	/**
	 * Hands each row the state of the review of its approval tasks by the automation: the mark while a task
	 * is queued for a chain that has a rule for the type of the process, the outcome once the automation left
	 * the task to the person. The page pays for it once: the statuses of all its waiting approval tasks are
	 * read by one query, and the coverage of the types - the templates of the page and the chain - only when
	 * a task of the page is queued, and only for the processes holding one.
	 *
	 * @param array<string, WorkflowUserGridView> $rowViews by the id of the process
	 * @param iterable<\Bitrix\Bizproc\Workflow\WorkflowState> $workflowStates
	 */
	private function fillAutoRun(array $rowViews, iterable $workflowStates): void
	{
		if (!$rowViews || !$this->isAutoApprovalAvailable())
		{
			return;
		}

		$taskIds = [];
		foreach ($rowViews as $workflowView)
		{
			array_push($taskIds, ...$workflowView->getWaitingApprovalTaskIds());
		}

		if (!$taskIds)
		{
			return;
		}

		$statuses = $this->getRunStatusProvider()->getForUser($this->getTargetUserId(), $taskIds);
		if (!$statuses)
		{
			return;
		}

		$queuedStates = [];
		foreach ($workflowStates as $workflowState)
		{
			$workflowView = $rowViews[$workflowState->getId()] ?? null;
			foreach ($workflowView?->getWaitingApprovalTaskIds() ?? [] as $taskId)
			{
				if (($statuses[$taskId] ?? null) === RunStatus::Queued)
				{
					$queuedStates[] = $workflowState;

					break;
				}
			}
		}

		$coveredWorkflows = $queuedStates ? $this->readAutoApprovedWorkflows($queuedStates) : [];

		foreach ($rowViews as $workflowId => $workflowView)
		{
			$workflowView->setAutoRun($statuses, isset($coveredWorkflows[$workflowId]));
		}
	}

	private function getRunStatusProvider(): RunStatusProvider
	{
		return $this->runStatusProvider ??= new RunStatusProvider();
	}

	/**
	 * Whether the rows of this page may carry the mark of automatic approval or the outcome of the review. A
	 * task is queued for the automation only when the chain of the person has a rule set, so the chain is not
	 * read here: the statuses of the page answer that. Counted once for a shown list.
	 *
	 * A list opened for somebody else never carries either: the tasks shown there are decided by the
	 * rules of that person, and the reader of the list is not asked about them.
	 */
	private function isAutoApprovalAvailable(): bool
	{
		return $this->isAutoApprovalAvailable ??= $this->readAutoApprovalAvailability();
	}

	private function readAutoApprovalAvailability(): bool
	{
		return $this->getTargetUserId() === $this->getCurrentUserId()
			&& (new AvailabilityService())->isEnabledForPortal()
		;
	}

	/**
	 * The processes of the page whose type of document the chain of the employee has a rule for: a set
	 * of rules of another type alone takes no task of them, and the mark must not promise otherwise. The
	 * type is the one of the template of the process, read for the whole page by one query, and the
	 * chain is read once and answers each type once {@see RuleChainCoverage}.
	 *
	 * @param iterable<\Bitrix\Bizproc\Workflow\WorkflowState> $workflowStates
	 * @return array<string, true> by the id of the process
	 */
	private function readAutoApprovedWorkflows(iterable $workflowStates): array
	{
		$templateIds = [];
		foreach ($workflowStates as $workflowState)
		{
			$templateId = (int)$workflowState->getWorkflowTemplateId();
			if ($templateId > 0)
			{
				$templateIds[$templateId] = $templateId;
			}
		}

		if (!$templateIds)
		{
			return [];
		}

		$documentTypes = [];
		$rows = WorkflowTemplateTable::getList([
			'select' => ['ID', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'],
			'filter' => ['@ID' => array_values($templateIds)],
		]);
		while ($row = $rows->fetch())
		{
			$documentTypes[(int)$row['ID']] = new DocumentComplexType(
				(string)$row['MODULE_ID'],
				(string)$row['ENTITY'],
				(string)$row['DOCUMENT_TYPE'],
			);
		}

		$coverage = new RuleChainCoverage($this->getRuleChainProvider()->getChain($this->getTargetUserId()));

		$covered = [];
		foreach ($workflowStates as $workflowState)
		{
			$documentType = $documentTypes[(int)$workflowState->getWorkflowTemplateId()] ?? null;
			if ($documentType !== null && $coverage->covers($documentType))
			{
				$covered[$workflowState->getId()] = true;
			}
		}

		return $covered;
	}

	private function getRuleChainProvider(): RuleChainProvider
	{
		return $this->ruleChain ??= new RuleChainProvider();
	}

	/**
	 * Whether this list offers the way into the editor of the rules of automatic approval. The question
	 * is the feature itself and not the applicability of the mark: an employee with no rules yet has no
	 * applicable set, and it is exactly that person who needs the editor first. The personal switch is
	 * not asked about either - an employee who turned the automation off would otherwise have no way of
	 * turning it back on.
	 *
	 * A list opened for somebody else offers nothing: it settles the rules of that person, and the
	 * reader of the list is not asked about them.
	 */
	private function isApprovalRulesEditorAvailable(): bool
	{
		return (new AvailabilityService())->isEnabledForPortal()
			&& $this->getTargetUserId() === $this->getCurrentUserId()
		;
	}

	/**
	 * The document types the editor offers to write rules for: the types of the templates of the portal,
	 * the only place an approval task ever comes from. A type is signed here - the editor sends it back
	 * to the server, and the server accepts no unsigned one.
	 *
	 * The types of the whole portal are read, so every one of them is asked about the employee: the list
	 * is the names of the entities of other modules, and the signature it hands out opens the fields of
	 * the type to whoever holds it. A type the employee may not be shown is left out here and refused
	 * again where the signature comes back {@see \Bitrix\Bizproc\Controller\ApprovalRules}.
	 *
	 * A type whose module names it in no way is left out too: the employee picks by the name, and a
	 * nameless line of a list is nothing to pick.
	 *
	 * The ceiling of the list counts the types that were offered and not the rows that were read: types
	 * the employee may not be shown must not push out the ones they may. The rows come in a fixed order,
	 * so a portal over the ceiling offers the same types every time.
	 *
	 * @return array<int, array{id: string, name: string}>
	 */
	private function readApprovalDocumentTypes(): array
	{
		$rows = WorkflowTemplateTable::getList([
			'select' => ['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'],
			'filter' => ['=ACTIVE' => 'Y'],
			'group' => ['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'],
			'order' => ['MODULE_ID' => 'ASC', 'ENTITY' => 'ASC', 'DOCUMENT_TYPE' => 'ASC'],
		])->fetchAll();

		$documentService = \CBPRuntime::getRuntime(true)->getDocumentService();
		$access = new RuleSetAccessService($this->getCurrentUserId());

		$types = [];
		foreach ($rows as $row)
		{
			$documentType = [(string)$row['MODULE_ID'], (string)$row['ENTITY'], (string)$row['DOCUMENT_TYPE']];
			if (!$access->canOperateDocumentType($documentType))
			{
				continue;
			}

			$name = trim((string)$documentService->getDocumentTypeCaption($documentType));
			if ($name === '')
			{
				continue;
			}

			$types[] = [
				'id' => \CBPDocument::signDocumentType($documentType),
				'name' => $name,
			];

			if (count($types) >= static::MAX_APPROVAL_DOCUMENT_TYPES)
			{
				break;
			}
		}

		usort($types, static fn(array $one, array $other): int => $one['name'] <=> $other['name']);

		return $types;
	}

	private function fillGridActions(): void
	{
		$snippet = new \Bitrix\Main\Grid\Panel\Snippet();

		$delegateToContainerId = 'action-user-control-container';
		$this->arResult['viewData']['actionPanelUserWrapperId'] = $delegateToContainerId;

		$isOwnTasksList = $this->getTargetUserId() === $this->getCurrentUserId();

		// the own list performs with one action: the pass does all the status "ok" did and more, so the two
		// would read as the same item. It leads the list, and the browser fits the items to the checked rows
		$actions = [];
		if ($isOwnTasksList)
		{
			$actions[static::ACTION_PERFORM_GROUP] = Loc::getMessage('BIZPROC_USER_PROCESSES_ACTION_SET_STATUS_OK');
		}

		$actions['set_status_' . CBPTaskUserStatus::Yes] =
			Loc::getMessage('BIZPROC_USER_PROCESSES_ACTION_SET_STATUS_YES')
		;
		$actions['set_status_' . CBPTaskUserStatus::No] =
			Loc::getMessage('BIZPROC_USER_PROCESSES_ACTION_SET_STATUS_NO')
		;
		if (!$isOwnTasksList)
		{
			$actions['set_status_' . CBPTaskUserStatus::Ok] =
				Loc::getMessage('BIZPROC_USER_PROCESSES_ACTION_SET_STATUS_OK')
			;
		}

		if (\Bitrix\Main\Loader::includeModule('intranet'))
		{
			$actions['delegate_to'] = Loc::getMessage('BIZPROC_USER_PROCESSES_ACTION_DELEGATE');
		}

		// the panel of the grid selects the first item of the dropdown and knows no other way to be told
		// what is chosen - so the action the list was opened with leads the list. The list of a group is
		// one step of that action: another one, performed here, would happen past the pass waiting for it
		if ($this->groupAction !== '' && isset($actions[$this->groupAction]))
		{
			$chosenAction = [$this->groupAction => $actions[$this->groupAction]];
			$actions = $this->isGroupSurface() ? $chosenAction : $chosenAction + $actions;
		}

		$setStatusButtonItems = [];
		foreach ($actions as $actionName => $actionTitle)
		{
			$setStatusButtonItems[] = [
				'NAME' => $actionTitle,
				'VALUE' => $actionName,
				'ONCHANGE' => [
					[
						'ACTION' => \Bitrix\Main\Grid\Panel\Actions::CALLBACK,
						'DATA' => [
							[
								'JS' => 'BX.Bizproc.Component.UserProcesses.Instance.onActionPanelChanged()',
							],
						],
					],
				],
			];
		}

		$panelItems = [
			[
				'TYPE' => \Bitrix\Main\Grid\Panel\Types::DROPDOWN,
				'NAME' => static::GRID_ID . '_action_button',
				'MULTIPLE' => 'N',
				'ITEMS' => $setStatusButtonItems,
			],
			[
				'TYPE' => \Bitrix\Main\Grid\Panel\Types::CUSTOM,
				'NAME' => static::GRID_ID . '_delegate_to',
				'VALUE' => "<div id = \"{$delegateToContainerId}\"></div>",
			],
		];

		$applyButton = $snippet->getApplyButton([
			'ONCHANGE' => [
				[
					'ACTION' => \Bitrix\Main\Grid\Panel\Actions::CALLBACK,
					'DATA' => [
						[
							'JS' => 'BX.Bizproc.Component.UserProcesses.Instance.applyActionPanelValues()',
						],
					],
				],
			],
		]);

		// the list of a group acts on the marked rows of the group, and the button says so
		if ($this->isGroupSurface())
		{
			$applyButton['TEXT'] = Loc::getMessage('BIZPROC_USER_PROCESSES_ACTION_APPLY_SELECTED');
		}

		$panelItems[] = $applyButton;

		$this->arResult['gridActions'] = [
			'GROUPS' => [
				[
					'ITEMS' => $panelItems,
				],
			],
		];
	}

	private function getTargetUserId(): int
	{
		return $this->targetUserId
			?? (int)($this->filterOptions->getFilter()['TARGET_USER']
			?? $this->getCurrentUserId())
		;
	}

	private function getCurrentUserId(): int
	{
		return \Bitrix\Main\Engine\CurrentUser::get()->getId();
	}

	private function addToolbar(): void
	{
		if ($this->isGroupSurface())
		{
			return;
		}

		$this->syncFilterPresets();

		$filterParams = [
			'FILTER_ID' => static::FILTER_ID,
			'GRID_ID' => static::GRID_ID,
			'FILTER' => $this->getFilterFields(),
			'FILTER_PRESETS' => $this->getFilterPresets(),
			'ENABLE_LABEL' => true,
			'RESET_TO_DEFAULT_MODE' => true,
			'THEME' => \Bitrix\Main\UI\Filter\Theme::MUTED,
		];

		\Bitrix\UI\Toolbar\Facade\Toolbar::addFilter($filterParams);
		\Bitrix\UI\Toolbar\Facade\Toolbar::addFavoriteStar();

		$this->addConsultationButton();
		$this->addApprovalRulesButton();

		$listInfo = $this->getListInfo();
		if (is_array($listInfo))
		{
			$addButton = new \Bitrix\UI\Buttons\AddButton([
				'color' => \Bitrix\UI\Buttons\Color::SUCCESS,
				'text' => Loc::getMessage('BIZPROC_USER_PROCESSES_BUTTON_START_WORKFLOW'),
				'dataset' => [
					'toolbar-collapsed-icon' => \Bitrix\UI\Buttons\Icon::ADD,
				],
				'click' => new \Bitrix\UI\Buttons\JsCode(
					'BX.Bizproc.Component.UserProcesses.Instance.clickStartWorkflowButton();'
				),
			]);

			$this->arResult['viewData']['startWorkflowButtonId'] = static::GRID_ID . '-filter-start-workflow-button';
			$this->arResult['viewData']['listParams'] = $listInfo;
			$addButton->addAttribute('id', $this->arResult['viewData']['startWorkflowButtonId']);

			\Bitrix\UI\Toolbar\Facade\Toolbar::addButton(
				$addButton,
				\Bitrix\UI\Toolbar\ButtonLocation::AFTER_TITLE,
			);
		}
	}

	/**
	 * The button of the partner consultation form. It is added before the rules of automatic approval, so it
	 * stands to the left of them. Shown only while the rollout flag is on.
	 */
	private function addConsultationButton(): void
	{
		if (!ConsultationFormFeature::isEnabled())
		{
			return;
		}

		$serviceLocator = ServiceLocator::getInstance();
		$config = $serviceLocator
			->get(ConsultationFormConfigProvider::class)
			->getConfig(ConsultationSource::UserProcesses)
		;

		\Bitrix\UI\Toolbar\Facade\Toolbar::addButton(
			$serviceLocator->get(ConsultationButtonFactory::class)->create($config),
			\Bitrix\UI\Toolbar\ButtonLocation::RIGHT,
		);
	}

	/**
	 * The way into the editor of the rules of automatic approval. The toolbar draws it with the page:
	 * the container of the right-hand buttons belongs to the toolbar and is rendered only for a page
	 * that declared one, so a button put there by the list afterwards would have nowhere to stand.
	 */
	private function addApprovalRulesButton(): void
	{
		if (!$this->isApprovalRulesEditorAvailable())
		{
			return;
		}

		$button = new \Bitrix\UI\Buttons\Button([
			'text' => Loc::getMessage('BIZPROC_USER_PROCESSES_BUTTON_APPROVAL_RULES'),
			'color' => \Bitrix\UI\Buttons\Color::LIGHT_BORDER,
			'icon' => \Bitrix\UI\Buttons\Icon::SETTING,
			'dataset' => [
				'testid' => 'bizproc-user-processes-approval-rules',
			],
			'click' => new \Bitrix\UI\Buttons\JsCode(
				'BX.Bizproc.Component.UserProcesses.Instance.openApprovalRules();'
			),
		]);

		\Bitrix\UI\Toolbar\Facade\Toolbar::addButton(
			$button,
			\Bitrix\UI\Toolbar\ButtonLocation::RIGHT,
		);
	}

	private function getListInfo(): ?array
	{
		if (!\Bitrix\Main\Loader::includeModule('lists'))
		{
			return null;
		}

		$iBlockTypeId = ProcessService::getIBlockTypeId();
		$factory = ServiceFactory::getServiceByIBlockTypeId($iBlockTypeId, $this->getCurrentUserId());

		if (!$factory)
		{
			return null;
		}

		$listInfo = [];

		$requestIBlockId = (int)$this->request->get('iBlockId');

		if ($requestIBlockId > 0 )
		{
			$filter = new \Bitrix\Lists\Api\Data\IBlockService\IBlockListFilter();
			$filter->setField('ID', $requestIBlockId, '=');

			$response = $factory->getAddElementCatalog($filter);
			if (!$response->isSuccess())
			{
				return $listInfo;
			}

			[$process] = $response->getCatalog();
			if ($process)
			{
				$iBlockId = (int)$process['ID'];
				$listInfo = [
					'name' => $process['NAME'],
					'iBlockTypeId' => $iBlockTypeId,
					'iBlockId' => $iBlockId,
				];
			}
		}

		return $listInfo;
	}

	private function getFilterFields(): array
	{
		$systemPresets = \Bitrix\Bizproc\Api\Data\WorkflowStateService\WorkflowStateFilter::getPresetList();

		return [
			[
				'id' => 'SYSTEM_PRESET',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_FILTER_FIELD_STATUS'),
				'type' => 'list',
				'items' => array_combine(
					array_column($systemPresets, 'id'),
					array_column($systemPresets, 'name')
				),
				'default' => true,
			],
			[
				'id' => 'TARGET_USER',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_FILTER_FIELD_TARGET_USER'),
				'type' => 'entity_selector',
				'default' => true,
				'params' => [
					'multiple' => 'N',
					'dialogOptions' => [
						'context' => 'filter',
						'entities' => EmployeeSelectorEntities::get(),
					],
				],
			],
			[
				'id' => 'MODIFIED',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_FILTER_FIELD_MODIFIED'),
				'type' => 'date',
			],
			[
				'id' => 'STARTED',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_FILTER_FIELD_STARTED'),
				'type' => 'date',
			],
			[
				'id' => 'MODULE_ID',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_FILTER_FIELD_MODULE_ID'),
				'type' => 'list',
				'items' => [
					'lists' => Loc::getMessage('BIZPROC_USER_PROCESSES_MODULE_ID_LISTS'),
					'crm' => Loc::getMessage('BIZPROC_USER_PROCESSES_MODULE_ID_CRM'),
					'disk' => Loc::getMessage('BIZPROC_USER_PROCESSES_MODULE_ID_DISK'),
					'rpa' => Loc::getMessage('BIZPROC_USER_PROCESSES_MODULE_ID_RPA'),
				],
			],
			[
				'id' => 'WORKFLOW_TEMPLATE_ID',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_FILTER_FIELD_TEMPLATE_ID'),
				'type' => 'entity_selector',
				'params' => [
					'multiple' => 'N',
					'dialogOptions' => [
						'context' => 'bp-filter',
						'entities' => [
							['id' => 'bizproc-template'],
						],
						'multiple' => 'N',
						'dropdownMode' => true,
						'hideOnSelect' => true,
						'hideOnDeselect' => false,
						'clearSearchOnSelect' => true,
						'showAvatars' => false,
						'compactView' => true,
					],
				],
			],
		];
	}

	private function syncFilterPresets(): void
	{
		$userId = $this->getCurrentUserId();
		if ($userId <= 0)
		{
			return;
		}

		$presets = $this->getFilterPresets();
		$presetHash = md5(serialize($presets));

		$options = \CUserOptions::GetOption(static::FILTER_OPTIONS_CATEGORY, static::FILTER_ID, [], $userId);
		if (!is_array($options))
		{
			$options = [];
		}

		if (($options[static::PRESET_HASH_OPTION] ?? null) === $presetHash)
		{
			return;
		}

		$options[static::PRESET_HASH_OPTION] = $presetHash;
		$options['update_default_presets'] = true;
		\CUserOptions::SetOption(static::FILTER_OPTIONS_CATEGORY, static::FILTER_ID, $options, false, $userId);

		(new \Bitrix\Main\UI\Filter\Options(static::FILTER_ID, $presets))->save();

		$this->filterOptions = new \Bitrix\Main\UI\Filter\Options(static::FILTER_ID);
	}

	private function getFilterPresets(): array
	{
		$systemPresets = WorkflowStateFilter::getPresetList();
		$userPresets = [];

		foreach ($systemPresets as $preset)
		{
			$userPresets[$preset['id']] = [
				'name' => $preset['name'],
				'fields' => [
					'SYSTEM_PRESET' => $preset['id'],
				],
				'default' => $preset['default'] ?? false,
			];
		}

		return $userPresets;
	}
}
