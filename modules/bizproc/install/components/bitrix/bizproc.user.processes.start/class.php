<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Api\Data\UserService\UsersToGet;
use Bitrix\Bizproc\Api\Service\UserService;
use Bitrix\Bizproc\DocumentType\DocumentTypeUserOptionTable;
use Bitrix\Bizproc\Internal\Config\AirDesignFeature;
use Bitrix\Bizproc\Public\Event\UserProcesses\OnCollectStartableProcessesEvent\OnCollectStartableProcessesEvent;
use Bitrix\Bizproc\Public\Event\UserProcesses\OnCollectStartableProcessesEvent\StartableProcess;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\ManualStartNodeProvider;
use Bitrix\Bizproc\Public\Service\Analytics\EditorLink;
use Bitrix\Bizproc\Public\Service\Analytics\EntryPoint;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\UI\Helpers\DurationFormatter;
use Bitrix\Bizproc\Workflow\Entity\WorkflowDurationStatTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateUserOptionTable;
use Bitrix\Bizproc\WorkflowTemplateTable;
use Bitrix\Lists\Api\Data\IBlockService\IBlockListFilter;
use Bitrix\Lists\Api\Request\ServiceFactory\GetAverageIBlockTemplateDurationRequest;
use Bitrix\Lists\Api\Service\ServiceFactory\ProcessService;
use Bitrix\Lists\Api\Service\ServiceFactory\ServiceFactory;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;
use Bitrix\UI\Buttons\AddButton;
use Bitrix\UI\Buttons\AirButtonStyle;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Color;
use Bitrix\UI\Buttons\Icon;
use Bitrix\UI\Buttons\LinkTarget;
use Bitrix\UI\Buttons\Size;
use Bitrix\UI\Format\BBCode\Converter;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Typography\Text;

class BizprocUserProcessesStart
	extends CBitrixComponent
	implements \Bitrix\Main\Errorable, \Bitrix\Main\Engine\Contract\Controllerable
{
	private string $gridId = 'bizproc_user_processes_start';
	private string $filterId = 'bizproc_user_processes_start_filter';
	protected const NAVIGATION_ID = 'page';
	private const TITLE_WIDTH = 360;
	private const TEMPLATE_ROW_ID_PREFIX = 'template_';

	protected array $listIBlockBpTemplates = [];
	protected array $filterPresets = [];
	private string $searchString = '';

	private ErrorCollection $errorCollection;
	private static array $usersData = [];
	private bool $useAirDesign = false;

	public function __construct($component = null)
	{
		parent::__construct($component);

		$this->errorCollection = new ErrorCollection();
	}

	public static function pinAction(string $processId = '', ?CurrentUser $user = null, int $iblockId = 0): bool
	{
		$userId = (int)($user ?? CurrentUser::get())->getId();
		$documentType = self::resolveDocumentType(self::getRequestedProcessId($processId, $iblockId), $userId);
		if ($documentType === null)
		{
			return false;
		}

		$result = DocumentTypeUserOptionTable::addOption($documentType, $userId, DocumentTypeUserOptionTable::PINNED);

		return $result->isSuccess();
	}

	public static function unpinAction(string $processId = '', ?CurrentUser $user = null, int $iblockId = 0): bool
	{
		$userId = (int)($user ?? CurrentUser::get())->getId();
		$documentType = self::resolveDocumentType(self::getRequestedProcessId($processId, $iblockId), $userId);
		if ($documentType === null)
		{
			return false;
		}

		$result = DocumentTypeUserOptionTable::deleteOption($documentType, $userId, DocumentTypeUserOptionTable::PINNED);

		return $result->isSuccess();
	}

	/**
	 * A page of the catalog opened before the update still sends a row of Lists as iblockId.
	 */
	private static function getRequestedProcessId(string $processId, int $iblockId): string
	{
		return ($processId === '' && $iblockId > 0) ? (string)$iblockId : $processId;
	}

	private static function resolveDocumentType(string $processId, int $userId): ?array
	{
		// the action is served without the page of the catalog, so the module is not loaded yet
		if ($processId === '' || $userId <= 0 || !\Bitrix\Main\Loader::includeModule('bizproc'))
		{
			return null;
		}

		if (is_numeric($processId))
		{
			$iblockId = (int)$processId;

			return $iblockId > 0 ? self::getDocumentType($iblockId) : null;
		}

		return self::getDocumentTypeOfExternalProcess($processId, $userId);
	}

	/**
	 * The triple never comes from the client: the row is looked up among the ones the subscribers
	 * offer this very user, which is the same check that makes the row visible at all.
	 */
	private static function getDocumentTypeOfExternalProcess(string $processId, int $userId): ?array
	{
		$event = new OnCollectStartableProcessesEvent($userId);
		$event->send();

		foreach ($event->getProcesses() as $process)
		{
			if ($process->getId() === $processId)
			{
				return $process->getDocumentType();
			}
		}

		return null;
	}

	/**
	 * Pins a template started by the node of the manual start from the Automation section, for this employee
	 * only and only if the employee may start it.
	 */
	public static function pinTemplateAction(int $templateId, CurrentUser $user): bool
	{
		$userId = (int)$user->getId();
		if ($templateId <= 0 || $userId <= 0 || !\Bitrix\Main\Loader::includeModule('bizproc'))
		{
			return false;
		}

		if (!(new ManualStartNodeProvider())->canStart($userId, $templateId))
		{
			return false;
		}

		return WorkflowTemplateUserOptionTable::addOption(
			$templateId,
			$userId,
			WorkflowTemplateUserOptionTable::PINNED,
		)->isSuccess();
	}

	public static function unpinTemplateAction(int $templateId, CurrentUser $user): bool
	{
		$userId = (int)$user->getId();
		if ($templateId <= 0 || $userId <= 0 || !\Bitrix\Main\Loader::includeModule('bizproc'))
		{
			return false;
		}

		return WorkflowTemplateUserOptionTable::deleteOption(
			$templateId,
			$userId,
			WorkflowTemplateUserOptionTable::PINNED,
		)->isSuccess();
	}

	protected static function getDocumentType(int $iblockId): ?array
	{
		if (!\Bitrix\Main\Loader::includeModule('lists'))
		{
			return null;
		}
		$iBlockTypeId = ProcessService::getIBlockTypeId();

		return BizprocDocument::generateDocumentComplexType($iBlockTypeId, $iblockId);
	}

	public function configureActions(): array
	{
		return [];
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

	public function onPrepareComponentParams($params): array
	{
		$params['isShowLiveFeed'] = $this->request->get('LIVEFEED_PRESET') ? 'Y' : 'N';

		return $params;
	}

	public function executeComponent(): void
	{
		global $APPLICATION;
		$APPLICATION->SetTitle(Loc::getMessage('BIZPROC_USER_PROCESSES_START_TITLE'));

		$this->init();
		$this->fillGridInfo();

		if (!$this->hasErrors())
		{
			$this->addToolbar();
			$this->fillGridData();

			$this->includeComponentTemplate();

			return;
		}

		$this->includeComponentTemplate('error');
	}

	private function init(): void
	{
		$this->gridId .= $this->arParams['isShowLiveFeed'] === 'Y' ? '_livefeed' : '';
		$this->filterId .= $this->arParams['isShowLiveFeed'] === 'Y' ? '_livefeed' : '';
		$this->checkModules();
		$this->arResult['gridData'] = [];

		$this->useAirDesign = AirDesignFeature::isEnabled();
		$this->arResult['viewData']['useAirDesign'] = $this->useAirDesign;
	}

	private function checkModules(): void
	{
		if (!\Bitrix\Main\Loader::includeModule('bizproc'))
		{
			$errorMessage = Loc::getMessage('BIZPROC_USER_PROCESSES_MODULE_ERROR', ['#MODULE#' => 'bizproc']);
			$this->setError(new Error($errorMessage));
		}
		if (!\Bitrix\Main\Loader::includeModule('lists'))
		{
			$errorMessage = Loc::getMessage('BIZPROC_USER_PROCESSES_MODULE_ERROR', ['#MODULE#' => 'lists']);
			$this->setError(new Error($errorMessage));
		}
	}

	private function fillGridInfo(): void
	{
		$this->arResult['gridId'] = $this->gridId;
		$this->arResult['filterId'] = $this->filterId;
		$this->arResult['navigationId'] = static::NAVIGATION_ID;
		$this->arResult['gridColumns'] = $this->getGridColumns();
		$this->arResult['pageNavigation'] = $this->getPageNavigation();
	}

	private function getGridColumns(): array
	{
		return [
			[
				'id' => 'PIN',
				'name' => '',
				'showname' => false,
				'default' => true,
				'class' => 'bizproc-user-processes-start-grid-header-pin',
				'resizeable' => false,
			],
			[
				'id' => 'NAME',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_DOCUMENT_NAME'),
				'default' => true,
				'width' => 400,
			],
			[
				'id' => 'START',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_ACTION'),
				'default' => true,
			],
			[
				'id' => 'IN_PROGRESS',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_IN_PROGRESS'),
				'default' => true,
			],
			[
				'id' => 'LAST_ACTION',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_LAST_ACTION'),
				'default' => true,
			],
			[
				'id' => 'MODIFIED_BY',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_MODIFIED_BY'),
				'default' => true,
			],
		];
	}

	private function getPageNavigation(): \Bitrix\Main\UI\PageNavigation
	{
		$options = new \Bitrix\Main\Grid\Options($this->gridId);
		$navParams = $options->GetNavParams();

		$pageNavigation = new \Bitrix\Main\UI\PageNavigation(static::NAVIGATION_ID);
		$pageNavigation->setPageSize($navParams['nPageSize'])->initFromUri();

		$currentPage = $this->request->getQuery(static::NAVIGATION_ID);
		if (is_numeric($currentPage))
		{
			$pageNavigation->setCurrentPage((int)$currentPage);
		}

		return $pageNavigation;
	}

	private function fillGridData(): void
	{
		$filter = $this->getUserFilter();

		$rows = array_merge($this->collectOwnProcessRows($filter), $this->collectExternalProcessRows());

		$this->arResult['gridData'] = self::orderRows($this->sortGridRows($rows), $this->getTemplateRows());
	}

	/**
	 * One list for the processes of Lists and the templates started by the node of the manual start: the pinned
	 * processes of Lists, the pinned templates, the processes of Lists, the templates. Each part keeps its order.
	 * The rows of other modules go with the processes of Lists.
	 */
	private static function orderRows(array $listRows, array $templateRows): array
	{
		$isPinned = static fn(array $row): bool => self::isPinnedRow($row);
		$isNotPinned = static fn(array $row): bool => !self::isPinnedRow($row);

		return [
			...array_values(array_filter($listRows, $isPinned)),
			...array_values(array_filter($templateRows, $isPinned)),
			...array_values(array_filter($listRows, $isNotPinned)),
			...array_values(array_filter($templateRows, $isNotPinned)),
		];
	}

	private static function isPinnedRow(array $row): bool
	{
		foreach ($row['cellActions']['PIN'] ?? [] as $action)
		{
			if (in_array(\Bitrix\Main\Grid\CellActionState::ACTIVE, (array)($action['class'] ?? []), true))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<int, array{row: array, pin: bool, sort: int}>
	 */
	private function collectOwnProcessRows(IBlockListFilter $filter): array
	{
		$currentUserId = $this->getCurrentUserId();
		$iBlockTypeId = ProcessService::getIBlockTypeId();

		$service = ServiceFactory::getServiceByIBlockTypeId($iBlockTypeId, $currentUserId);
		if (!$service)
		{
			return [];
		}

		$checkPermissionResult = $service->checkIBlockTypePermission();
		$lists_perm = $checkPermissionResult->getPermission();

		if (!$checkPermissionResult->isSuccess())
		{
			return [];
		}

		if ($lists_perm <= CListPermissions::ACCESS_DENIED)
		{
			return [];
		}

		$rows = [];

		$getCatalogResult = $service->getFilteredCatalog($filter);
		$jsHandlerStartTemplate = "BX.Bizproc.Component.UserProcessesStart.Instance.startWorkflow(event, '%s', %d, '%s');";

		if ($getCatalogResult->isSuccess())
		{

			$iblocks = $this->getOrderedCatalog($this->addPins($getCatalogResult->getCatalog()));
			$this->warmUpCaches($iblocks);

			foreach ($iblocks as $iBlock)
			{
				$jsHandlerStart = sprintf($jsHandlerStartTemplate, $iBlockTypeId, $iBlock['ID'], CUtil::JSEscape($iBlock['NAME']));
				if (isset($this->filterPresets['LIVEFEED_PRESET']) && !\CLists::getLiveFeed($iBlock['ID']))
				{
					continue;
				}

				$data = [
					'id' => $iBlock['ID'],
					'columns' => [
						'PIN' => '',
						'NAME' => $this->renderIBlockName($service, $iBlock, $jsHandlerStart),
						'START' => $this->renderStartButton($jsHandlerStart, $iBlock['ID']),
						'IN_PROGRESS' => $this->renderInProgress($iBlock['ID']),
						'LAST_ACTION' => \CBPViewHelper::formatDateTime($this->getLastActivity((int)$iBlock['ID'])),
						'MODIFIED_BY' => $this->renderModifiedBy($iBlock['ID']),
					],
					'data' => [
						'NAME' => $iBlock['NAME'],
					],
					'actions' => [
						[
							'TEXT' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_ROW_ACTION_EDIT'),
							'MENU' => $this->getEditActions($iBlock['ID']),
						],
					],
					'cellActions' => [
						'PIN' => $this->getPinAction((int)$iBlock['ID'], (bool)($iBlock['PIN'] ?? false)),
					],
				];

				$constantActions = $this->getEditConstantsActions($iBlock['ID']);
				if ($constantActions)
				{
					$data['actions'][] =[
						'TEXT' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_ROW_ACTION_EDIT_CONSTANTS'),
						'MENU' => $constantActions,
					];
				}


				$rows[] = [
					'row' => $data,
					'pin' => (bool)($iBlock['PIN'] ?? false),
					'sort' => (int)($iBlock['SORT'] ?? 0),
				];
			}
		}

		return $rows;
	}

	/**
	 * @return array<int, array{row: array, pin: bool, sort: int}>
	 */
	private function collectExternalProcessRows(): array
	{
		// the Live feed chooses a process to publish to the feed, and only own processes can be published
		if (isset($this->filterPresets['LIVEFEED_PRESET']))
		{
			return [];
		}

		$processes = $this->collectExternalProcesses();
		$pinnedDocumentTypes = $this->getPinnedDocumentTypes($this->getDocumentTypesOfProcesses($processes));

		$rows = [];

		foreach ($processes as $process)
		{
			if ($process->getJsExtension() !== '')
			{
				Extension::load($process->getJsExtension());
			}

			$documentType = $process->getDocumentType();
			$isPinned = $documentType !== null && in_array($documentType, $pinnedDocumentTypes, true);

			$data = [
				'id' => $process->getId(),
				'columns' => [
					'PIN' => '',
					'NAME' => $this->renderExternalProcessName($process),
					'START' => $this->renderExternalStartButton($process),
					'IN_PROGRESS' => '',
					'LAST_ACTION' => \CBPViewHelper::formatDateTime($process->getLastStartedAt()),
					'MODIFIED_BY' => '',
				],
				'data' => [
					'NAME' => $process->getTitle(),
				],
			];

			// a row that named no document type has nothing to be pinned by
			if ($documentType !== null)
			{
				$data['cellActions'] = [
					'PIN' => $this->getPinAction($process->getId(), $isPinned),
				];
			}

			$rows[] = [
				'row' => $data,
				'pin' => $isPinned,
				'sort' => $process->getSort(),
			];
		}

		return $rows;
	}

	/**
	 * @param StartableProcess[] $processes
	 * @return array<int, array>
	 */
	private function getDocumentTypesOfProcesses(array $processes): array
	{
		$documentTypes = [];

		foreach ($processes as $process)
		{
			$documentType = $process->getDocumentType();
			if ($documentType !== null)
			{
				$documentTypes[] = $documentType;
			}
		}

		return $documentTypes;
	}

	/**
	 * A subscriber is free to ignore the search string, so rows that do not match it are dropped here.
	 *
	 * @return StartableProcess[]
	 */
	private function collectExternalProcesses(): array
	{
		$event = new OnCollectStartableProcessesEvent($this->getCurrentUserId(), $this->searchString);
		$event->send();

		$processes = $event->getProcesses();
		if ($this->searchString === '')
		{
			return $processes;
		}

		return array_values(
			array_filter(
				$processes,
				fn(StartableProcess $process) => mb_stripos($process->getTitle(), $this->searchString) !== false,
			)
		);
	}

	private function renderExternalProcessName(StartableProcess $process): string
	{
		$description = $process->getDescription();
		$descriptionElement = $description === '' ? '' : sprintf(
			'<span data-hint="%s" class="ui-hint"></span>',
			htmlspecialcharsbx($description),
		);

		$nameElement = sprintf(
			'<a class="ui-btn-link ui-typography-text-lg" href="%s"%s>%s</a>',
			htmlspecialcharsbx($process->getUrl()),
			$this->renderProcessAttributes($process),
			htmlspecialcharsbx($process->getTitle()) . $descriptionElement,
		);

		return sprintf(
			'<div class="bizproc-user-processes-start-grid-document-name-wrapper">%s</div>',
			$nameElement,
		);
	}

	private function renderExternalStartButton(StartableProcess $process): string
	{
		if ($this->useAirDesign)
		{
			$button = $this->createAirStartButton();
			$button->setLink($process->getUrl());
			foreach ($process->getButtonAttributes() as $name => $value)
			{
				$button->addAttribute($name, (string)$value);
			}

			return '<div class="bizproc-user-processes-start-column-start">' . $button->render(false) . '</div>';
		}

		return sprintf(
			'<div class="bizproc-user-processes-start-column-start">'
			. '<a class="ui-btn ui-btn-success ui-btn-round ui-btn-xs ui-btn-no-caps" href="%s"%s>%s</a>'
			. '</div>',
			htmlspecialcharsbx($process->getUrl()),
			$this->renderProcessAttributes($process),
			Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_START_BUTTON'),
		);
	}

	/**
	 * Both elements of a foreign row carry the same attributes: the subscriber answers the click of
	 * the row by them, and a name link without them would go to the address instead.
	 */
	private function renderProcessAttributes(StartableProcess $process): string
	{
		$attributes = '';
		foreach ($process->getButtonAttributes() as $name => $value)
		{
			$attributes .= sprintf(' %s="%s"', $name, htmlspecialcharsbx((string)$value));
		}

		return $attributes;
	}

	/**
	 * Pinned rows stay on top, the rest goes by sort weight; rows of the catalog itself arrive
	 * ordered, so a catalog nobody extends keeps the order it had.
	 *
	 * @param array<int, array{row: array, pin: bool, sort: int}> $rows
	 * @return array<int, array>
	 */
	private function sortGridRows(array $rows): array
	{
		usort($rows, static fn(array $a, array $b) => [$b['pin'], $a['sort']] <=> [$a['pin'], $b['sort']]);

		return array_column($rows, 'row');
	}

	/**
	 * The rows of the templates an employee starts by the node of the manual start from the Automation section,
	 * ordered by name. The data of the columns is read for all the templates at once.
	 */
	private function getTemplateRows(): array
	{
		if (isset($this->filterPresets['LIVEFEED_PRESET']))
		{
			return [];
		}

		$provider = new ManualStartNodeProvider();
		$templates = $provider->getStartableTemplates($this->getCurrentUserId(), $this->searchString);
		if (!$templates)
		{
			return [];
		}

		$templateIds = array_map(static fn($template): int => $template->id, $templates);
		$averageDurations = WorkflowDurationStatTable::getAverageDurationsByTemplateIds($templateIds);
		$lastStarts = $this->getLastStartsByTemplateIds($templateIds);
		$this->loadUsers(array_unique(array_map(static fn($template): int => $template->modifiedBy, $templates)));

		$startConfig = [
			'signedDocumentType' => CBPDocument::signDocumentType($provider->getDocumentType()),
			'triggerType' => $provider->getTriggerType(),
		];

		$rows = [];
		foreach ($templates as $template)
		{
			$handler =
				'BX.Bizproc.Component.UserProcessesStart.Instance.startTemplate(event, '
				. Json::encode(['templateId' => $template->id] + $startConfig)
				. ');'
			;

			$rows[] = [
				'id' => self::TEMPLATE_ROW_ID_PREFIX . $template->id,
				'columns' => [
					'PIN' => '',
					'NAME' => $this->renderNameCell(
						$template->name,
						$template->description,
						$handler,
						$averageDurations[$template->id] ?? null,
					),
					'START' => $this->renderTemplateStartButton($handler, $template->id),
					'IN_PROGRESS' => $this->renderTemplateInProgress($template->id),
					'LAST_ACTION' => \CBPViewHelper::formatDateTime($lastStarts[$template->id] ?? null),
					'MODIFIED_BY' => $this->renderUser($template->modifiedBy),
				],
				'data' => [
					'NAME' => $template->name,
					'TEMPLATE_ID' => $template->id,
				],
				'actions' => [],
				'cellActions' => [
					'PIN' => $this->getPinAction($template->id, $template->isPinned, 'changeTemplatePin'),
				],
			];
		}

		return $rows;
	}

	/**
	 * @return array<int, \Bitrix\Main\Type\DateTime> the latest start of every template, the completed processes
	 *     included
	 */
	private function getLastStartsByTemplateIds(array $templateIds): array
	{
		$rows = WorkflowStateTable::query()
			->setSelect(['WORKFLOW_TEMPLATE_ID', 'LAST_STARTED'])
			->registerRuntimeField(
				(new ExpressionField('LAST_STARTED', 'MAX(%s)', ['STARTED']))
					->configureValueType(DatetimeField::class)
			)
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->setGroup(['WORKFLOW_TEMPLATE_ID'])
			->exec()
		;

		$lastStarts = [];
		while ($row = $rows->fetch())
		{
			if ($row['LAST_STARTED'] instanceof \Bitrix\Main\Type\DateTime)
			{
				$lastStarts[(int)$row['WORKFLOW_TEMPLATE_ID']] = $row['LAST_STARTED'];
			}
		}

		return $lastStarts;
	}

	private function renderTemplateStartButton(string $handler, int $templateId): string
	{
		if ($this->useAirDesign)
		{
			$button = $this->createAirStartButton($handler);
			$button->addAttribute('data-role', 'template-' . $templateId . '-start');

			return '<div class="bizproc-user-processes-start-column-start">' . $button->render(false) . '</div>';
		}

		return sprintf(
			'
				<div class="bizproc-user-processes-start-column-start">
					<button
						class="ui-btn ui-btn-success ui-btn-round ui-btn-xs ui-btn ui-btn-no-caps"
						data-role="template-%d-start"
						onclick="%s"
					>%s</button>
				</div>
			',
			$templateId,
			htmlspecialcharsbx($handler),
			Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_START_BUTTON'),
		);
	}

	private function renderModifiedBy(int $iblockId): string
	{
		$templates = $this->getIBlockBpTemplates($iblockId);
		if (empty($templates))
		{
			return '';
		}

		$template = array_shift($templates);
		$workflowTemplate = WorkflowTemplateTable::getById($template['id'])->fetchObject();
		if (!$workflowTemplate)
		{
			return '';
		}

		return $this->renderUser((int)$workflowTemplate->getUserId());
	}

	private function renderUser(int $userId): string
	{
		if (isset(self::$usersData[$userId]))
		{
			$userData = self::$usersData[$userId];

			if ($this->useAirDesign)
			{
				return $this->renderAirModifiedBy($userData);
			}

			$emptyAvatar = (empty($userData['avatar']) ? 'empty' : '');
			$avatarStyle = (empty($userData['avatar']) ? '' : ' style="background-image: url(\''. Uri::urnEncode($userData['avatar']).'\')"');
			$fullName = htmlspecialcharsbx($userData['full_name']);

			return
				'<div class="bizproc-user-processes-start-grid-username-wrapper">'
				. '<a class="bizproc-user-processes-start-grid-username">'
				. "<span class=\"ui-icon ui-icon-common-user bizproc-user-processes-start-grid-avatar {$emptyAvatar}\"><i $avatarStyle></i></span>"
				. "<span bx-tooltip-user-id=\"{$userData['id']}\" class=\"bizproc-user-processes-start-grid-username-inner\">$fullName</span>"
				. '</a>'
				. '</div>'
				;
		}

		return '';
	}

	/**
	 * The avatar of ui is drawn in the browser: the cell gives the data of the author, and the name keeps
	 * the tooltip of the user.
	 */
	private function renderAirModifiedBy(array $userData): string
	{
		$userId = (int)$userData['id'];
		$user = Json::encode([
			'id' => $userId,
			'name' => (string)$userData['full_name'],
			'avatar' => empty($userData['avatar']) ? '' : (string)$userData['avatar'],
		]);

		return sprintf(
			'<span class="bp-user-processes-start__author" data-role="bp-air-author" data-user="%s">'
			. '<span bx-tooltip-user-id="%d" class="bp-user-processes-start__author-name">%s</span>'
			. '</span>',
			htmlspecialcharsbx($user),
			$userId,
			htmlspecialcharsbx($userData['full_name']),
		);
	}

	private function warmUpCaches(array $iblocks): void
	{
		$userIds = [];
		foreach ($iblocks as $iblock)
		{
			$templates = $this->getIBlockBpTemplates($iblock["ID"]);
			if (!empty($templates))
			{
				$template = array_shift($templates);
				$workflowTemplate = WorkflowTemplateTable::getById($template['id'])->fetchObject();
				if ($workflowTemplate)
				{
					$userIds[] = $workflowTemplate->getUserId();
				}
			}
		}

		$this->loadUsers($userIds);
	}

	private function loadUsers(array $userIds): void
	{
		$userService = new UserService();
		$response = $userService->getUsersView(new UsersToGet($userIds));

		if ($response->isSuccess())
		{
			$userViews = $response->getUserViews();
			foreach ($userViews as $userView)
			{
				$userData = [
					'id' => $userView->getUserId(),
					'full_name' => $userView->getFullName(),
					'avatar' => $userView->getUserAvatar(),
				];
				if (!isset(self::$usersData[$userView->getUserId()]))
				{
					self::$usersData[$userView->getUserId()] = $userData;
				}
			}
		}
	}

	private function renderInProgress(int $iblockId): string
	{
		$templates = $this->getIBlockBpTemplates($iblockId);
		if (empty($templates))
		{
			return '';
		}

		$template = array_shift($templates);

		return $this->renderTemplateInProgress((int)$template['id']);
	}

	private function renderTemplateInProgress(int $templateId): string
	{
		$instancesView = new \Bitrix\Bizproc\UI\WorkflowTemplateInstancesView($templateId, true);
		$viewParam = htmlspecialcharsbx(\Bitrix\Main\Web\Json::encode($instancesView));

		if ($this->useAirDesign)
		{
			// the widget is mounted by the script of the template, the same way after every update of the grid
			return sprintf(
				'<div data-role="wt-progress-%d" data-widget="%s" data-air="Y"></div>',
				$instancesView->getTplId(),
				$viewParam,
			);
		}

		return <<<HTML
			<div data-role="wt-progress-{$instancesView->getTplId()}" data-widget="{$viewParam}">
				<script>
					BX.ready(() => {
						BX.Bizproc.Workflow.Instances.Widget.renderTo(
							document.querySelector('[data-role="wt-progress-{$instancesView->getTplId()}"]')
						)
					})
				</script>
			</div>
		HTML;
	}

	private function getLastActivity(int $iblockId): ?\Bitrix\Main\Type\DateTime
	{
		$templates = $this->getIBlockBpTemplates($iblockId);
		if (empty($templates))
		{
			return null;
		}

		$lastWorkflow = WorkflowStateTable::getList([
			'filter' => [
				'@WORKFLOW_TEMPLATE_ID' => array_column($templates, 'id'),
			],
			'select' => ['STARTED'],
			'limit' => 1,
			'order' => ['STARTED' => 'DESC'],
		])->fetch();

		if ($lastWorkflow)
		{
			return $lastWorkflow['STARTED'];
		}

		return null;
	}

	private function addPins(array $iblocks): array
	{
		$iblockTypeId = ProcessService::getIBlockTypeId();

		$documentTypes = [];
		foreach ($iblocks as $iblock)
		{
			$documentTypes[] = BizprocDocument::generateDocumentComplexType($iblockTypeId, $iblock['ID']);
		}

		$pinned = $this->getPinnedDocumentTypes($documentTypes);

		foreach ($iblocks as &$iblock)
		{
			$documentType = BizprocDocument::generateDocumentComplexType($iblockTypeId, $iblock['ID']);
			$iblock['PIN'] = in_array($documentType, $pinned, true);
		}

		return $iblocks;
	}

	/**
	 * Rows of the catalog itself and rows of other modules are pinned in the same storage, which
	 * knows nothing about lists, so both ask for their pins here.
	 *
	 * @param array<int, array> $documentTypes
	 * @return array<int, array> the given triples the user has pinned
	 */
	private function getPinnedDocumentTypes(array $documentTypes): array
	{
		$userId = $this->getCurrentUserId();
		if (!$documentTypes || $userId <= 0)
		{
			return [];
		}

		$requestedTree = [];
		foreach ($documentTypes as $documentType)
		{
			$requestedTree[$documentType[0]][$documentType[1]][] = $documentType[2];
		}

		$pinned = [];
		foreach ($requestedTree as $moduleId => $entities)
		{
			foreach ($entities as $entity => $requestedTypes)
			{
				$storedRows = DocumentTypeUserOptionTable::getList([
					'select' => ['DOCUMENT_TYPE'],
					'filter' => [
						'=MODULE_ID' => $moduleId,
						'=ENTITY' => $entity,
						'=USER_ID' => $userId,
						'=OPTION_CODE' => DocumentTypeUserOptionTable::PINNED,
					],
				])->fetchAll();

				foreach (array_column($storedRows, 'DOCUMENT_TYPE') as $storedType)
				{
					if (in_array($storedType, $requestedTypes, true))
					{
						$pinned[] = [(string)$moduleId, (string)$entity, $storedType];
					}
				}
			}
		}

		return $pinned;
	}

	private function getOrderedCatalog(array $catalog): array
	{
		usort($catalog,
			fn($a, $b) => $a['SORT'] <=> $b['SORT']
		);

		usort($catalog,
			fn($a, $b) => $b['PIN'] <=> $a['PIN']
		);

		return $catalog;
	}

	private function getUserFilter(): IBlockListFilter
	{
		$filterOptions = new \Bitrix\Main\UI\Filter\Options($this->filterId);
		$this->filterPresets = $filterOptions->getFilter($this->getFilterFields());
		$filter = new IBlockListFilter();

		if (isset($this->filterPresets['NAME']))
		{
			$this->searchString = (string)$this->filterPresets['NAME'];
			$filter->setField('NAME', $this->filterPresets['NAME'], '%');
		}

		if ($filterOptions->getSearchString())
		{
			$this->searchString = (string)$filterOptions->getSearchString();
			$filter->setField('NAME', $filterOptions->getSearchString(), '%');
		}

		return $filter;
	}

	private function getFilterFields(): array
	{
		$filterFields = [
			'NAME' => [
				'id' => 'NAME',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_DOCUMENT_NAME'),
				'type' => 'string',
				'default' => true,
			],
		];

		if ($this->arParams['isShowLiveFeed'] === 'Y')
		{
			$filterFields['LIVEFEED_PRESET'] = [
				'id' => 'LIVEFEED_PRESET',
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_LIVEFEED_PRESET_NAME'),
				'type' => 'list',
				'items' => [
					'' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_LIVEFEED_PRESET_ALL'),
					'show_livefeed' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_LIVEFEED_PRESET_YES'),
				],
			];
		}

		return $filterFields;
	}

	private function getFilterPresets(): array
	{
		$filterPresets = [
			'filter_default' => [
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_SYSTEM_PRESET_NAME'),
				'fields' => [
					'NAME' => '',
				],
				'default' => false,
			],
		];

		if ($this->arParams['isShowLiveFeed'] === 'Y')
		{
			$filterPresets['show_livefeed'] = [
				'name' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_LIVEFEED_PRESET_NAME'),
				'fields' => ['LIVEFEED_PRESET' => 'show_livefeed'],
				'default' => false,
			];
		}

		return $filterPresets;
	}

	/**
	 * A row of Lists and a template are addressed by a numeric identifier, which the client sends as before;
	 * a row of another module is addressed by a string.
	 */
	private function getPinAction(string|int $id, bool $pinned, string $handlerName = 'changePin'): array
	{
		$actionClass = [
			\Bitrix\Main\Grid\CellActions::PIN,
		];
		if ($pinned)
		{
			$actionClass[] = \Bitrix\Main\Grid\CellActionState::ACTIVE;
		}

		$handler = sprintf(
			'BX.Bizproc.Component.UserProcessesStart.%s'
			. ".bind(BX.Bizproc.Component.UserProcessesStart, %s, '%s')",
			$handlerName,
			is_int($id) ? (string)$id : "'" . CUtil::JSEscape($id) . "'",
			CUtil::JSEscape($this->gridId),
		);

		return [
			[
				'class' => $actionClass,
				'events' => [
					'click' => $handler,
				],
			],
		];
	}

	private function renderIBlockName(ServiceFactory $service, array $iBlock, string $handler): string
	{
		$durationResponse = $service->getAverageIBlockTemplateDuration(
			new GetAverageIBlockTemplateDurationRequest(
				$iBlock['ID'],
				CBPDocumentEventType::Create,
				false,
				false,
			)
		);
		$duration = null;
		if ($durationResponse->isSuccess())
		{
			$duration = $durationResponse->getAverageDuration();
		}

		return $this->renderNameCell(
			(string)$iBlock['NAME'],
			(string)($iBlock['DESCRIPTION'] ?? ''),
			$handler,
			$duration,
		);
	}

	private function renderNameCell(string $name, string $description, string $handler, ?int $duration): string
	{
		if ($description === '')
		{
			$description = Loc::getMessage('BIZPROC_USER_PROCESSES_START_EMPTY_DESCRIPTION');
		}

		$description = \CBPViewHelper::prepareTaskDescription(
			\CBPHelper::convertBBtoText(
				preg_replace('|\n+|', "\n", trim($description)),
			)
		);

		$templateDescriptionElement = sprintf(
			'<span data-hint="%s" data-hint-html class="ui-hint"></span>',
			htmlspecialcharsbx($description)
		);

		$durationText = (string)(
			$duration !== null
				? DurationFormatter::format($duration)
				: Loc::getMessage('BIZPROC_USER_PROCESSES_START_NO_DATA')
		);

		if ($this->useAirDesign)
		{
			return $this->renderAirIBlockName($name, $templateDescriptionElement, $durationText, $handler);
		}

		$templateNameElement = sprintf(
			'<a class="ui-btn-link ui-typography-text-lg" onclick="%s" href="#">%s</a>',
			htmlspecialcharsbx($handler),
			htmlspecialcharsbx($name) . $templateDescriptionElement
		);

		$averageTimeElement = sprintf(
			'<div class="%s">%s</div>',
			'bizproc-workflow-start-list-grid-template-average-time',
			Loc::getMessage(
				'BIZPROC_USER_PROCESSES_START_AVERAGE_WAITING_TIME',
				[
					'#TIME#' => '<b>' . $durationText . '</b>',
				]
			),
		);

		return sprintf(
			'<div class="bizproc-user-processes-start-grid-document-name-wrapper">%s</div>',
			$templateNameElement . $averageTimeElement,
		);
	}

	private function renderAirIBlockName(
		string $name,
		string $descriptionElement,
		string $durationText,
		string $handler,
	): string
	{
		$nameElement = sprintf(
			'<a class="bp-user-processes-start__name" onclick="%s" href="#">%s%s</a>',
			htmlspecialcharsbx($handler),
			Text::render(size: 'md', accent: true, content: $name),
			$descriptionElement,
		);

		// the time is accented inside the phrase, so the phrase is split around its placeholder
		$placeholder = '#TIME#';
		$averageTime = (string)Loc::getMessage(
			'BIZPROC_USER_PROCESSES_START_AVERAGE_WAITING_TIME',
			['#TIME#' => $placeholder],
		);
		[$before, $after] = array_pad(explode($placeholder, $averageTime, 2), 2, '');

		$averageTimeElement = sprintf(
			'<div class="bp-user-processes-start__average-time">%s%s%s</div>',
			$before !== '' ? Text::render(size: 'sm', content: $before) : '',
			Text::render(size: 'sm', accent: true, content: $durationText),
			$after !== '' ? Text::render(size: 'sm', content: $after) : '',
		);

		return sprintf(
			'<div class="bizproc-user-processes-start-grid-document-name-wrapper">%s</div>',
			$nameElement . $averageTimeElement,
		);
	}

	private function renderStartButton(string $handler, int $iblockId): string
	{
		if ($this->useAirDesign)
		{
			return $this->renderAirStartButton($handler, $iblockId);
		}

		return sprintf(
			'
				<div class="bizproc-user-processes-start-column-start">
					<button
						class="ui-btn ui-btn-success ui-btn-round ui-btn-xs ui-btn ui-btn-no-caps"
						onclick="%s"
					>%s</button>
					<div
						class="bizproc-user-processes-start-column-start-counter-wrapper"
						data-role="iblock-%s-counter"
					></div>
				</div>
			',
			htmlspecialcharsbx($handler),
			Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_START_BUTTON'),
			$iblockId,
		);
	}

	private function renderAirStartButton(string $handler, int $iblockId): string
	{
		return sprintf(
			'<div class="bizproc-user-processes-start-column-start">'
			. '%s'
			. '<div class="bizproc-user-processes-start-column-start-counter-wrapper"'
			. ' data-role="iblock-%d-counter"></div>'
			. '</div>',
			$this->createAirStartButton($handler)->render(false),
			$iblockId,
		);
	}

	private function createAirStartButton(?string $handler = null): Button
	{
		$button = new Button([
			'air' => true,
			'style' => AirButtonStyle::FILLED_SUCCESS,
			'size' => Size::EXTRA_SMALL,
			'text' => (string)Loc::getMessage('BIZPROC_USER_PROCESSES_START_GRID_COLUMN_START_BUTTON'),
		]);
		if ($handler !== null)
		{
			// the handler stays on the node: the button is not set up by the script of ui
			$button->addAttribute('onclick', $handler);
		}

		return $button;
	}


	private function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	private function addToolbar(): void
	{
		$filterParams = [
			'FILTER_ID' => $this->filterId,
			'GRID_ID' => $this->gridId,
			'FILTER' => $this->getFilterFields(),
			'FILTER_PRESETS' => $this->getFilterPresets(),
			'ENABLE_LABEL' => true,
			'RESET_TO_DEFAULT_MODE' => true,
			'THEME' => \Bitrix\Main\UI\Filter\Theme::LIGHT,
		];

		\Bitrix\UI\Toolbar\Facade\Toolbar::addFilter($filterParams);

		$createTemplateButton = $this->createTemplateButton();
		if ($createTemplateButton)
		{
			\Bitrix\UI\Toolbar\Facade\Toolbar::addButton($createTemplateButton, ButtonLocation::AFTER_TITLE);
		}
	}

	private function createTemplateButton(): ?AddButton
	{
		// the page itself stays open without the new editor, unlike the list of templates closed by its public page
		if (!$this->isEditorEnabled() || !$this->canCreateTemplate())
		{
			return null;
		}

		return new AddButton([
			'id' => 'bizproc_user_processes_start_create_template',
			'color' => Color::SUCCESS,
			'text' => Loc::getMessage('BIZPROC_USER_PROCESSES_START_BUTTON_CREATE_TEMPLATE'),
			'dataset' => [
				'toolbar-collapsed-icon' => Icon::ADD,
			],
			'link' => EditorLink::url(EntryPoint::StartList),
			'target' => LinkTarget::LINK_TARGET_BLANK,
		]);
	}

	/**
	 * The same check as the public page of the editor makes: the option may differ from the flag for a site.
	 */
	protected function isEditorEnabled(): bool
	{
		return Option::get('bizproc', 'designer_v2', 'N') === 'Y';
	}

	protected function canCreateTemplate(): bool
	{
		return (new TemplateAccessService())->canCreate($this->getCurrentUserId());
	}

	protected function getEditActions(int $iblockId): array
	{
		$editActions = [];
		$templates = $this->getIBlockBpTemplates($iblockId);
		foreach ($templates as $template)
		{
			$bizprocEditorUrl = str_replace(
				'#ID#',
				$template['id'],
				$this->withStartListEntryPoint((string)$template['bizprocEditorUrl']),
			);
			$canEdit = $template['canEdit'] ?? false;
			$editActions[] = [
				// menu item title is a plain tooltip: markup would be shown as is
				'TITLE' => Converter::toPlainText((string)($template['description'] ?? '')),
				'TEXT' => $template['name'],
				'ONCLICK' => "BX.Bizproc.Component.UserProcessesStart.Instance.editTemplate(event, '$bizprocEditorUrl', $canEdit);",
			];
		}

		return $editActions;
	}

	/**
	 * Appended as a string while the #ID# placeholder of the address is still there; an empty address stays empty,
	 * the page script tells by it that the editor is not available.
	 */
	private function withStartListEntryPoint(string $editorUrl): string
	{
		return $editorUrl === '' ? '' : EditorLink::withEntryPoint($editorUrl, EntryPoint::StartList);
	}

	private function getEditConstantsActions(int $iblockId): array
	{
		$documentType = self::getDocumentType($iblockId);
		if (
			!CBPDocument::canUserOperateDocumentType(
				CBPCanUserOperateOperation::CreateWorkflow,
				$this->getCurrentUserId(),
				$documentType,
			)
		)
		{
			return [];
		}

		$editConstantsActions = [];
		$templates = $this->getIBlockBpTemplates($iblockId);
		foreach ($templates as $template)
		{
			$templateId = $template['id'];
			$constants = CBPWorkflowTemplateLoader::getTemplateConstants($templateId);
			if ($constants)
			{
				$signedDocumentType = CBPDocument::signDocumentType($documentType);

				$editConstantsActions[] = [
					'TEXT' => $template['name'],
					'ONCLICK' => "BX.Bizproc.Component.UserProcessesStart.Instance.editTemplateConstants('$templateId', '$signedDocumentType');"
				];
			}

		}

		return $editConstantsActions;
	}

	protected function getIBlockBpTemplates(int $iblockId): array
	{
		if (!isset($this->listIBlockBpTemplates[$iblockId]))
		{
			$this->listIBlockBpTemplates[$iblockId] = [];
			$iBlockTypeId = ProcessService::getIBlockTypeId();

			if (CLists::isBpFeatureEnabled($iBlockTypeId))
			{
				$documentType = BizprocDocument::generateDocumentComplexType($iBlockTypeId, $iblockId);
				$this->listIBlockBpTemplates[$iblockId] = CBPDocument::getTemplatesForStart(
					$this->getCurrentUserId(),
					$documentType,
				);

				foreach ($this->listIBlockBpTemplates[$iblockId] as &$template)
				{
					$template['bizprocEditorUrl'] = CBPRuntime::getRuntime()->getDocumentService()
						->getBizprocEditorUrl($documentType)
					;
					$template['canEdit'] = CBPDocument::CanUserOperateDocumentType(
						CBPCanUserOperateOperation::CreateWorkflow,
						$this->getCurrentUserId(),
						$documentType,
					);
				}
			}
		}

		return $this->listIBlockBpTemplates[$iblockId];
	}

}
