<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\AI\Container as AiContainer;
use Bitrix\AI\Services\CopilotAccessCheckerService;
use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateService\GridTemplateRequest;
use Bitrix\Bizproc\Api\Response\WorkflowTemplateService\GridTemplateResponse;
use Bitrix\Bizproc\Api\Service\WorkflowTemplateService;
use Bitrix\Bizproc\Internal\Grid\WorkflowTemplates\Filter\WorkflowTemplateListFilter;
use Bitrix\Bizproc\Internal\Grid\WorkflowTemplates\WorkflowTemplateGridHelper;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\TemplateDeleteService;
use Bitrix\Bizproc\Internal\Service\AutomationStat\ActivityColumnAutoAdder;
use Bitrix\Bizproc\Internal\Service\AutomationStat\AutomationHealthReader;
use Bitrix\Bizproc\Internal\Service\AutomationStat\ForgottenWorkflowPageReader;
use Bitrix\Bizproc\Internal\Service\AutomationStat\GridColumnsAutoAdder;
use Bitrix\Bizproc\Internal\Service\AutomationStat\HealthScope;
use Bitrix\Bizproc\Internal\Service\AutomationStat\RunningWorkflowPageReader;
use Bitrix\Bizproc\Internal\Service\StartPoint\StartPointCatalog;
use Bitrix\Bizproc\Public\Feature\Template\AutomationHealthFlag;
use Bitrix\Bizproc\Public\Feature\Template\TemplateStartPointsFlag;
use Bitrix\Bizproc\Public\Service\AiAgent\RegionAvailabilityServiceInterface;
use Bitrix\Bizproc\Public\Service\Analytics\EditorLink;
use Bitrix\Bizproc\Public\Service\Analytics\EntryPoint;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\ForgottenBulkActionService;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Errorable;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Grid;
use Bitrix\Main\Grid\Panel\Actions;
use Bitrix\Main\Grid\Panel\Snippet;
use Bitrix\Main\Grid\Panel\Types;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\SystemException;
use Bitrix\Main\UI\Filter;
use Bitrix\Main\UI\Filter\Theme;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\UI\Buttons\AddButton;
use Bitrix\UI\Buttons\Color;
use Bitrix\UI\Buttons\Icon;
use Bitrix\UI\Buttons\LinkTarget;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;

class BizprocTemplateProcesses extends CBitrixComponent implements Controllerable, Errorable
{
	protected const GRID_ID = 'bizproc_template_processes';
	protected const NAVIGATION_ID = 'page';
	private const ACTIVITY_COLUMN_ID = 'ACTIVITY';
	private const STATE_COLUMN_ID = 'STATE';
	private const FORGOTTEN_COLUMN_ID = 'FORGOTTEN';
	private const START_POINTS_COLUMN_ID = 'START_POINTS';
	private const START_POINTS_COLUMN_AFTER_ID = 'STATUS';
	private const START_POINTS_COLUMN_MARK_OPTION = 'template_processes_start_points_column_added';

	/** The page writes the option once the greeting reached the screen, {@see welcome-popup.js}. */
	private const WELCOME_OPTION_CATEGORY = 'bizproc';
	private const WELCOME_OPTION_NAME = 'template_processes_welcome';
	private const WELCOME_OPTION_VALUE_NAME = 'shown';

	/** The marker the ajax reload of the grid puts into the url of its request; BX_AJAX_PARAM_ID of the kernel. */
	private const AJAX_RELOAD_PARAM = 'bxajaxid';

	protected ?Filter\Options $filterOptions = null;
	protected Grid\Options $gridOptions;
	private ErrorCollection $errorCollection;
	private ?WorkflowTemplateListFilter $listFilter = null;
	private ?StartPointCatalog $startPointCatalog = null;

	public function __construct($component = null)
	{
		parent::__construct($component);

		$this->errorCollection = new ErrorCollection();
		$this->gridOptions = new Grid\Options(self::GRID_ID);
	}

	/**
	 * Classes of the module are created on demand and never in the constructor: on the ajax route the
	 * component is built before any module is included, so the namespace of bizproc is not registered yet.
	 */
	private function getListFilter(): WorkflowTemplateListFilter
	{
		return $this->listFilter ??= new WorkflowTemplateListFilter($this->isStartPointEnabled());
	}

	/**
	 * One catalogue of the start points per hit, of the user the list is read for: the values of the field and
	 * the condition of the selected ones share its single reading of the catalogue and of the rights.
	 */
	private function getStartPointCatalog(): StartPointCatalog
	{
		return $this->startPointCatalog ??= new StartPointCatalog($this->getCurrentUserId());
	}

	/**
	 * Off, the flag closes the column, the field and the selection on the server: a value of the start points
	 * from a saved preset, the request or an ajax reload is never read.
	 */
	private function isStartPointEnabled(): bool
	{
		return Feature::isEnabled(TemplateStartPointsFlag::class);
	}

	/**
	 * Not a constant of the component: constant expressions of a class are evaluated when the class is
	 * initialised, that is on `new`, and on the ajax route the component is built before checkModules().
	 */
	private function getFilterId(): string
	{
		return WorkflowTemplateListFilter::FILTER_ID;
	}

	/**
	 * The settings are built with the list of presets: without it the default preset does not become the
	 * current one and the page opens on the whole list.
	 */
	private function getFilterOptions(): Filter\Options
	{
		return $this->filterOptions ??= new Filter\Options($this->getFilterId(), $this->getFilterPresets());
	}

	/**
	 * The start of a bulk action changes processes, so it is taken by POST only; the authentication and the guard
	 * against a forged request stay the default ones, as the prefilter is added to them and replaces none.
	 */
	public function configureActions(): array
	{
		return [
			'startForgottenBulkAction' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				],
			],
		];
	}

	public function checkPermission(): bool
	{
		$this->checkModules();

		return !$this->hasErrors();
	}

	public function deleteTemplateAction(int $id): void
	{
		if (!$this->checkPermission())
		{
			return;
		}

		$this->deleteTemplates([$id]);
	}

	public function deleteBulkTemplateAction(array $ids): void
	{
		if (!$this->checkPermission())
		{
			return;
		}

		$this->deleteTemplates($ids);
	}

	/**
	 * The data of the column of the activity for the templates of the page the client has drawn.
	 *
	 * The rollout flag and the access to the page are checked here: checkPermission() of the component
	 * answers for the included modules alone, and the action is reachable on a route of its own. The list is
	 * narrowed by the area of the metrics, so a template the user may not edit is left out of the answer.
	 *
	 * @param array $templateIds The templates of the page; more distinct ones than the largest page are
	 * refused whole and not trimmed.
	 *
	 * @return array{items: list<array{templateId: int, running: int|null, started: int|null,
	 * forgotten: int|null, state: string}>}|null Null on a refusal - the errors of the component reach the
	 * client as the errors of the action. `forgotten` is null when its count failed, `state` is the value of
	 * TemplateHealthState.
	 */
	public function getTemplatesActivityAction(array $templateIds = []): ?array
	{
		$this->checkModules();
		$this->checkAutomationHealthFeature();
		$this->checkListAccess();

		if ($this->hasErrors())
		{
			return null;
		}

		$templateIds = $this->normalizeTemplateIds($templateIds);
		if (count($templateIds) > AutomationHealthReader::MAX_TEMPLATE_IDS)
		{
			$this->setError(new Error(Loc::getMessage(
				'BIZPROC_TEMPLATE_PROCESSES_ACTIVITY_TOO_MANY_TEMPLATES',
				['#COUNT#' => AutomationHealthReader::MAX_TEMPLATE_IDS],
			)));

			return null;
		}

		$metrics = $this->createHealthReader(new HealthScope($this->getCurrentUserId()))
			->readByTemplates($templateIds)
		;

		$items = [];
		foreach ($metrics as $templateId => $metric)
		{
			$items[] = [
				'templateId' => $templateId,
				'running' => $metric['running'],
				'started' => $metric['started'],
				'forgotten' => $metric['forgotten'],
				'state' => $metric['state']->value,
			];
		}

		return ['items' => $items];
	}

	/**
	 * A page of the forgotten instances of a template for the list the catalogue opens from the count of them.
	 *
	 * The rollout flag and the access to the page are checked here for the same reason as in
	 * getTemplatesActivityAction(); a template outside the area of the metrics of the user is refused whole.
	 *
	 * @return array{items: list<array{workflowId: string, startedBy: array{id: int, name: string}|null,
	 * executors: list<array{id: int, name: string}>, waitingTime: string, canManage: bool,
	 * task: array{id: int, userId: int}|null}>,
	 * hasNextPage: bool, page: int, bulk: array{allowed: bool, limit: int}}|null Null on a refusal. `bulk`
	 * tells the page whether to offer the selection and the bulk actions and how many processes one action takes.
	 * `task` is the task card a row opens instead of the card of the process, with the user to open it for.
	 */
	public function getTemplateForgottenWorkflowsAction(int $templateId = 0, int $page = 1): ?array
	{
		$this->checkModules();
		$this->checkAutomationHealthFeature();
		$this->checkListAccess();

		if ($this->hasErrors())
		{
			return null;
		}

		// a page past the last one the offset of the list can reach would overflow the offset
		if ($templateId < 1 || $page < 1 || $page > ForgottenWorkflowPageReader::getMaxPage())
		{
			$this->setError(new Error(
				Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_FORGOTTEN_BAD_REQUEST'),
				'BIZPROC_TEMPLATE_PROCESSES_FORGOTTEN_BAD_REQUEST',
			));

			return null;
		}

		$userId = $this->getCurrentUserId();
		$result = (new ForgottenWorkflowPageReader(new HealthScope($userId), $userId))->read($templateId, $page);
		if ($result === null)
		{
			$this->setError(new Error(
				Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_FORGOTTEN_ACCESS_DENIED'),
				'BIZPROC_TEMPLATE_PROCESSES_FORGOTTEN_ACCESS_DENIED',
			));

			return null;
		}

		return [
			'items' => $result['items'],
			'hasNextPage' => $result['hasNextPage'],
			'page' => $page,
			'bulk' => [
				'allowed' => $this->createBulkActionService($userId)->isAllowed(),
				'limit' => ForgottenBulkActionService::LIMIT,
			],
		];
	}

	/**
	 * A page of the running instances of a template for the list the catalogue opens from the count of them.
	 *
	 * The rollout flag and the access to the page are checked here for the same reason as in
	 * getTemplatesActivityAction(); a template outside the area of the metrics of the user is refused whole.
	 *
	 * @return array{items: list<array{workflowId: string, startedBy: array{id: int, name: string}|null,
	 * executors: list<array{id: int, name: string}>, startedTime: string, canManage: bool,
	 * task: array{id: int, userId: int}|null}>,
	 * hasNextPage: bool, page: int}|null Null on a refusal. The page may come empty: the processes counted a moment
	 * ago may have ended since. `task` is the task card a row opens instead of the card of the process, with the
	 * user to open it for.
	 */
	public function getTemplateRunningWorkflowsAction(int $templateId = 0, int $page = 1): ?array
	{
		$this->checkModules();
		$this->checkAutomationHealthFeature();
		$this->checkListAccess();

		if ($this->hasErrors())
		{
			return null;
		}

		// a page past the last one the offset of the list can reach would overflow the offset
		if ($templateId < 1 || $page < 1 || $page > RunningWorkflowPageReader::getMaxPage())
		{
			$this->setError(new Error(
				Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_RUNNING_BAD_REQUEST'),
				'BIZPROC_TEMPLATE_PROCESSES_RUNNING_BAD_REQUEST',
			));

			return null;
		}

		$userId = $this->getCurrentUserId();
		$result = (new RunningWorkflowPageReader(new HealthScope($userId), $userId))->read($templateId, $page);
		if ($result === null)
		{
			$this->setError(new Error(
				Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_RUNNING_ACCESS_DENIED'),
				'BIZPROC_TEMPLATE_PROCESSES_RUNNING_ACCESS_DENIED',
			));

			return null;
		}

		return [
			'items' => $result['items'],
			'hasNextPage' => $result['hasNextPage'],
			'page' => $page,
		];
	}

	/**
	 * Starts the stop of the selected forgotten processes of a template or the hand-over of their tasks to one
	 * employee. The processes are handled in the background; the answer carries the job to ask the outcome of.
	 *
	 * The rollout flag and the access to the page are checked here for the same reason as in
	 * getTemplatesActivityAction(); the rights of an administrator of the processes, the area of the template,
	 * the list, its limit and the employee are checked by the service.
	 *
	 * @param array $workflowIds IDs of the selected processes
	 * @param string $operation stop or delegate
	 * @param int $toUserId the employee the tasks go to, for delegate
	 *
	 * @return array{jobId: int}|null Null on a refusal.
	 */
	public function startForgottenBulkActionAction(
		int $templateId = 0,
		array $workflowIds = [],
		string $operation = '',
		int $toUserId = 0,
	): ?array
	{
		$this->checkModules();
		$this->checkAutomationHealthFeature();
		$this->checkListAccess();

		if ($this->hasErrors())
		{
			return null;
		}

		$result = $this->createBulkActionService($this->getCurrentUserId())
			->start($templateId, $workflowIds, $operation, $toUserId)
		;
		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$this->setError($this->localizeBulkError($error));
			}

			return null;
		}

		return ['jobId' => (int)$result->getData()['jobId']];
	}

	/**
	 * The outcome of a bulk action the current user started; a job of somebody else is refused as a missing one.
	 *
	 * @return array{status: string, total: int, processed: int, failed: int}|null Null on a refusal. `status` is
	 * running or done.
	 */
	public function getForgottenBulkActionResultAction(int $jobId = 0): ?array
	{
		$this->checkModules();
		$this->checkAutomationHealthFeature();
		$this->checkListAccess();

		if ($this->hasErrors())
		{
			return null;
		}

		$outcome = $this->createBulkActionService($this->getCurrentUserId())->getResult($jobId);
		if ($outcome === null)
		{
			$this->setError(new Error(
				Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_BULK_NOT_FOUND'),
				'BIZPROC_FORGOTTEN_BULK_NOT_FOUND',
			));

			return null;
		}

		return [
			'status' => $outcome['status'],
			'total' => $outcome['total'],
			'processed' => $outcome['processed'],
			'failed' => $outcome['failed'],
		];
	}

	/** The service of the bulk actions of the user; replaced by tests only. */
	protected function createBulkActionService(int $userId): ForgottenBulkActionService
	{
		return new ForgottenBulkActionService($userId);
	}

	/**
	 * The refusal of the service with the phrase of the page; the code is kept for the client. An error the
	 * service has no phrase for - a failure of the storage - goes to the log, and the client gets the common
	 * phrase: the text of the storage is no business of the page.
	 */
	private function localizeBulkError(Error $error): Error
	{
		$phrases = [
			ForgottenBulkActionService::ERROR_ACCESS_DENIED => 'BIZPROC_TEMPLATE_PROCESSES_BULK_ACCESS_DENIED',
			ForgottenBulkActionService::ERROR_BAD_REQUEST => 'BIZPROC_TEMPLATE_PROCESSES_BULK_BAD_REQUEST',
			ForgottenBulkActionService::ERROR_LIMIT => 'BIZPROC_TEMPLATE_PROCESSES_BULK_LIMIT',
			ForgottenBulkActionService::ERROR_BAD_USER => 'BIZPROC_TEMPLATE_PROCESSES_BULK_BAD_USER',
			ForgottenBulkActionService::ERROR_BUSY => 'BIZPROC_TEMPLATE_PROCESSES_BULK_BUSY',
		];

		$code = (string)$error->getCode();
		if (!isset($phrases[$code]))
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(
				new SystemException('The bulk action over the forgotten processes failed: ' . $error->getMessage()),
				ExceptionHandlerLog::CAUGHT_EXCEPTION,
			);

			return new Error(
				(string)Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_BULK_FAILED'),
				'BIZPROC_FORGOTTEN_BULK_FAILED',
			);
		}

		$message = Loc::getMessage(
			$phrases[$code],
			['#LIMIT#' => ForgottenBulkActionService::LIMIT],
		);

		return new Error((string)$message, $code, $error->getCustomData());
	}

	/** The reader of the metrics of the templates; replaced by tests only. */
	protected function createHealthReader(HealthScope $scope): AutomationHealthReader
	{
		return new AutomationHealthReader($scope);
	}

	/**
	 * @return list<int> the positive integers of the list, each once
	 */
	private function normalizeTemplateIds(array $templateIds): array
	{
		$ids = [];
		foreach ($templateIds as $templateId)
		{
			$id = filter_var($templateId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($id !== false)
			{
				$ids[$id] = $id;
			}
		}

		return array_values($ids);
	}

	private function deleteTemplates(array $ids): void
	{
		$userId = $this->getCurrentUserId();
		$accessService = new TemplateAccessService();
		// the grid action carries ids only (no CREATED_BY), so authorship is fetched for the whole list in
		// bounded batches instead of once per canDelete() below
		$accessService->warmupAuthorship($ids, $userId);

		foreach ($ids as $id)
		{
			if (!$accessService->canDelete((int)$id, $userId))
			{
				$this->setError(new Error(ErrorMessage::DELETE_TEMPLATE_UNAUTHORIZED->get()));

				return;
			}
		}

		try
		{
			$currentUser = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
			$templateDeleteService = new TemplateDeleteService();
			$result = $templateDeleteService->deleteTemplatesFromProcessesGrid($ids, $currentUser);

			if (!$result->isSuccess())
			{
				$this->addErrors($result->getErrors());

				return;
			}
		}
		catch (Throwable $exception)
		{
			$this->setError(new Error(Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_DELETE_ERROR')));
		}
	}

	public function executeComponent(): void
	{
		global $APPLICATION;
		$APPLICATION->SetTitle(Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_TITLE'));
		$this->init();

		if (!$this->hasErrors())
		{
			$this->addActivityColumnOnce();
			$this->fillGridInfo();
			$this->addToolbar();
			$this->fillGridData();
			$this->fillWelcome();
			$this->includeComponentTemplate();

			return;
		}

		$this->includeComponentTemplate('error');
	}

	private function init(): void
	{
		$this->checkModules();
		$this->checkListAccess();

		$this->arResult['viewData'] = [];
	}

	/**
	 * The feature is closed on the server and not on the page alone: the action is reachable on a route of
	 * its own, so a portal the flag is off on is refused the metrics here and not merely left without the
	 * block in the markup.
	 */
	private function checkAutomationHealthFeature(): void
	{
		if ($this->hasErrors())
		{
			return;
		}

		if (Feature::isDisabled(AutomationHealthFlag::class))
		{
			$this->setError(new Error(ErrorMessage::FEATURE_DISABLED->get()));
		}
	}

	private function checkListAccess(): void
	{
		if ($this->hasErrors())
		{
			return;
		}

		if (!(new TemplateAccessService())->canAccessTemplates($this->getCurrentUserId()))
		{
			$this->setError(new Error(Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_UNAUTHORIZED')));
		}
	}

	private function checkModules(): void
	{
		if (Loader::includeModule('bizproc'))
		{
			return;
		}

		$errorMessage = Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_MODULE_ERROR', ['#MODULE#' => 'bizproc']);
		$this->setError(new Error($errorMessage));
	}

	private function setError(Error $error): void
	{
		$this->errorCollection->setError($error);
	}

	public function hasErrors(): bool
	{
		return !$this->errorCollection->isEmpty();
	}

	private function fillGridInfo(): void
	{
		$this->arResult['gridId'] = static::GRID_ID;
		$this->arResult['filterId'] = $this->getFilterId();
		$this->arResult['navigationId'] = static::NAVIGATION_ID;
		$this->arResult['gridColumns'] = $this->getGridColumns();
		$this->arResult['pageNavigation'] = $this->getPageNavigation();
		$this->arResult['pageSizes'] = $this->getPageSizes();
		$this->arResult['gridActions'] = $this->getGridActions();
	}

	/**
	 * A new default column never reaches a user who saved the columns of the grid, so it is appended to the
	 * saved ones once, on a full render only: the ajax reload of the grid runs the whole component again for
	 * every search, filter, sorting and page of the catalogue. The state and the forgotten processes carry a
	 * mark of their own, so a user who got the activity before them gets them too, right after it. The start
	 * points have a mark and a flag of their own and follow the status of a template.
	 *
	 * The options of the grid were read in the constructor, before the addition, so they are read again.
	 */
	private function addActivityColumnOnce(): void
	{
		$isActivityEnabled = $this->isActivityColumnEnabled();
		$isStartPointEnabled = $this->isStartPointEnabled();
		if ((!$isActivityEnabled && !$isStartPointEnabled) || $this->isGridAjaxRequest())
		{
			return;
		}

		$userId = $this->getCurrentUserId();
		if ($isActivityEnabled)
		{
			(new ActivityColumnAutoAdder(self::GRID_ID, self::ACTIVITY_COLUMN_ID))->addOnce($userId);
			(new GridColumnsAutoAdder(
				self::GRID_ID,
				[self::STATE_COLUMN_ID, self::FORGOTTEN_COLUMN_ID],
				ActivityColumnAutoAdder::FORGOTTEN_COLUMNS_MARK_OPTION,
				self::ACTIVITY_COLUMN_ID,
			))->addOnce($userId);
		}

		if ($isStartPointEnabled)
		{
			(new GridColumnsAutoAdder(
				self::GRID_ID,
				[self::START_POINTS_COLUMN_ID],
				self::START_POINTS_COLUMN_MARK_OPTION,
				self::START_POINTS_COLUMN_AFTER_ID,
			))->addOnce($userId);
		}

		$this->gridOptions = new Grid\Options(self::GRID_ID);
	}

	private function isActivityColumnEnabled(): bool
	{
		return Feature::isEnabled(AutomationHealthFlag::class);
	}

	private function isGridAjaxRequest(): bool
	{
		return $this->request->get(self::AJAX_RELOAD_PARAM) !== null;
	}

	/**
	 * The greeting of the designer goes out with a full render only, until the user has seen it once. Its title
	 * promises AI, so a portal or a user the AI of the designer is out of reach for gets the variant without it.
	 */
	private function fillWelcome(): void
	{
		if ($this->isGridAjaxRequest() || $this->isWelcomeShown())
		{
			return;
		}

		$this->arResult['welcome'] = [
			'isAiAvailable' => $this->isAiAvailable(),
			'createUrl' => EditorLink::url(EntryPoint::Templates),
		];
	}

	private function isWelcomeShown(): bool
	{
		$option = \CUserOptions::GetOption(self::WELCOME_OPTION_CATEGORY, self::WELCOME_OPTION_NAME);

		return is_array($option) && ($option[self::WELCOME_OPTION_VALUE_NAME] ?? null) === 'Y';
	}

	/**
	 * The AI of the designer is the CoPilot, so the user must be let to it the way the designer decides on its AI
	 * button; the check of the access is the costly one and goes last.
	 */
	private function isAiAvailable(): bool
	{
		if (
			!Loader::includeModule('ai')
			|| !ServiceLocator::getInstance()->get(RegionAvailabilityServiceInterface::class)->isAvailable()
		)
		{
			return false;
		}

		// the checker of the ai module takes the zero id for the system user and lets it in
		$userId = $this->getCurrentUserId();
		if ($userId <= 0)
		{
			return false;
		}

		// an older build of the ai module fails the request of the service: the greeting loses its AI, not the page
		try
		{
			return $this->hasCopilotAccess($userId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/** The access of the user to the CoPilot; replaced by tests only. */
	protected function hasCopilotAccess(int $userId): bool
	{
		/** @var CopilotAccessCheckerService $accessChecker */
		$accessChecker = AiContainer::init()->getItem(CopilotAccessCheckerService::class);

		return $accessChecker->canShowInFrontend($userId);
	}

	private function getSortColumns(): array
	{
		return [
			'identifier' => 'ID',
			'name' => 'NAME',
			'updated_user' => 'UPDATED_USER.NAME',
			'created_user' => 'CREATED_USER.NAME',
			'modified' => 'MODIFIED',
		];
	}

	private function getGridColumns(): array
	{
		$columns = [
			[
				'id' => 'ID',
				'name' => 'ID',
				'default' => true,
				'sort' => 'identifier',
			],
			[
				'id' => 'NAME',
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_NAME'),
				'default' => true,
				'sort' => 'name',
				'width' => 400,
			],
			[
				'id' => 'STATUS',
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_STATUS'),
				'default' => true,
				'sort' => '',
			],
			...$this->getStartPointColumns(),
			[
				'id' => 'ACTIONS',
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_ACTION'),
				'default' => true,
				'sort' => '',
			],
			[
				'id' => 'EDITOR',
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_UPDATED_BY'),
				'default' => true,
				'sort' => 'updated_user',
			],
			[
				'id' => 'CREATOR',
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_CREATED_BY'),
				'sort' => 'created_user',
			],
			[
				'id' => 'MODIFIED',
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_MODIFIED'),
				'default' => true,
				'sort' => 'modified',
			],
		];

		if ($this->isActivityColumnEnabled())
		{
			$columns[] = [
				'id' => self::ACTIVITY_COLUMN_ID,
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_ACTIVITY'),
				'default' => true,
				'sort' => '',
			];
			$columns[] = [
				'id' => self::STATE_COLUMN_ID,
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_STATE'),
				'default' => true,
				'sort' => '',
			];
			$columns[] = [
				'id' => self::FORGOTTEN_COLUMN_ID,
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_FORGOTTEN'),
				'default' => true,
				'sort' => '',
			];
		}

		return $columns;
	}

	/**
	 * The column of the start points follows the status of a template; it offers no sorting.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function getStartPointColumns(): array
	{
		if (!$this->isStartPointEnabled())
		{
			return [];
		}

		return [
			[
				'id' => self::START_POINTS_COLUMN_ID,
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_COLUMN_START_POINTS'),
				'default' => true,
				// the cell holds a button: a click inside it must not select the row of the grid
				'prevent_default' => false,
			],
		];
	}

	private function getGridActions(): array
	{
		$gridActionId = static::GRID_ID . '_group_action';

		$snippet = new Snippet();

		return [
			'GROUPS' => [
				[
					'ITEMS' => [
						[
							'TYPE' => Types::DROPDOWN,
							'ID' => $gridActionId,
							'NAME' => 'groupAction',
							'ITEMS' => [
								[
									'NAME' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_ACTION_PANEL_PLACEHOLDER_BUTTON'),
									'VALUE' => 'default',
									'ONCHANGE' => [
										[
											'ACTION' => Actions::RESET_CONTROLS,
										],
									],
								],
								[
									'ID' => static::GRID_ID . '_delete_button',
									'TYPE' => Types::BUTTON,
									'VALUE' => 'delete',
									'NAME' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_ACTION_PANEL_DELETE_BUTTON'),
									'ONCHANGE' => [
										[
											'ACTION' => Actions::CREATE,
											'DATA' => [
												$snippet->getApplyButton([
													'ONCHANGE' => [
														[
															'ACTION' => Actions::CALLBACK,
															'CONFIRM' => true,
															'CONFIRM_APPLY_BUTTON' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_DELETE_CONFIRM_BUTTON'),
															'DATA' => [
																[
																	'JS' => 'BX.Bizproc.Component.TemplateProcesses.Instance.applyActionPanelValues()',
																],
															],
														],
													],
												]),
											],
										],
									],
								],
							],
						],
					],
				],
			],
		];
	}

	private function getPageNavigation(): PageNavigation
	{
		$navParams = $this->gridOptions->GetNavParams();
		$pageNavigation = new PageNavigation(static::NAVIGATION_ID);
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

	private function addToolbar(): void
	{
		Toolbar::addFilter([
			'FILTER_ID' => $this->getFilterId(),
			'GRID_ID' => static::GRID_ID,
			'FILTER' => $this->getListFilter()->getFields($this->getStartPointFilterItems()),
			'FILTER_PRESETS' => $this->getFilterPresets(),
			'ENABLE_LABEL' => true,
			'RESET_TO_DEFAULT_MODE' => true,
			'THEME' => Theme::MUTED,
		]);

		Toolbar::addButton($this->createAddButton(), ButtonLocation::AFTER_TITLE);

		Toolbar::addFavoriteStar();
	}

	/**
	 * The values of the field of the start points go out with a full render only: an ajax reload of the grid
	 * does not draw the filter again.
	 *
	 * @return array<string, string>|null
	 */
	private function getStartPointFilterItems(): ?array
	{
		if (!$this->isStartPointEnabled() || $this->isGridAjaxRequest())
		{
			return null;
		}

		return $this->getStartPointCatalog()->getFilterItems();
	}

	private function createAddButton(): AddButton
	{
		return new AddButton([
			'id' => 'add_new_workflow_button',
			'color' => Color::SUCCESS,
			'text' => Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_ADD_BUTTON'),
			'dataset' => [
				'toolbar-collapsed-icon' => Icon::ADD,
				// the greeting of the designer points its hint at this button, {@see welcome-popup.js}
				'role' => 'bizproc-template-processes-add',
			],
			'link' => EditorLink::url(EntryPoint::Templates),
			'target' => LinkTarget::LINK_TARGET_BLANK,
		]);
	}

	private function fillGridData(): void
	{
		/** @var PageNavigation $pageNav */
		$pageNav = $this->arResult['pageNavigation'];
		$response = $this->fetchWorkflows($pageNav->getLimit(), $pageNav->getOffset());

		if ($response->isSuccess())
		{
			$pageNav->setRecordCount($response->getTotalCount());
		}
		else
		{
			$this->addErrors($response->getErrors());
		}

		$workflowTemplateGridHelper = new WorkflowTemplateGridHelper();
		$this->arResult['viewData']['userId'] = $this->getCurrentUserId();
		$this->arResult['viewData']['gridData'] = $workflowTemplateGridHelper->createGridData($response->getCollection());
		$this->fillStartPoints($this->arResult['viewData']['gridData']);
	}

	/**
	 * The start points of the templates of the page, read at once for the whole page so the queries to the
	 * registry do not grow with the number of rows.
	 */
	private function fillStartPoints(array $gridData): void
	{
		if (!$this->isStartPointEnabled())
		{
			return;
		}

		$templateIds = array_values(array_filter(array_map(
			static fn (array $row): int => (int)($row['ID'] ?? 0),
			$gridData,
		)));

		$this->arResult['viewData']['startPoints'] = $templateIds
			? $this->getStartPointCatalog()->getPointsByTemplates($templateIds)
			: []
		;
		$this->arResult['viewData']['startPointsEmptyText'] =
			(string)Loc::getMessage('BIZPROC_TEMPLATE_PROCESSES_START_POINTS_NONE')
		;
	}

	private function fetchWorkflows(int $limit, int $offset): GridTemplateResponse
	{
		$workflowStateService = new WorkflowTemplateService();
		$workflowsRequest = (new GridTemplateRequest())
			->setLimit($limit)
			->setOffset($offset)
		;
		$this->setFiltersToRequest($workflowsRequest);
		$this->setSortingToRequest($workflowsRequest);

		return $workflowStateService->getList($workflowsRequest);
	}

	private function setFiltersToRequest(GridTemplateRequest $templateToGet): void
	{
		$templateToGet->setFilterUserId($this->getCurrentUserId());

		$filterValues = $this->getFilterOptions()->getFilter($this->getListFilter()->getFields());

		$searchQuery = $this->getListFilter()->getSearchQuery($filterValues);
		if ($searchQuery !== '')
		{
			$templateToGet->setFilterSearchQuery($searchQuery);
		}

		$templateToGet->setFilter($this->getListFilter()->getOrmFilter($filterValues));

		$startPointKeys = $this->getListFilter()->getStartPointKeys($filterValues);
		if ($startPointKeys)
		{
			$templateToGet->setTemplateCondition(
				$this->getStartPointCatalog()->buildTemplateCondition($startPointKeys),
			);
		}
	}

	private function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	private function getFilterPresets(): array
	{
		return $this->getListFilter()->getPresets($this->getCurrentUserId(), CurrentUser::get()->getFormattedName());
	}

	private function setSortingToRequest(GridTemplateRequest $templateToGet): void
	{
		$defaultSorting = ['MODIFIED' => 'DESC'];

		/** @var array<string,array<string,string>> $sortingPayload */
		$sortingPayload = $this->gridOptions->getSorting(['sort' => $defaultSorting]);
		$key = array_key_first($sortingPayload['sort']);
		$sortColumns = $this->getSortColumns();

		if (array_key_exists($key, $sortColumns))
		{
			$column = $sortColumns[$key];
			$direction = $sortingPayload['sort'][$key];
			$templateToGet->setOrder([$column => $direction]);

			return;
		}

		$templateToGet->setOrder($defaultSorting);
	}

	public function addErrors(array $errors): static
	{
		$this->errorCollection->add($errors);

		return $this;
	}

	public function getErrors(): array
	{
		return $this->errorCollection->toArray();
	}

	public function getErrorByCode($code): Error|null
	{
		return $this->errorCollection->getErrorByCode($code);
	}
}
