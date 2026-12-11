<?php

use Bitrix\Crm\Activity\Entity\EntityUncompletedActivityTable;
use Bitrix\Crm\Activity\LastCommunication\LastCommunicationAvailabilityChecker;
use Bitrix\Crm\Activity\LastCommunication\LastCommunicationTimeFormatter;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\Component\EntityList\ClientDataProvider;
use Bitrix\Crm\Component\EntityList\ClientDataProvider\GridDataProvider;
use Bitrix\Crm\Component\EntityList\ClientField\ClientFieldsPreparer;
use Bitrix\Crm\Component\EntityList\FieldRestrictionManager;
use Bitrix\Crm\Component\EntityList\FieldRestrictionManagerTypes;
use Bitrix\Crm\Component\EntityList\Grid\Panel\ActionPanelItems;
use Bitrix\Crm\Component\EntityList\ItemMultifieldColumns;
use Bitrix\Crm\Component\EntityList\NearestActivity;
use Bitrix\Crm\Component\EntityList\NearestActivity\ManagerFactory;
use Bitrix\Crm\Component\EntityList\Settings\ImportItem;
use Bitrix\Crm\Component\EntityList\UserField\GridHeaders;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Field;
use Bitrix\Crm\Filter\FieldsTransform;
use Bitrix\Crm\Filter\RelatedEntity;
use Bitrix\Crm\Filter\UiFilterOptions;
use Bitrix\Crm\Integration;
use Bitrix\Crm\Integration\Analytics\Builder\Entity\AddOpenEvent;
use Bitrix\Crm\Integration\Analytics\Builder\Entity\CopyOpenEvent;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Model\Dynamic\RecurringTable;
use Bitrix\Crm\Model\LastCommunicationTable;
use Bitrix\Crm\Recurring\Manager;
use Bitrix\Crm\Recurring\RecurringFieldEditorAdapter;
use Bitrix\Crm\RelationIdentifier;
use Bitrix\Crm\Restriction\ItemsMutator;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display;
use Bitrix\Crm\Service\Router;
use Bitrix\Crm\Service\StartCatalog\CreateByForm;
use Bitrix\Crm\Settings\HistorySettings;
use Bitrix\Crm\Tour\Onboarding\DuplicateSearch;
use Bitrix\Crm\UI\SettingsButtonExtender\SettingsButtonExtenderParams;
use Bitrix\Crm\UserActivityTable;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\ListRequestSanitizer;
use Bitrix\Crm\V2\Internal\Service\SystemField\SavedColumnsCleaner;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\WebForm\Internals\PageNavigation;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Grid;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\UserField\Types\BooleanType;
use Bitrix\Main\Web\Json;
use Bitrix\UI\Buttons;
use Bitrix\UI\Buttons\AirButtonStyle;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\JsCode;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

Loader::includeModule('crm');

class CrmItemListComponent extends Bitrix\Crm\Component\ItemList implements \Bitrix\Main\Engine\Contract\Controllerable
{
	protected const DEFAULT_PAGE_SIZE = 10;
	private const SIGNED_PARAMS_SALT = 'CrmItemListSalt';
	private const NEAREST_ACTIVITY_SORT_FIELD = 'nearest_activity';
	private const ACTIVITY_USER_SORT_FIELD = 'ACTIVITY_USER_ID';
	private const ACTIVITY_DEADLINE_SORT_FIELD = 'ACTIVITY_SORT';
	private const EXPORT_COMPONENT_NAME = 'bitrix:crm.item.list';

	protected $defaultGridSort = [
		'ID' => 'desc',
	];

	protected Grid\Options $gridOptions;
	protected UiFilterOptions $filterOptions;
	protected $visibleColumns;
	protected $parentEntityTypeId;
	protected $parentEntityId;
	protected $parents = [];
	protected $webForms = [];
	protected $exportType;
	protected $notAccessibleFields;
	/** @var array<string, true>|null */
	private ?array $unavailableSystemFields = null;
	protected FieldRestrictionManager $fieldRestrictionManager;
	protected ?ClientFieldsPreparer $clientFieldsPreparer = null;

	private ?array $gridColumns = null;
	private ?Grid\Panel\Panel $panel = null;
	private ?NearestActivity\Manager $nearestActivityManager = null;
	private ?array $nearestActivityAnalytics = null;
	private bool $enableNextPage = false;
	protected bool $isExportProductFields = false;
	private bool $isAnySystemFieldConditionDropped = false;

	public function configureActions()
	{
		return [];
	}

	public function getTotalCountAction(int $entityTypeId, string $listFilter = ''): ?string
	{
		// the action runs without init(), so the collection has to exist before addError
		$this->errorCollection ??= new \Bitrix\Main\ErrorCollection();

		$userPermission = Container::getInstance()->getUserPermissions();
		if (!$userPermission->entityType()->canReadItems($entityTypeId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}
		$factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId);
		$listFilter = $this->prepareTotalActionFilter($this->unsignParams($listFilter));
		if ($listFilter === null)
		{
			$this->addError(ErrorCode::getGeneralError());

			return null;
		}
		$applied = $this->applyRelatedEntitiesFilter($listFilter, $entityTypeId);

		$totalCountRow = $factory->getItemsCountFilteredByPermissions(
			$applied['filter'],
			null,
			\Bitrix\Crm\Service\UserPermissions::OPERATION_READ,
			$applied['runtime']
		);

		return Loc::getMessage('CRM_LIST_ALL_COUNT', ['#COUNT#' => $totalCountRow]);
	}

	/**
	 * Restores SQL expressions only from the separate list built by prepareListFilterForJs.
	 * The filter itself may carry values of the user's filter preset, so its keys and values never become raw SQL.
	 */
	private function prepareTotalActionFilter(array $params): ?array
	{
		$filter = $params['filter'] ?? null;
		$expressions = $params['expressions'] ?? null;
		if (!is_array($filter) || !is_array($expressions))
		{
			return null;
		}

		foreach ($expressions as $expression)
		{
			$path = $expression['path'] ?? null;
			$sql = $expression['sql'] ?? null;
			if (!is_array($path) || empty($path) || !is_string($sql))
			{
				return null;
			}

			$lastKey = array_pop($path);
			$node = &$filter;
			foreach ($path as $key)
			{
				if (!isset($node[$key]) || !is_array($node[$key]))
				{
					return null;
				}
				$node = &$node[$key];
			}

			if (!array_key_exists($lastKey, $node) || $node[$lastKey] !== null)
			{
				return null;
			}
			$node[$lastKey] = new SqlExpression($sql);
			unset($node);
		}

		return $filter;
	}

	/**
	 * Pulls the related-entities filter out of $listFilter and returns the prepared
	 * (filter, runtime) tuple. Counting and exporting need both pieces to be applied
	 * symmetrically with the grid query - without this, the count endpoint and the
	 * export bypass RELATED_ENTITIES and return unfiltered totals.
	 *
	 * @return array{filter: array, runtime: array}
	 */
	private function applyRelatedEntitiesFilter(array $listFilter, int $entityTypeId): array
	{
		$parameters = ['filter' => $listFilter];
		RelatedEntity\GridFilterApplier::getDefault()->apply($parameters, $entityTypeId);

		return [
			'filter' => $parameters['filter'],
			'runtime' => $parameters['runtime'] ?? [],
		];
	}

	protected function init(): void
	{
		parent::init();

		if($this->getErrors())
		{
			return;
		}

		if (
			isset(
				$this->arParams['EXPORT_TYPE'],
				$this->arParams['STEXPORT_MODE'],
				$this->arParams['STEXPORT_PAGE_SIZE'],
				$this->arParams['PAGE_NUMBER'],
			)
			&& $this->arParams['STEXPORT_MODE'] === 'Y'
		)
		{
			$this->exportType = $this->arParams['EXPORT_TYPE'];
		}

		$this->isExportProductFields = (
			$this->isExportMode()
			&& isset($this->arParams['STEXPORT_INITIAL_OPTIONS']['EXPORT_PRODUCT_FIELDS'])
			&& $this->arParams['STEXPORT_INITIAL_OPTIONS']['EXPORT_PRODUCT_FIELDS'] === 'Y'
			&& $this->factory->isLinkWithProductsEnabled()
		);

		if (!$this->isExportMode())
		{
			if (isset($this->arParams['parentEntityTypeId']))
			{
				$this->parentEntityTypeId = (int) $this->arParams['parentEntityTypeId'];
			}

			if (isset($this->arParams['parentEntityId']))
			{
				$this->parentEntityId = (int) $this->arParams['parentEntityId'];
			}
		}

		$this->filterOptions = new UiFilterOptions($this->getGridId(), $this->kanbanEntity->getFilterPresets());
		$this->gridOptions = new Grid\Options($this->getGridId());

		$fieldRestrictionTypes = [
			FieldRestrictionManagerTypes::OBSERVERS,
			FieldRestrictionManagerTypes::ACTIVITY,
		];
		if ($this->factory->isClientFieldsEnabled())
		{
			$fieldRestrictionTypes[] = FieldRestrictionManagerTypes::CLIENT;
		}
		$this->fieldRestrictionManager = new FieldRestrictionManager(
			FieldRestrictionManager::MODE_GRID,
			$fieldRestrictionTypes,
			$this->entityTypeId,
		);

		$this->arResult['customSectionId'] = IntranetManager::getCustomSectionByEntityTypeId($this->entityTypeId)?->getId();
		if ($this->arResult['customSectionId'])
		{
			$customSectionId = (int)$this->arResult['customSectionId'];
			$solution = Container::getInstance()->getAutomatedSolutionManager()->getAutomatedSolutionByIntranetCustomSectionId($customSectionId);
			if (is_array($solution) && AutomatedSolutionTable::isImportedFromMarketplace((int)$solution['SOURCE_ID']))
			{
				$this->arResult['isImportedAutomatedSolution'] = true;
				$this->arResult['automatedSolutionCode'] = htmlspecialcharsbx($solution['CODE']);
			}
		}
	}

	/**
	 * The pass is issued for the very name the client puts into COMPONENT_NAME. On a kernel without
	 * the method the export goes on without a pass, as it does today.
	 */
	private function getExportSignedParameters(): ?string
	{
		if (!method_exists(\Bitrix\Crm\Controller\ItemExport::class, 'signExportParameters'))
		{
			return null;
		}

		return \Bitrix\Crm\Controller\ItemExport::signExportParameters(self::EXPORT_COMPONENT_NAME, []);
	}

	public function executeComponent()
	{
		$this->init();

		if($this->getErrors())
		{
			$this->includeComponentTemplate();
			return;
		}

		$restriction = RestrictionManager::getItemListRestriction($this->entityTypeId);
		if (!$restriction->hasPermission())
		{
			$this->arResult['restriction'] = $restriction;
			$this->arResult['entityName'] = CCrmOwnerType::ResolveName($this->entityTypeId);
			$this->includeComponentTemplate('restrictions');
			return;
		}

		if ($this->isExportMode())
		{
			return $this->processExport();
		}

		$this->processRequest();

		$this->getApplication()->SetTitle(htmlspecialcharsbx($this->getTitle()));

		$listFilter = $this->getListFilter();

		$this->fieldRestrictionManager->removeRestrictedFields($this->filterOptions, $this->gridOptions);
		$this->cleanTheSavedColumnsOfClosedSystemFields();

		$pageNavigation = $this->getPageNavigation();
		$entityTypeName = \CCrmOwnerType::ResolveName($this->entityTypeId);
		$categoryId = $this->category ? $this->category->getId() : 0;
		$this->arResult['grid'] = $this->prepareGrid(
			$listFilter,
			$pageNavigation,
			$this->gridOptions->getSorting(['sort' => $this->defaultGridSort])
		);
		$this->arResult['isAnySystemFieldConditionDropped'] = $this->isAnySystemFieldConditionDropped;
		$this->arResult['interfaceToolbar'] = $this->prepareInterfaceToolbar();

		$settingsButtonExtenderParams = null;
		if (!$this->isRecurring())
		{
			$settingsButtonExtenderParams = SettingsButtonExtenderParams::createDefaultForGrid($this->entityTypeId, $this->getGridId())
				->setCategoryId($this->getCategoryId())
				->setIsAllItemsCategory($this->category === null)
				->buildParams()
			;
		}

		$this->arResult['jsParams'] = [
			'exportComponentName' => self::EXPORT_COMPONENT_NAME,
			'exportSignedParameters' => $this->getExportSignedParameters(),
			'entityTypeId' => $this->entityTypeId,
			'entityTypeName' => $entityTypeName,
			'categoryId' => $categoryId,
			'gridId' => $this->getGridId(),
			'backendUrl' => $this->arParams['backendUrl'] ?? null,
			'isIframe' => $this->isIframe(),
			'isEmbedded' => $this->isEmbedded(),
			'isLinkWithProductsEnabled' => $this->factory->isLinkWithProductsEnabled(),
			'settingsButtonExtenderParams' => $settingsButtonExtenderParams,
			'analytics' => [
				'c_section' => Dictionary::getSectionByEntityType($this->entityTypeId),
				'c_sub_section' => Dictionary::SUB_SECTION_LIST,
			],
		];
		$this->addDuplicateSearchOnboardingConfig($this->arResult['jsParams']);
		$this->arResult['entityTypeName'] = $entityTypeName;
		$this->arResult['categoryId'] = $this->getCategoryId();
		$this->arResult['entityTypeDescription'] = $this->factory->getEntityDescription();

		$params = [
			$this->getGridId() ?? '',
			$this->gridColumns ?? [],
			$this->filter,
		];
		$this->arResult['restrictedFieldsEngine'] = $this->fieldRestrictionManager->fetchRestrictedFieldsEngine(...$params);
		$this->arResult['restrictedFields'] = $this->fieldRestrictionManager->getFilterFields(...$params);

		$url = $this->arParams['backendUrl'] ?? null;
		if ($url)
		{
			$url->deleteParams(['sessid']);
		}
		$this->arResult['pagination'] = [
			'PAGE_NUM' => $pageNavigation->getCurrentPage(),
			'ENABLE_NEXT_PAGE' => $this->enableNextPage,
			'URL' => $url,
		];

		$this->arResult['extension'] = [
			'ID' => $this->getGridId() . '_MANAGER',
			'CONFIG' => [
				'gridId' => $this->getGridId(),
				'serviceUrl' => \Bitrix\Main\Engine\UrlManager::getInstance()->createByBitrixComponent(
					$this,
					'getTotalCount',
					[
						'entityTypeId' => $this->factory->getEntityTypeId(),
						'listFilter' => $listFilter,
						'sessid' => bitrix_sessid(),
					]
				),
			],
		];

		$this->includeComponentTemplate();
	}

	protected function addDuplicateSearchOnboardingConfig(array &$jsParams): void
	{
		$jsParams['duplicateSearchOnboarding'] = $this->createDuplicateSearchOnboardingTour()
			->setEntityTypeId($this->entityTypeId)
			->buildConfig()
		;
	}

	protected function createDuplicateSearchOnboardingTour(): DuplicateSearch
	{
		return DuplicateSearch::getInstance();
	}

	protected function processRequest(): void
	{
		\CCrmViewHelper::processGridRequest($this->entityTypeId, $this->getGridId(), $this->getPanel(), $this->request);
	}

	protected function getGridId(): string
	{
		$gridId = parent::getGridId();

		if ($this->parentEntityTypeId > 0)
		{
			$gridId .= 'parent_' . $this->parentEntityTypeId;
		}

		if ($this->isRecurring())
		{
			$gridId .= '_recurring';
		}

		return $gridId;
	}

	protected function getPageNavigationId(): string
	{
		return "{$this->getGridId()}_{$this->navParamName}";
	}

	protected function getNotAccessibleFieldNames(): array
	{
		if ($this->notAccessibleFields === null)
		{
			$this->notAccessibleFields = array_merge(
				array_flip(VisibilityManager::getNotAccessibleFields($this->entityTypeId)),
				$this->getUnavailableSystemFields(),
			);
		}

		return $this->notAccessibleFields;
	}

	/**
	 * The system fields closed to the current user, spelled the way the columns of this list are
	 * (API-08). The answer keys a set for `array_diff_key`, so it holds the names as keys.
	 *
	 * Asked once per component and never per row or per field: a call inside the assembly of a row
	 * would turn one read of the storage into one read per row of the page (rule 6 of the decision).
	 *
	 * The pipeline of the list is the argument, and `null` - the view "all items" - asks for the union
	 * of the restrictions of every pipeline: a page mixing items of several pipelines has no single
	 * rule to apply, and a column nobody can fill for a part of the rows does not belong on it.
	 *
	 * @return array<string, true>
	 */
	private function getUnavailableSystemFields(): array
	{
		if ($this->unavailableSystemFields !== null)
		{
			return $this->unavailableSystemFields;
		}

		$this->unavailableSystemFields = [];
		if (!EntityType::isValid($this->entityTypeId))
		{
			return $this->unavailableSystemFields;
		}

		$categoryId = $this->getCategoryId();
		$names = ServiceLocator::getInstance()->get(SurfaceAvailability::class)->unavailableNames(
			EntityType::fromId($this->entityTypeId),
			$categoryId === null ? null : [$categoryId],
			$this->userPermissions->getUserId(),
			NameDictionary::GridColumn,
		);
		$this->unavailableSystemFields = array_fill_keys($names, true);

		return $this->unavailableSystemFields;
	}

	/**
	 * The conditions of the filter without the ones addressing a system field closed to the reader
	 * (API-09).
	 *
	 * Called on the values as they come out of the saved state and before any provider turns them into
	 * a query: taking a closed field off the panel of the filter ([P3.T1]) does not take the condition
	 * saved under it, and the providers assemble the query out of their own schema of fields rather
	 * than out of the panel. The export goes through the same {@see self::getListFilter()}, so it is
	 * covered by this one call.
	 */
	private function withoutClosedSystemFieldConditions(array $requestFilter): array
	{
		if (!EntityType::isValid($this->entityTypeId))
		{
			return $requestFilter;
		}

		$categoryId = $this->getCategoryId();

		$sanitized = ServiceLocator::getInstance()->get(ListRequestSanitizer::class)->sanitizeFilter(
			$requestFilter,
			EntityType::fromId($this->entityTypeId),
			$categoryId === null ? null : [$categoryId],
			$this->userPermissions->getUserId(),
		);
		if (count($sanitized) !== count($requestFilter))
		{
			$this->isAnySystemFieldConditionDropped = true;
		}

		return $sanitized;
	}

	/**
	 * Takes the system fields closed to the reader out of the set of the columns they saved for this
	 * grid (API-10).
	 *
	 * Stands next to the same hygiene the restrictions of the tariff do, and after it rather than
	 * before: both write the option of the grid, and the writer of the sorting saves the snapshot it
	 * took when the component was built - a write of ours made earlier would be overwritten by it.
	 *
	 * Only the columns are cleaned. A condition of the filter and a key of the sorting over a closed
	 * field are dropped when they are read (API-09) and left on the disk, because a cleaning of the
	 * disk cannot be undone; a column is the other way round - it changes nothing in the selection, and
	 * leaving it means an empty column in front of the reader on the next opening of the list.
	 */
	private function cleanTheSavedColumnsOfClosedSystemFields(): void
	{
		if (!EntityType::isValid($this->entityTypeId))
		{
			return;
		}

		$categoryId = $this->getCategoryId();
		ServiceLocator::getInstance()->get(SavedColumnsCleaner::class)->cleanColumns(
			$this->getGridId(),
			EntityType::fromId($this->entityTypeId),
			$categoryId === null ? null : [$categoryId],
			$this->userPermissions->getUserId(),
		);
	}

	/**
	 * The sorting of the grid without the keys addressing a system field closed to the reader (API-09).
	 *
	 * The keys are cut before they are validated, while they are still spelled the way the grid sent
	 * them: the validation below renames the keys of the client fields, and a name checked after that
	 * is no longer the name the reader sorted by.
	 *
	 * Cutting the only key the reader had sorted by leaves the page ordered by whatever the database
	 * happens to return, and that is not what "as if the field were not there" means: a reader who
	 * never sorted by it gets the default sorting of this list. So the default takes over when the cut
	 * emptied the sorting - and only then, because a sorting emptied by anything else is a behaviour of
	 * its own and none of this task.
	 */
	private function withoutClosedSystemFieldKeys(array $order): array
	{
		if (!EntityType::isValid($this->entityTypeId))
		{
			return $order;
		}

		$categoryId = $this->getCategoryId();
		$sanitized = ServiceLocator::getInstance()->get(ListRequestSanitizer::class)->sanitizeOrder(
			$order,
			EntityType::fromId($this->entityTypeId),
			$categoryId === null ? null : [$categoryId],
			$this->userPermissions->getUserId(),
		);

		return $sanitized === [] && $order !== [] ? $this->defaultGridSort : $sanitized;
	}

	/**
	 * Drops the closed system fields out of a map keyed by the identifier of a column.
	 *
	 * The values of an item are cut where they are read, and that is not enough for a row: the columns
	 * of a row are filled further by builders that take the value from the item itself rather than from
	 * the data already cut. The client of a row is assembled out of the contact and the company
	 * ({@see self::appendOptionalColumns()}), a link to a parent entity comes from a map of its own
	 * ({@see self::appendParentColumns()}), and the display values are built over the visible columns
	 * ({@see self::getDisplayFields()}), so a closed field returns as a key of the row even where its
	 * value is empty. Hence the same cut once more over the assembled row.
	 *
	 * Only the system fields are cut here. The fields of the user have a mechanism of visibility of
	 * their own, and its behaviour on a row is not what this task changes.
	 *
	 * @param array<string, mixed> $byColumnId
	 * @return array<string, mixed>
	 */
	private function withoutUnavailableSystemFields(array $byColumnId): array
	{
		$unavailable = $this->getUnavailableSystemFields();

		return $unavailable === [] ? $byColumnId : array_diff_key($byColumnId, $unavailable);
	}

	protected function getClientFieldsPreparer(): ClientFieldsPreparer
	{
		if ($this->clientFieldsPreparer === null)
		{
			$contactDataProvider = null;
			$companyDataProvider = null;
			$priorityEntityTypeId = null;

			if ($this->factory->isClientContactEnabled())
			{
				$contactDataProvider = $this->createClientDataProvider(CCrmOwnerType::Contact);
			}
			if ($this->factory->isClientCompanyEnabled())
			{
				$companyDataProvider = $this->createClientDataProvider(CCrmOwnerType::Company);
			}
			if ($contactDataProvider && $companyDataProvider)
			{
				$priorityEntityTypeId = ClientDataProvider::getPriorityEntityTypeId();
			}

			$this->clientFieldsPreparer = new ClientFieldsPreparer(
				$contactDataProvider,
				$companyDataProvider,
				$priorityEntityTypeId,
			);
		}

		return $this->clientFieldsPreparer;
	}

	protected function createClientDataProvider(int $clientEntityTypeId): GridDataProvider
	{
		$clientDataProvider = new GridDataProvider($clientEntityTypeId);
		$clientDataProvider
			->setExportMode($this->isExportMode())
			->setGridId($this->getGridId())
		;

		if (EntityType::isValid($this->entityTypeId))
		{
			// A binding to the client closed to the reader takes every column of that client with it.
			$categoryId = $this->getCategoryId();
			$clientDataProvider->setOwner(
				EntityType::fromId($this->entityTypeId),
				$categoryId === null ? null : [$categoryId],
				$this->userPermissions->getUserId(),
			);
		}

		return $clientDataProvider;
	}

	private function getGridColumns(): array
	{
		$this->gridColumns ??= array_merge($this->provider->getGridColumns(), $this->ufProvider->getGridColumns());

		if (empty($this->gridOptions->GetVisibleColumns()))
		{
			GridHeaders::removeExcessUfFromGridParams($this->gridColumns);
		}

		if (LastCommunicationAvailabilityChecker::getInstance()->isEnabled())
		{
			[$code, $name] = LastCommunicationTable::getLastStateCodeName();
			$this->gridColumns[] = [
				'id' => $code,
				'name' => $name,
				'sort' => $code,
				'class' => 'datetime',
				'default' => false,
			];
		}

		$this->gridColumns = array_merge(
			$this->gridColumns,
			$this->getClientFieldsPreparer()->getHeaders(),
		);

		$this->gridColumns = array_values($this->gridColumns);

		return $this->gridColumns;
	}

	protected function prepareGrid(array $listFilter, PageNavigation $pageNavigation, array $gridSort): array
	{
		$grid = [];
		$grid['GRID_ID'] = $this->getGridId();
		// The closed columns are dropped in one pass and the keys are renumbered once, at the end. The
		// previous shape renumbered inside the loop while walking the original keys, so from the second
		// closed column on it removed a neighbour instead of the column it had found.
		$notAccessibleFields = $this->getNotAccessibleFieldNames();
		$grid['COLUMNS'] = [];
		foreach ($this->getGridColumns() as $column)
		{
			if (!isset($column['id'], $notAccessibleFields[$column['id']]))
			{
				$grid['COLUMNS'][] = $column;
			}
		}

		if (isset($listFilter['@ID']) && empty($listFilter['@ID']))
		{
			$rows = [];
			$totalCount = 0;
		}
		else
		{
			$sort = $this->prepareOrderAndRuntime($gridSort['sort']);
			$order = $sort['order'];
			$applied = $this->applyRelatedEntitiesFilter($listFilter, $this->factory->getEntityTypeId());
			$factoryParameters = [
				'select' => $this->getSelect(),
				'order' => $order,
				'offset' => $pageNavigation->getOffset(),
				'limit' => $pageNavigation->getLimit() + 1,
				'filter' => $applied['filter'],
				'runtime' => array_merge($applied['runtime'], $sort['runtime']),
			];
			$list = $this->factory->getItemsFilteredByPermissions(
				$factoryParameters,
				$this->userPermissions->getUserId(),
				$this->isExportMode()
					? \Bitrix\Crm\Service\UserPermissions::OPERATION_EXPORT
					: \Bitrix\Crm\Service\UserPermissions::OPERATION_READ
			);
			if (count($list) === $pageNavigation->getLimit() + 1)
			{
				$this->enableNextPage = true;
				unset($list[$pageNavigation->getLimit()]);
			}
			$rows = $this->prepareGridRows($list);
		}

		$preparedListFilter = $this->prepareListFilterForJs($listFilter);
		$params = [
			'componentName' => 'bitrix:crm.item.list',
			'actionName' => 'getTotalCount',
			'data' => [
				'entityTypeId' => $this->factory->getEntityTypeId(),
				'listFilter' => $this->signParams($preparedListFilter),
			],
		];
		$params = Json::encode($params);

		$rowCountHtml = str_replace(
			['%prefix%', '%all%', '%params%', '%show%'],
			[
				htmlspecialcharsbx(mb_strtolower($this->getGridId())),
				Loc::getMessage('CRM_LIST_ALL'),
				$params,
				Loc::getMessage('CRM_LIST_SHOW_ROW_COUNT'),
			],
			'<div id="%prefix%_row_count_wrapper">%all%: <a id="%prefix%_row_count" onclick=\'BX.CrmUIGridExtension.getCountRow("%prefix%", %params%)\' style="cursor: pointer">%show%</a></div>'
		);

		$grid['ROWS'] = $rows;
		$grid['TOTAL_ROWS_COUNT_HTML'] = $rowCountHtml;
		$grid['AJAX_MODE'] = ($this->arParams['ajaxMode'] ?? 'Y');
		$grid['ALLOW_ROWS_SORT'] = false;
		$grid['ALLOW_PIN_HEADER'] = !$this->isEmbedded();
		$grid['AJAX_OPTION_JUMP'] = 'N';
		$grid['AJAX_OPTION_STYLE'] = 'N';
		$grid['AJAX_OPTION_HISTORY'] = 'N';
		$grid['SHOW_PAGESIZE'] = true;
		$grid['DEFAULT_PAGE_SIZE'] = static::DEFAULT_PAGE_SIZE;
		$grid['PAGE_SIZES'] = [
			['NAME' => '10', 'VALUE' => '10'],
			['NAME' => '20', 'VALUE' => '20'],
			['NAME' => '50', 'VALUE' => '50'],
			['NAME' => '100', 'VALUE' => '100'],
		];
		$grid['SHOW_PAGINATION'] = true;
		$grid['ALLOW_CONTEXT_MENU'] = false;
		$grid['SHOW_ROW_ACTIONS_MENU'] = true;
		$grid['ENABLE_FIELDS_SEARCH'] = 'Y';
		$grid['HANDLE_RESPONSE_ERRORS'] = true;
		$grid['HEADERS_SECTIONS'] = $this->getHeaderSections();
		$grid['USE_CHECKBOX_LIST_FOR_SETTINGS_POPUP'] = true;
		$grid['SHOW_ROW_CHECKBOXES'] = true;
		$grid['SHOW_SELECTED_COUNTER'] = true;
		$grid['SHOW_CHECK_ALL_CHECKBOXES'] = true;
		$grid['SHOW_MORE_BUTTON'] = true;
		$grid['NAV_PARAM_NAME'] = $this->navParamName;
		$grid['CURRENT_PAGE'] = $pageNavigation->getCurrentPage();
		$grid['ENABLE_NEXT_PAGE'] = $this->enableNextPage;

		$entityTypeId = $this->arParams['entityTypeId'] ?? null;
		if (empty($rows) && IntranetManager::isEntityTypeInCustomSection($entityTypeId))
		{
			$grid['STUB'] = [
				'title' => Loc::getMessage('CRM_ITEM_LIST_AUTOMATED_SOLUTION_STUB_TITLE'),
				'description' => Loc::getMessage('CRM_ITEM_LIST_AUTOMATED_SOLUTION_STUB_DESCRIPTION'),
			];
		}

		$actionPanel = $this->getPanel()->getControls();
		$showActionPanel = !empty($actionPanel) && (!$this->isEmbedded() || $this->isGroupActionsEnabled());
		if ($showActionPanel && $this->isEmbedded())
		{
			// an embedded grid shows only items bound to the parent, so "select all by filter" must not be offered
			$actionPanel = ActionPanelItems::withoutForAllCheckbox($actionPanel);
		}

		$grid['SHOW_ACTION_PANEL'] = $showActionPanel;
		if ($showActionPanel)
		{
			$grid['ACTION_PANEL'] = [
				'GROUPS' => [
					[
						'ITEMS' => $actionPanel,
					],
				],
			];
		}

		return $grid;
	}

	private function prepareListFilterForJs(array $filter): array
	{
		$expressions = [];
		$filter = $this->extractSqlExpressions($filter, [], $expressions);

		return [
			'filter' => $filter,
			'expressions' => $expressions,
		];
	}

	/**
	 * Replaces SQL expressions with null placeholders and collects them with their paths,
	 * so only expressions built by the server get back as SqlExpression.
	 */
	private function extractSqlExpressions(array $filter, array $path, array &$expressions): array
	{
		foreach ($filter as $key => $item)
		{
			if (is_array($item))
			{
				$filter[$key] = $this->extractSqlExpressions($item, [...$path, $key], $expressions);
			}
			elseif ($item instanceof SqlExpression)
			{
				$expressions[] = [
					'path' => [...$path, $key],
					'sql' => $item->compile(),
				];
				$filter[$key] = null;
			}
		}

		return $filter;
	}

	private function getPanel(): Grid\Panel\Panel
	{
		if (!$this->panel)
		{
			$settings = new \Bitrix\Crm\Component\EntityList\Grid\Settings\ItemSettings([
				'ID' => $this->getGridId(),
				/**
				 * Could be rewritten in the future to
				 * @see Grid\Export\ExcelExporter::isExportRequest()
				 */
				'MODE' => $this->isExportMode() ? \Bitrix\Crm\Component\EntityList\Grid\Settings\ItemSettings::MODE_EXCEL : \Bitrix\Crm\Component\EntityList\Grid\Settings\ItemSettings::MODE_HTML,
			]);

			$settings->setIsRecurring($this->arParams['isRecurring'] ?? false);
			$settings->setCategoryId($this->getCategoryId());
			$settings->setIsAllItemsCategory($this->category === null);

			$visibleColumns = $this->getVisibleColumns();
			$editableVisibleColumns = array_filter(
				$this->getGridColumns(),
				fn(array $column) => isset($column['editable']) && in_array($column['id'], $visibleColumns, true)
			);

			$settings->setEditableFieldsWhitelist(array_column($editableVisibleColumns, 'id'));

			$this->panel = new Grid\Panel\Panel(
				new \Bitrix\Crm\Component\EntityList\Grid\Panel\Action\ItemDataProvider(
					$this->factory,
					$this->userPermissions,
					Container::getInstance()->getContext(),
					$settings
				),
			);
		}

		return $this->panel;
	}

	protected function prepareInterfaceToolbar(): array
	{
		// disable direct creation of smart documents from grid
		if (!CCrmOwnerType::IsDefined($this->parentEntityTypeId) || $this->entityTypeId === CCrmOwnerType::SmartDocument)
		{
			return [];
		}

		$parentItemIdentifier = $this->getParentItemIdentifier();
		$url = $this->router->getItemDetailUrl(
			$this->entityTypeId,
			0,
			null,
			$parentItemIdentifier,
		);

		$toolbar['id'] = $this->getGridId() . '_toolbar';

		if (!empty($this->arParams['ADD_EVENT_NAME']))
		{
			$analyticsBuilder = AddOpenEvent::createDefault($this->entityTypeId);
			$this->configureAnalyticsEventBuilder($analyticsBuilder);
			$analyticsBuilder->setElement(Dictionary::ELEMENT_CREATE_LINKED_ENTITY_BUTTON);
			$url = $analyticsBuilder->buildUri($url)->getUri();
		}

		$parentEntityTypeId = $parentItemIdentifier->getEntityTypeId();
		$parentEntityId = $parentItemIdentifier->getEntityId();

		$parentParams = [
			'parentTypeId' => $parentEntityTypeId,
			'parentId' => $parentEntityId,
		];

		if (
			CCrmOwnerType::SmartInvoice === $this->entityTypeId
			|| CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
		)
		{
			if ($parentEntityTypeId === CCrmOwnerType::Contact)
			{
				$parentParams['contact_id'] = $parentEntityId;
			}

			if ($parentEntityTypeId === CCrmOwnerType::Company)
			{
				$parentParams['company_id'] = $parentEntityId;
			}
		}

		$entityIdentity = CCrmOwnerType::ResolveName($this->entityTypeId);


		$addButtonText = (
			$this->entityTypeId === CCrmOwnerType::SmartInvoice
				? Loc::getMessage('CRM_ITEM_LIST_NEW_CHILDREN_INVOICE')
				: Loc::getMessage('CRM_ITEM_LIST_NEW_CHILDREN_ELEMENT')
		);
		$addButton = new Button([
			'text' => $addButtonText,
			'style' => AirButtonStyle::FILLED,
			'icon' => Buttons\Icon::ADD,
		]);

		$openAttributes = (new CreateByForm())->getOpenAttributes($this->entityTypeId, [
			'parentTypeId' => $parentEntityTypeId,
			'parentId' => $parentEntityId,
		]);
		if ($openAttributes)
		{
			// the form replaces the card here rather than joining it: both must not open on one click
			foreach ($openAttributes as $name => $value)
			{
				$addButton->addAttribute($name, $value);
			}

			Extension::load([CreateByForm::JS_EXTENSION]);
		}
		else
		{
			$addButton->bindEvent(
				'click',
				new JsCode("BX.CrmEntityManager.createEntity('" . $entityIdentity . "', { urlParams: " . Json::encode($parentParams) . ' })'),
			);
		}

		$relationCode = $parentEntityTypeId . '-' . $parentEntityId . '-' . $this->entityTypeId;
		$targetId = 'relation-button-' . $relationCode;

		$createRelatedSelectorJs = sprintf(
			"BX.Crm.Binder.Manager.Instance.createRelatedSelector('%s', '%s')?.show();",
			\CUtil::JSEscape('relation-' . $relationCode),
			\CUtil::JSEscape($targetId),
		);

		$linkButtonText = (
			$this->entityTypeId === CCrmOwnerType::SmartInvoice
				? Loc::getMessage('CRM_ITEM_LIST_LINK_CHILDREN_INVOICE')
				: Loc::getMessage('CRM_ITEM_LIST_LINK_CHILDREN_ELEMENT')
		);
		$linkButton = new Bitrix\UI\Buttons\Button([
			'text' => $linkButtonText,
			'onclick' => new JsCode($createRelatedSelectorJs),
			'style' => AirButtonStyle::OUTLINE,
		]);

		$linkButton->addAttribute('id', $targetId);

		$relationManager = Container::getInstance()->getRelationManager();
		$relationIdentifier = new RelationIdentifier($this->parentEntityTypeId, $this->entityTypeId);
		$relation = $relationManager->getRelation($relationIdentifier);

		if ($relation?->getSettings()->isConversion())
		{
			$addButton->addDataAttribute('role', 'add-new-item-button-' . $this->getGridId());
		}

		$toolbar['buttons'] = [$addButton];

		$unallowedEntityTypes = [
			\CCrmOwnerType::Contact,
			\CCrmOwnerType::Company,
			\CCrmOwnerType::Order,
		];
		if (!in_array($this->parentEntityTypeId, $unallowedEntityTypes, true))
		{
			$toolbar['buttons'] = [$addButton, $linkButton];
		}

		return $toolbar;
	}

	protected function getPageNavigation(): PageNavigation
	{
		$pageNavigation = new PageNavigation($this->getPageNavigationId());
		$pageNavigation->allowAllRecords(false)->setPageSize($this->getPageSize())->initFromUri();

		if (isset($this->request['grid_action']) && !empty($this->request->get('page')))
		{
			$pageNavigation->setCurrentPage($this->getPageFromRequest($this->request));
		}

		return $pageNavigation;
	}

	private function getPageFromRequest(\Bitrix\Main\Request|\Bitrix\Main\HttpRequest $request)
	{
		if (empty($request->get('page')) || (int)$request->get('page') === 0)
		{
			return 1;
		}
		$pageNum = (int)$request->get('page');

		if ($pageNum < 0)
		{
			//Backward mode
			$pageSize = $this->getPageSize();
			$offset = -($pageNum + 1);
			$factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($this->entityTypeId);
			$total = $factory->getItemsCountFilteredByPermissions($this->getListFilter());
			$pageNum = (int)(ceil($total / $pageSize)) - $offset;
			if ($pageNum <= 0)
			{
				$pageNum = 1;
			}
		}

		return $pageNum;
	}

	protected function getPageSize(): int
	{
		$navParams = $this->gridOptions->getNavParams([
			'nPageSize' => static::DEFAULT_PAGE_SIZE,
		]);

		return (int)$navParams['nPageSize'];
	}

	protected function getListFilter(): array
	{
		$filter = $this->getBindingFilter();

		if (!empty($filter) && !$this->isEmbedded())
		{
			return $filter;
		}

		$filterFields = $this->getDefaultFilterFields();
		$requestFilter = $this->withoutClosedSystemFieldConditions(
			$this->filterOptions->getFilter($filterFields)
		);
		$requestFilter = FieldsTransform\UserBasedField::breakDepartmentsToUsers(
			$requestFilter,
			$this->filter->getFields(),
		);

		$filter = $this->isEmbedded() ? $filter : [];
		$this->provider->prepareListFilter($filter, $requestFilter);
		$this->ufProvider->prepareListFilter($filter, $filterFields, $requestFilter);
		$this->applyBooleanUserFieldDefaultsToFilter($filter);

		foreach ($this->getClientAdditionalProviders() as $provider)
		{
			$provider->prepareListFilter($filter, $requestFilter);
		}
		foreach ($this->getClientUserFieldAdditionalProviders() as $provider)
		{
			$provider->prepareListFilter($filter, $filterFields, $requestFilter);
		}

		foreach ($requestFilter as $key => $item)
		{
			if (str_starts_with($key, 'ACTIVITY_FASTSEARCH_'))
			{
				$filter[$key] = $item;
			}
		}

		if($this->category)
		{
			$filter['=CATEGORY_ID'] = $this->category->getId();
		}

		if ($this->factory->isRecurringEnabled())
		{
			if ($this->isRecurring())
			{
				$filter['=IS_RECURRING'] = 'Y';
				$this->applyRecurringSubFilter($filter);
			}
			else
			{
				$filter['!=IS_RECURRING'] = 'Y';
			}
		}

		FieldsTransform\UserBasedField::applyTransformWrapper($filter);
		FieldsTransform\DateTimeField::applyTimezoneOffset($this->entityTypeId, $filter);

		// transform ACTIVITY_COUNTER|ACTIVITY_RESPONSIBLE_IDS filter to real filter params
		CCrmEntityHelper::applySubQueryBasedFiltersWrapper(
			$this->entityTypeId,
			$this->getGridId(),
			\Bitrix\Crm\Counter\EntityCounter::internalizeExtras($_REQUEST),
			$filter,
			null
		);

		return $filter;
	}

	protected function applyBooleanUserFieldDefaultsToFilter(array &$filter): void
	{
		if (
			$this->isExportMode()
			|| !\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
		)
		{
			return;
		}

		$fieldsCollection = $this->factory->getFieldsCollection();
		foreach (array_keys($filter) as $key)
		{
			if (!is_string($key))
			{
				continue;
			}

			$field = $fieldsCollection->getField($key);
			if (
				!$this->isSingleBooleanCheckboxUserField($field)
				|| !$this->getBooleanUserFieldDefaultValue($field)
			)
			{
				continue;
			}

			$filterValue = $this->normalizeBooleanFilterValue($filter[$key]);
			if ($filterValue === null)
			{
				continue;
			}

			unset($filter[$key]);
			if ($filterValue)
			{
				// CSQLWhere assigns one comparison callback per field, so separate strict value and NULL
				// conditions for the same field cannot be combined safely in one legacy filter.
				$filter[] = [
					'==' . $key => new \Bitrix\Main\DB\SqlExpression(
						'1 OR ?# IS NULL',
						$key,
					),
				];
			}
			else
			{
				$filter['==' . $key] = 0;
			}
		}
	}

	private function normalizeBooleanFilterValue(mixed $value): ?bool
	{
		if (in_array($value, [true, 1, '1', 'Y'], true))
		{
			return true;
		}
		if (in_array($value, [false, 0, '0', 'N'], true))
		{
			return false;
		}

		return null;
	}

	/**
	 * @return \Bitrix\Crm\Filter\ClientDataProvider[]
	 */
	protected function getClientAdditionalProviders(): array
	{
		return array_filter(
			$this->additionalProviders,
			static fn ($provider): bool => $provider instanceof \Bitrix\Crm\Filter\ClientDataProvider,
		);
	}

	/**
	 * @return \Bitrix\Crm\Filter\ClientUserFieldDataProvider[]
	 */
	protected function getClientUserFieldAdditionalProviders(): array
	{
		return array_filter(
			$this->additionalProviders,
			static fn ($provider): bool => $provider instanceof \Bitrix\Crm\Filter\ClientUserFieldDataProvider,
		);
	}

	protected function applyRecurringSubFilter(&$filter): void
	{
		$filterFieldNames = array_keys($filter);
		$recurringFilter = [
			'ENTITY_TYPE_ID' => $this->factory->getEntityTypeId(),
		];
		foreach ($filterFieldNames as $fieldName)
		{
			if (
				str_ends_with($fieldName, RecurringFieldEditorAdapter::RECURRING_ACTIVE)
				|| str_ends_with($fieldName, RecurringFieldEditorAdapter::RECURRING_COUNTER_REPEAT)
				|| str_ends_with($fieldName, RecurringFieldEditorAdapter::RECURRING_NEXT_EXECUTION)
				|| str_ends_with($fieldName, RecurringFieldEditorAdapter::RECURRING_START_DATE)
				|| str_ends_with($fieldName, RecurringFieldEditorAdapter::RECURRING_LIMIT_DATE)
				|| str_ends_with($fieldName, RecurringFieldEditorAdapter::RECURRING_LIMIT_REPEAT)
			)
			{
				$recurringFilterFieldName = str_replace('RECURRING_', '', $fieldName);
				$recurringFilter[$recurringFilterFieldName] = $filter[$fieldName];
				unset($filter[$fieldName]);
			}
		}

		if (!empty($recurringFilter))
		{
			$recurringQuery = RecurringTable::query()
				->setSelect(['ITEM_ID'])
				->setFilter($recurringFilter)
				->getQuery()
			;
			$filter[]['@ID'] = new SqlExpression($recurringQuery);
		}
	}

	protected function isRecurring(): bool
	{
		if (!$this->factory->isRecurringEnabled())
		{
			return false;
		}

		return ($this->arParams['isRecurring'] ?? false) === true;
	}

	protected function isGroupActionsEnabled(): bool
	{
		return ($this->arParams['enableGroupActions'] ?? false) === true;
	}

	protected function getBindingFilter(): ?array
	{
		if ($this->parentEntityId && $this->parentEntityTypeId)
		{
			$relationManager = Container::getInstance()->getRelationManager();
			$relation = $relationManager->getRelation(
				new RelationIdentifier(
					$this->parentEntityTypeId,
					$this->entityTypeId,
				)
			);
			if (!$relation)
			{
				return null;
			}
			$parentItemIdentifier = $this->getParentItemIdentifier();
			$childElements = array_unique($relation->getChildElements($parentItemIdentifier));

			$ids = [];
			foreach($childElements as $element)
			{
				if ($element->getEntityTypeId() === $this->entityTypeId)
				{
					$ids[$element->getEntityId()] = $element->getEntityId();
				}
			}

			return [
				'@ID' => $ids
			];
		}

		return null;
	}

	protected function getParentItemIdentifier(): ItemIdentifier
	{
		return new ItemIdentifier($this->parentEntityTypeId, $this->parentEntityId);
	}

	protected function isExportMode(): bool
	{
		return $this->exportType !== null;
	}

	protected function processExport(): array
	{
		if ($this->getErrors())
		{
			return ['ERROR' => implode('', $this->getErrorMessages())];
		}

		$listFilter = $this->getListFilter();
		if (!isset($this->arParams['STEXPORT_TOTAL_ITEMS']) || $this->arParams['STEXPORT_TOTAL_ITEMS'] <= 0)
		{
			$applied = $this->applyRelatedEntitiesFilter($listFilter, $this->factory->getEntityTypeId());
			$totalCount = $this->factory->getItemsCountFilteredByPermissions(
				$applied['filter'],
				$this->userPermissions->getUserId(),
				$this->userPermissions::OPERATION_EXPORT,
				$applied['runtime']
			);
			$lastExportedId = -1;
		}
		else
		{
			$totalCount = $this->arParams['STEXPORT_TOTAL_ITEMS'];
			$lastExportedId = $this->arParams['STEXPORT_LAST_EXPORTED_ID'];
			$listFilter['<ID'] = $lastExportedId;
		}

		$pageNavigation = new PageNavigation($this->getPageNavigationId());
		$pageNavigation
			->allowAllRecords(false)
			->setPageSize($this->arParams['STEXPORT_PAGE_SIZE'])
			->setCurrentPage(1)
		;

		$this->setTemplateName($this->exportType);

		$grid = $this->prepareGrid(
			$listFilter,
			$pageNavigation,
			['sort' => ['ID' => 'desc']]
		);

		$this->arResult['HEADERS'] = [];
		$columns = array_flip(array_column($grid['COLUMNS'], 'id'));
		foreach ($this->getVisibleColumns() as $columnId)
		{
			if (isset($columns[$columnId]))
			{
				$this->arResult['HEADERS'][] = $grid['COLUMNS'][$columns[$columnId]];
			}
		}
		$this->arResult['HEADERS'] = (new ItemMultifieldColumns($this->factory))
			->expandExportHeaders($this->arResult['HEADERS'])
		;
		$items = array_column($grid['ROWS'], 'columns');
		$this->arResult['ITEMS'] = $items;
		$exportMetadata = \Bitrix\Crm\Export\ListCellMetadata::forItem($this->factory);
		$this->arResult['EXPORT_CELL_METADATA'] = $exportMetadata;
		$this->arResult['EXPORT_MONEY_CONTEXTS'] = [];
		$exportFields = array_column($this->arResult['HEADERS'], 'id');
		foreach (array_values($grid['ROWS']) as $rowIndex => $row)
		{
			$this->arResult['EXPORT_MONEY_CONTEXTS'][$rowIndex] = $exportMetadata->getMoneyContexts(
				$row['data'],
				$exportFields,
			);
		}

		$lastExportedId = end($items)['ID'];

		$pageNumber = $this->arParams['PAGE_NUMBER'];
		$lastPageNumber = ceil((int) $totalCount / (int) $this->arParams['STEXPORT_PAGE_SIZE']);

		$this->arResult['FIRST_EXPORT_PAGE'] = $pageNumber <= 1;
		$this->arResult['LAST_EXPORT_PAGE'] = $pageNumber >= $lastPageNumber;
		$this->arResult['EXPORT_PRODUCT_FIELDS'] = $this->isExportProductFields;
		$this->includeComponentTemplate();

		return [
			'PROCESSED_ITEMS' => count($items),
			'LAST_EXPORTED_ID' => $lastExportedId ?? 0,
			'TOTAL_ITEMS' => $totalCount,
		];
	}

	protected function getSelect(): array
	{
		// Some columns use references to compile their display data
		$displayedFieldToDependenciesMap = [
			Item::FIELD_NAME_CONTACT_ID => [Item::FIELD_NAME_COMPANY, /* Item::FIELD_NAME_CONTACTS */],
			Item::FIELD_NAME_COMPANY_ID => [Item::FIELD_NAME_COMPANY],
			'CLIENT_INFO' => [Item::FIELD_NAME_CONTACT_ID, Item::FIELD_NAME_COMPANY_ID, Item::FIELD_NAME_COMPANY],
			Item::FIELD_NAME_MYCOMPANY_ID => [Item::FIELD_NAME_MYCOMPANY],
			'OPPORTUNITY_WITH_CURRENCY' => [Item::FIELD_NAME_OPPORTUNITY, Item::FIELD_NAME_CURRENCY_ID],
			// Item::FIELD_NAME_PRODUCTS . '.PRODUCT_ID' => [Item::FIELD_NAME_PRODUCTS],
			Item::FIELD_NAME_TITLE => [
				Item::FIELD_NAME_ID,
				Item\SmartInvoice::FIELD_NAME_ACCOUNT_NUMBER,
				Item\Quote::FIELD_NAME_BEGIN_DATE,
				Item\Quote::FIELD_NAME_NUMBER,
			],
		];

		$visibleColumns = $this->getVisibleColumns();
		$this->getClientFieldsPreparer()->prepareSelect($visibleColumns);

		$select = [];
		foreach ($visibleColumns as $columnName)
		{
			if ($this->factory->isFieldExists($columnName))
			{
				$select[] = $columnName;
			}
			elseif (isset($displayedFieldToDependenciesMap[$columnName]))
			{
				foreach ($displayedFieldToDependenciesMap[$columnName] as $dependencyField)
				{
					if ($this->factory->isFieldExists($dependencyField))
					{
						$select[] = $dependencyField;
					}
				}
			}
		}

		return array_unique($select);
	}

	protected function isColumnVisible(string $columnName): bool
	{
		return in_array($columnName, $this->getVisibleColumns(), true);
	}

	protected function getVisibleColumns(): array
	{
		if ($this->visibleColumns === null)
		{
			$this->visibleColumns = $this->gridOptions->getVisibleColumns();
			if (empty($this->visibleColumns))
			{
				$this->visibleColumns = array_filter(
					$this->getGridColumns(),
					static function($column) {
						return isset($column['default']) && $column['default'] === true;
					}
				);

				$this->visibleColumns = array_column($this->visibleColumns, 'id');
			}
			if ($this->factory instanceof \Bitrix\Crm\Service\Factory\Dynamic)
			{
				$personFields = [
					Item::FIELD_NAME_LAST_NAME,
					Item::FIELD_NAME_NAME,
					Item::FIELD_NAME_SECOND_NAME,
					Item::FIELD_NAME_HONORIFIC,
					Item::FIELD_NAME_BIRTHDATE,
				];
				$unavailablePersonFields = $this->factory->isPersonEnabled()
					? [Item::FIELD_NAME_BIRTHDAY_SORT]
					: [...$personFields, Item::FIELD_NAME_BIRTHDAY_SORT]
				;
				$this->visibleColumns = array_values(array_diff($this->visibleColumns, $unavailablePersonFields));
			}

			$activityBlockColumnIndex = array_search('ACTIVITY_BLOCK', $this->visibleColumns, true);
			if ($this->isExportMode() && $activityBlockColumnIndex !== false)
			{
				unset($this->visibleColumns[$activityBlockColumnIndex]);
			}
		}

		return $this->visibleColumns;
	}

	/**
	 * @param Item[] $list
	 *
	 * @return array
	 */
	protected function prepareGridRows(array $list): array
	{
		$result = [];
		if(count($list) > 0)
		{
			$this->webForms = Bitrix\Crm\WebForm\Manager::getListNamesEncoded();

			$isExportEventEnabled = HistorySettings::getCurrent()->isExportEventEnabled();
			$notAccessibleFields = $this->getNotAccessibleFieldNames();
			$itemsData = $listById = [];
			foreach($list as $item)
			{
				$itemData = $item->getData();
				$itemData = array_diff_key($itemData, $notAccessibleFields);
				$itemsData[$itemData['ID']] = $itemData;

				if ($isExportEventEnabled && $this->isExportMode())
				{
					$trackedObject = $this->factory->getTrackedObject($item);
					Container::getInstance()->getEventHistory()->registerExport($trackedObject);
				}
				$listById[$item->getId()] = $item;
			}
			$list = $listById;
			unset($listById);

			$this->getClientFieldsPreparer()->appendResult($itemsData);

			if ($this->isRecurring())
			{
				$this->appendRecurringData($itemsData, $list);
			}

			$displayOptions =
				(new Display\Options())
					->setMultipleFieldsDelimiter($this->isExportMode() ? ', ' : '<br />')
					->setGridId($this->getGridId())
					->setFilterFields($this->filterOptions->getFilter($this->getDefaultFilterFields()))
			;
			$restrictedItemIds = [];
			$itemIds = array_column($itemsData, 'ID');
			$itemsMutator = null;
			$restriction = RestrictionManager::getWebFormResultsRestriction();
			if (!$restriction->hasPermission())
			{
				$restriction->prepareDisplayOptions($this->entityTypeId, $itemIds, $displayOptions);
				$restrictedItemIds = $restriction->filterRestrictedItemIds(
					$this->entityTypeId,
					$itemIds
				);
				$restrictedItemIds = array_flip($restrictedItemIds);
				if (!empty($restrictedItemIds))
				{
					$itemsMutator = new ItemsMutator(array_merge(
						$displayOptions->getRestrictedFieldsToShow(),
						[]
					));
				}
			}
			$this->parents = Container::getInstance()->getParentFieldManager()->getParentFields(
				$itemIds,
				$this->getVisibleColumns(),
				$this->entityTypeId
			);
			$fieldsCollection = $this->factory->getFieldsCollection();
			$displayFields = $this->getDisplayFields($fieldsCollection);
			$displayItemsData = $this->prepareItemDataForDisplay($itemsData, $fieldsCollection);
			$display = (new Display($this->entityTypeId, $displayFields, $displayOptions));
			$displayValues = $display
				->setItems($displayItemsData)
				->getAllValues()
			;

			$multifieldColumns = new ItemMultifieldColumns($this->factory);
			$typeIds = $multifieldColumns->getVisibleTypeIds($this->getVisibleColumns());
			$multifieldValues = $this->isExportMode()
				? $multifieldColumns->prepareExportValues($itemIds, $typeIds)
				: $multifieldColumns->prepareGridValues($itemIds, $typeIds)
			;

			$itemColumns = $itemsData;
			foreach ($displayValues as $itemId => $itemDisplayValues)
			{
				foreach ($itemDisplayValues as $fieldId => $fieldValue)
				{
					if (isset($displayFields[$fieldId]) && $displayFields[$fieldId]->isUserField())
					{
						$itemColumns[$itemId][$fieldId] = $fieldValue;
					}
					else
					{
						$itemColumns[$itemId][$fieldId] = $displayFields[$fieldId]->wasRenderedAsHtml()
							? $fieldValue
							: htmlspecialcharsbx($fieldValue)
						;
					}
				}
			}
			$isLoadProducts = $this->isColumnVisible(Item::FIELD_NAME_PRODUCTS . '.PRODUCT_ID');
			$itemProducts = [];
			if ($isLoadProducts || $this->isExportProductFields)
			{
				foreach ($list as $item)
				{
					$itemProducts[$item->getId()] = [];
				}
				if (!empty($itemProducts))
				{
					$select = ['PRODUCT_NAME', 'OWNER_ID'];
					if ($this->isExportProductFields)
					{
						$select[] = 'PRICE';
						$select[] = 'QUANTITY';
					}
					$products = \Bitrix\Crm\ProductRowTable::getList([
						'select' => $select,
						'filter' => [
							'=OWNER_TYPE' => \CCrmOwnerTypeAbbr::ResolveByTypeID(
								$this->factory->getEntityTypeId()
							),
							'@OWNER_ID' => array_keys($itemProducts),
						],
					]);
					foreach ($products->fetchCollection() as $product)
					{
						$itemProducts[$product->getOwnerId()][] = $product;
					}
				}
			}

			if (!$this->isExportMode())
			{
				$entityBadges = new Bitrix\Crm\Kanban\EntityBadge($this->entityTypeId, $itemIds);
				$entityBadges->appendToEntityItems($list);
			}

			foreach($list as $item)
			{
				$itemId = $item->getId();
				$itemData = $itemsData[$itemId];
				$itemColumn = $itemColumns[$itemId];

				if (!$this->isExportMode())
				{
					$this->appendNearestActivityBlockToItem($item, $itemData, $itemColumn);
				}

				if (isset($restrictedItemIds[$itemId]))
				{
					$valueReplacer = $this->isExportMode()
						? $displayOptions->getRestrictedValueTextReplacer()
						: $displayOptions->getRestrictedValueHtmlReplacer()
					;
					$itemData = $itemsMutator->processItem($itemData, $valueReplacer);
					$itemColumn = $itemsMutator->processItem($itemColumn, $valueReplacer);
				}
				else
				{
					$this->appendParentColumns($item, $itemColumn);
					$this->appendOptionalColumns($item, $itemColumn, $display);
					$itemColumn = array_merge($itemColumn, $multifieldValues[$itemId] ?? []);
					if (!empty($itemProducts[$item->getId()]))
					{
						if ($this->isExportProductFields)
						{
							$itemColumn['EXPORT_PRODUCT_ROWS'] = [];
							foreach ($itemProducts[$item->getId()] as $product)
							{
								$itemColumn['EXPORT_PRODUCT_ROWS'][] = [
									'PRODUCT_NAME' => $product->getProductName(),
									'PRICE' => $product->getPrice(),
									'QUANTITY' => $product->getQuantity(),
								];
							}
							$itemColumn['EXPORT_CURRENCY_ID'] = (string)$item->getCurrencyId();
						}
						else
						{
							$itemColumn[Item::FIELD_NAME_PRODUCTS . '.PRODUCT_ID'] =
								$this->getProductsItemColumn($itemProducts[$item->getId()]);
						}
					}
				}

				if ($item->getBadges())
				{
					$itemColumn['TITLE'] .= Bitrix\Crm\Component\EntityList\BadgeBuilder::render($item->getBadges());
				}

				$result[] = [
					'id' => $itemId,
					'data' => $this->withoutUnavailableSystemFields(
						$this->prepareItemDataForEdit($itemData, $fieldsCollection),
					),
					'columns' => $this->withoutUnavailableSystemFields($itemColumn),
					'actions' => $this->getContextActions($item),
				];
			}
		}

		return $result;
	}

	/**
	 * @param array<int, array<string, mixed>> $rawItemsData
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function prepareItemDataForDisplay(array $rawItemsData, Field\Collection $fieldsCollection): array
	{
		if (
			$this->isExportMode()
			|| !\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId)
		)
		{
			return $rawItemsData;
		}

		foreach ($rawItemsData as $itemId => $itemData)
		{
			foreach ($itemData as $key => $value)
			{
				if ($value !== null || !is_string($key))
				{
					continue;
				}

				$field = $fieldsCollection->getField($key);
				if (!$this->isSingleBooleanCheckboxUserField($field))
				{
					continue;
				}

				$rawItemsData[$itemId][$key] = $this->getBooleanUserFieldDefaultValue($field);
			}
		}

		return $rawItemsData;
	}

	private function isSingleBooleanCheckboxUserField(?Field $field): bool
	{
		if (
			$field === null
			|| !$field->isUserField()
			|| $field->getType() !== Field::TYPE_BOOLEAN
		)
		{
			return false;
		}

		$userField = $field->getUserField();
		$settings = is_array($userField['SETTINGS'] ?? null) ? $userField['SETTINGS'] : [];
		$display = (string)($settings['DISPLAY'] ?? BooleanType::DISPLAY_CHECKBOX);

		return ($userField['USER_TYPE_ID'] ?? null) === BooleanType::USER_TYPE_ID
			&& ($userField['MULTIPLE'] ?? 'N') !== 'Y'
			&& !$field->isMultiple()
			&& $display === BooleanType::DISPLAY_CHECKBOX;
	}

	private function getBooleanUserFieldDefaultValue(Field $field): bool
	{
		$userField = $field->getUserField();
		$settings = is_array($userField['SETTINGS'] ?? null) ? $userField['SETTINGS'] : [];

		return (int)($settings['DEFAULT_VALUE'] ?? 0) === 1;
	}

	private function appendRecurringData(array &$itemColumns, array $list): void
	{
		$ids = array_map(static fn($item) => $item->getId(), $list);

		$recurringBroker = Container::getInstance()->getRecurringBroker($this->entityTypeId);
		$recurringData = $recurringBroker?->getBunchByIds($ids) ?? [];

		foreach ($recurringData as $recurringItem)
		{
			$itemId = $recurringItem->getItemId();
			$itemColumns[$itemId] = array_merge(
				$itemColumns[$itemId],
				[
					RecurringFieldEditorAdapter::RECURRING_ACTIVE => $recurringItem->getActive(),
					RecurringFieldEditorAdapter::RECURRING_COUNTER_REPEAT => $recurringItem->getCounterRepeat(),
					RecurringFieldEditorAdapter::RECURRING_NEXT_EXECUTION => $recurringItem->getNextExecution(),
					RecurringFieldEditorAdapter::RECURRING_START_DATE => $recurringItem->getStartDate(),
					RecurringFieldEditorAdapter::RECURRING_LIMIT_DATE => $recurringItem->getLimitDate(),
					RecurringFieldEditorAdapter::RECURRING_LIMIT_REPEAT => $recurringItem->getLimitRepeat(),
				],
			);
		}
	}

	/**
	 * @param Array<string, mixed> $rawItemData
	 *
	 * @return Array<string, mixed>
	 */
	private function prepareItemDataForEdit(array $rawItemData, Field\Collection $fieldsCollection): array
	{
		$result = [];

		foreach ($rawItemData as $key => $value)
		{
			$field = is_string($key) ? $fieldsCollection->getField($key) : null;
			if (
				is_bool($value)
				&& $field !== null
				&& $field->isUserField()
				&& $field->getType() === Field::TYPE_BOOLEAN
			)
			{
				$result[$key] = (int)$value;
			}
			elseif ($value instanceof \Bitrix\Main\Type\Date)
			{
				$result[$key] = (string)$value;
			}
			elseif ($this->isNumberFieldZero($value, $field))
			{
				// grid editor builds the input via BX.Dom.adjust, which drops an attribute when value == '',
				// and in JS 0 == '' is true, so a numeric zero would be shown as an empty field
				$result[$key] = '0';
			}
			else
			{
				$result[$key] = $value;
			}
		}

		return $result;
	}

	private function isNumberFieldZero(mixed $value, ?Field $field): bool
	{
		return
			(is_int($value) || is_float($value))
			&& $value == 0
			&& $field !== null
			&& in_array($field->getType(), [Field::TYPE_INTEGER, Field::TYPE_DOUBLE], true)
		;
	}

	private function appendNearestActivityBlockToItem(Item $item, array &$itemData, array &$itemColumn): void
	{
		if ($this->nearestActivityManager === null)
		{
			$this->nearestActivityManager = ManagerFactory::getInstance()->getManager($this->entityTypeId);
		}

		$itemData['EDIT'] = $this->userPermissions->item()->canUpdateItem($item);

		$this->nearestActivityAnalytics ??= $this->getAnalytics();

		$itemData = $this->nearestActivityManager
			->appendNearestActivityBlock([$itemData], true, $this->nearestActivityAnalytics)[0]
		;
		$rendered = $itemData['ACTIVITY_BLOCK']->render($this->getGridId());

		$itemColumn['ACTIVITY_BLOCK'] = $rendered;
	}

	protected function getContextActions(Item $item): array
	{
		$jsEventData = CUtil::PhpToJSObject([
			'entityTypeId' => $this->entityTypeId,
			'id' => $item->getId(),
			'gridId' => $this->getGridId(),
		]);

		$userPermissions = Container::getInstance()->getUserPermissions();

		$itemDetailUrl = $this->router->getItemDetailUrl($this->entityTypeId, $item->getId());
		$actions = [
			[
				'TEXT' => Loc::getMessage('CRM_COMMON_ACTION_SHOW'),
				'HREF' => $itemDetailUrl,
			],
		];
		if ($userPermissions->item()->canUpdateItem($item) && $itemDetailUrl)
		{
			$editUrl = clone $itemDetailUrl;
			$editUrl->addParams([
				'init_mode' => 'edit',
			]);
			$actions[] = [
				'TEXT' => Loc::getMessage('CRM_COMMON_ACTION_EDIT'),
				'HREF' => $editUrl,
			];
		}
		if ($userPermissions->item()->canCopyItem($item))
		{
			$analyticsEventBuilder = CopyOpenEvent::createDefault($this->entityTypeId);
			$this->configureAnalyticsEventBuilder($analyticsEventBuilder);
			$analyticsEventBuilder->setElement(Dictionary::ELEMENT_GRID_ROW_CONTEXT_MENU);

			$copyUrlParams = [
				'copy' => '1',
			];

			$parentEntityTypeId = (int)($this->arParams['parentEntityTypeId'] ?? 0);
			$parentEntityId = (int)($this->arParams['parentEntityId'] ?? 0);
			if ($parentEntityId > 0 && CCrmOwnerType::IsDefined($parentEntityTypeId))
			{
				$copyUrlParams['parentTypeId'] = $parentEntityTypeId;
				$copyUrlParams['parentId'] = $parentEntityId;
			}

			$copyUrl = clone $itemDetailUrl;
			$copyUrl->addParams($copyUrlParams);

			$actions[] = [
				'TEXT' => Loc::getMessage('CRM_COMMON_ACTION_COPY'),
				'HREF' => $analyticsEventBuilder->buildUri($copyUrl),
			];
		}
		if ($userPermissions->item()->canDeleteItem($item))
		{
			$actions[] = [
				'TEXT' => Loc::getMessage('CRM_COMMON_ACTION_DELETE'),
				'ONCLICK' => "BX.Event.EventEmitter.emit('BX.Crm.ItemListComponent:onClickDelete', {$jsEventData})",
			];
		}

		return array_merge($actions, Integration\Intranet\BindingMenu::getGridContextActions($this->entityTypeId));
	}

	/**
	 * @return Display\Field[]
	 */
	protected function getDisplayFields(?Field\Collection $fieldsCollection = null): array
	{
		$displayFields = [];

		$fieldsCollection ??= $this->factory->getFieldsCollection();

		$visibleColumns = $this->getVisibleColumns();
		if (in_array('CLIENT_INFO', $visibleColumns, true))
		{
			$visibleColumns[] = Item::FIELD_NAME_CONTACT_ID;
			$visibleColumns[] = Item::FIELD_NAME_COMPANY_ID;
		}

		$context = ($this->isExportMode() ? Display\Field::EXPORT_CONTEXT : Display\Field::GRID_CONTEXT);
		foreach ($visibleColumns as $fieldName)
		{
			$baseField = null;
			if ($this->isRecurring() && str_starts_with($fieldName, 'RECURRING_'))
			{
				$baseField = $this->createRecurringField($fieldName);
			}

			if ($baseField === null)
			{
				$baseField = $fieldsCollection->getField($fieldName);
			}

			if ($baseField)
			{
				if ($baseField->isUserField())
				{
					$displayField = Display\Field::createFromUserField($baseField->getName(), $baseField->getUserField());
				}
				else
				{
					$displayField = Display\Field::createFromBaseField($baseField->getName(), $baseField->toArray());

					if ($fieldName === Item::FIELD_NAME_OBSERVERS)
					{
						$displayField->setIsMultiple(true);
					}
				}

				$displayFields[$baseField->getName()] = $displayField;
			}
		}

		$displayFields = array_merge(
			$displayFields,
			$this->getClientFieldsPreparer()->getDisplayFields(),
		);

		foreach ($displayFields as $displayField)
		{
			$displayField->setContext($context);
		}

		return $displayFields;
	}

	private function createRecurringField(string $fieldName): ?Field
	{
		$recurringFields = RecurringTable::getFieldsInfo();

		$recurringFieldName = str_replace('RECURRING_', '', $fieldName);
		if (isset($recurringFields[$recurringFieldName]))
		{
			return new Field($fieldName, $recurringFields[$recurringFieldName]);
		}

		return null;
	}

	//todo move rendering of all fields to Display (even these fields that don't exist in reality)
	protected function appendOptionalColumns(Item $item, array &$columns, Display $display): void
	{
		if ($this->factory->isClientEnabled())
		{
			if (
				!empty($columns[Item::FIELD_NAME_COMPANY_ID])
				|| !empty($columns[Item::FIELD_NAME_CONTACT_ID])
			)
			{
				/** redraw the values so that the ids do not overlap @see \Bitrix\Crm\ItemMiniCard\Builder\MiniCardHtmlBuilder  */
				$values = $display->processValuesForFields(
					[$item->getId() => $item],
					[Item::FIELD_NAME_CONTACT_ID, Item::FIELD_NAME_COMPANY_ID],
				);
				$values = $values[$item->getId()] ?? [];

				if (!empty($values[Item::FIELD_NAME_CONTACT_ID]))
				{
					$columns['CLIENT_INFO'] = $values[Item::FIELD_NAME_CONTACT_ID];
				}
				elseif (!empty($values[Item::FIELD_NAME_COMPANY_ID]))
				{
					$columns['CLIENT_INFO'] = $values[Item::FIELD_NAME_COMPANY_ID];
				}
			}
		}

		if ($this->factory->isLinkWithProductsEnabled())
		{
			if ($this->isColumnVisible('OPPORTUNITY_WITH_CURRENCY'))
			{
				$columns['OPPORTUNITY_WITH_CURRENCY'] = Bitrix\Crm\Format\Money::format(
					(float)$item->getOpportunity(),
					(string)$item->getCurrencyId()
				);
			}
		}

		// if ($this->factory->isCrmTrackingEnabled())
		// {
		// 	if ($this->isColumnVisible(\Bitrix\Crm\Tracking\UI\Grid::COLUMN_TRACKING_PATH))
		// 	{
		// 		\Bitrix\Crm\Tracking\UI\Grid::appendRows($this->factory->getEntityTypeId(), $item->getId(), $columns);
		// 	}
		//
		// 	$utmColumns = UtmTable::getCodeList();
		// 	if (array_intersect($this->getVisibleColumns(), $utmColumns))
		// 	{
		// 		/** @noinspection AdditionOperationOnArraysInspection */
		// 		$columns += $item->getUtm();
		// 	}
		// }

		if ($this->factory->isStagesEnabled())
		{
			$userPermissions = Container::getInstance()->getUserPermissions();
			$isReadOnly = !$userPermissions->item()->canUpdateItem($item);
			if ($this->isColumnVisible(Item::FIELD_NAME_STAGE_ID))
			{
				if ($this->isExportMode())
				{
					$stage = $this->factory->getStage($item->get(Item::FIELD_NAME_STAGE_ID));
					$columns[Item::FIELD_NAME_STAGE_ID] = $stage ? htmlspecialcharsbx($stage->getName()) : null;
				}
				else
				{
					$stageRender = CCrmViewHelper::RenderItemStageControl(
						[
							'ENTITY_ID' => $item->getId(),
							'ENTITY_TYPE_ID' => $item->getEntityTypeId(),
							'ENTITY_TITLE' => $item->getTitle(),
							'CATEGORY_ID' => $item->getCategoryId(),
							'CURRENT_ID' => $item->getStageId(),
							'SERVICE_URL' => 'crm.controller.item.update',
							'READ_ONLY' => $isReadOnly,
						]
					);

					$columns[Item::FIELD_NAME_STAGE_ID] = $stageRender;
				}
			}
			if ($this->isColumnVisible(Item::FIELD_NAME_PREVIOUS_STAGE_ID))
			{
				$stage = $this->factory->getStage($item->get(Item::FIELD_NAME_PREVIOUS_STAGE_ID));
				$columns[Item::FIELD_NAME_PREVIOUS_STAGE_ID] = $stage ? htmlspecialcharsbx($stage->getName()) : null;
			}
		}

		if ($this->factory->isCategoriesEnabled())
		{
			if ($this->isColumnVisible(Item::FIELD_NAME_CATEGORY_ID))
			{
				$columns[Item::FIELD_NAME_CATEGORY_ID] = htmlspecialcharsbx(
					$this->factory->getFieldValueCaption(Item::FIELD_NAME_CATEGORY_ID, $item->getCategoryId())
				);
			}
		}

		if ($this->isColumnVisible(Item::FIELD_NAME_TITLE) && !$this->isExportMode())
		{
			$detailUrl = htmlspecialcharsbx($this->router->getItemDetailUrl($this->entityTypeId, $item->getId()));
			$columns[Item::FIELD_NAME_TITLE] = '<a href="'.$detailUrl.'">'.htmlspecialcharsbx($item->getHeading()).'</a>';
		}

		(new LastCommunicationTimeFormatter())->formatDetailDate($columns);
	}

	protected function appendParentColumns(Item $item, array &$columns): void
	{
		$isExport = $this->isExportMode();

		if (isset($this->parents[$item->getId()]))
		{
			foreach ($this->parents[$item->getId()] as $parentEntityTypeId => $parent)
			{
				$columns[$parent['code']] = $isExport
					? $parent['title']
					: $parent['miniCard'];
			}
		}
	}

	protected function getProductsItemColumn(array $products): string
	{
		$productNames = [];
		foreach ($products as $product)
		{
			$productNames[] = htmlspecialcharsbx($product->getProductName());
		}

		return implode(', ', $productNames);
	}

	protected function getTitle(): string
	{
		if ($this->isRecurring())
		{
			return Manager::getEntityListTitle($this->entityTypeId) ?? '';
		}

		return $this->kanbanEntity->getTitle();
	}

	protected function getToolbarCategories(array $categories): array
	{
		$menu = parent::getToolbarCategories($categories);
		array_unshift(
			$menu,
			[
				'id' => 'toolbar-category-all',
				'text' => Loc::getMessage('CRM_TYPE_TOOLBAR_ALL_ITEMS'),
				'href' => $this->getListUrl(0),
			]
		);

		return $menu;
	}

	protected function prepareOrderAndRuntime(?array $order): array
	{
		$order = $this->withoutClosedSystemFieldKeys((array)$order);
		$result = [
			'order' => [],
			'runtime' => [],
		];

		foreach ($order as $field => $direction)
		{
			$direction = mb_strtolower($direction);
			if ($direction !== 'asc' && $direction !== 'desc')
			{
				continue;
			}

			if ($field === self::NEAREST_ACTIVITY_SORT_FIELD)
			{
				if (!$this->isNearestActivitySortEnabled())
				{
					continue;
				}

				$result['order'][self::ACTIVITY_USER_SORT_FIELD] = 'desc';
				$result['order'][self::ACTIVITY_DEADLINE_SORT_FIELD] = $direction;
				$result['order'][Item::FIELD_NAME_ID] = $direction;
				$result['runtime'] = $this->getNearestActivitySortRuntimeFields();

				continue;
			}

			if ($this->factory->isFieldExists($field))
			{
				$result['order'][$field] = $direction;
			}
			elseif ($this->getClientFieldsPreparer()->isFieldExists($field))
			{
				$normalizedField = $this->getClientFieldsPreparer()->normalizeField($field);
				$result['order'][$normalizedField] = $direction;
			}
		}

		return $result;
	}

	private function isNearestActivitySortEnabled(): bool
	{
		return $this->factory->isCountersEnabled()
			&& !RestrictionManager::getActivityFieldRestriction()->isExceeded()
		;
	}

	private function getNearestActivitySortRuntimeFields(): array
	{
		$userIds = [0];
		$userId = (int)$this->userPermissions->getUserId();
		if ($userId > 0)
		{
			$userIds[] = $userId;
		}

		if (!$this->isUncompletedActivityReadModelReady())
		{
			return $this->getNearestActivitySortRuntimeFieldsFromUserActivity($userIds);
		}

		return $this->getNearestActivitySortRuntimeFieldsFromUncompletedActivity($userIds);
	}

	private function isUncompletedActivityReadModelReady(): bool
	{
		return Option::get('crm', 'enable_entity_uncompleted_act', 'Y') === 'Y'
			&& Option::get('crm', 'enable_any_incoming_act', 'Y') === 'Y'
		;
	}

	private function getNearestActivitySortRuntimeFieldsFromUncompletedActivity(array $userIds): array
	{
		$tableName = EntityUncompletedActivityTable::getTableName();
		$entityTypeId = (int)$this->factory->getEntityTypeId();
		$userIdsSql = implode(',', $userIds);
		$whereSql = "EUA.ENTITY_ID = %s AND EUA.ENTITY_TYPE_ID = {$entityTypeId} AND EUA.RESPONSIBLE_ID IN ({$userIdsSql})";
		$noDeadline = Application::getConnection()->getSqlHelper()->getCharToDateFunction('1970-01-01 00:00:00');

		return [
			new ExpressionField(
				self::ACTIVITY_USER_SORT_FIELD,
				"COALESCE((SELECT MAX(CASE WHEN EUA.RESPONSIBLE_ID > 0 THEN 1 WHEN EUA.RESPONSIBLE_ID = 0 THEN 0 END) FROM {$tableName} EUA WHERE {$whereSql}), -1)",
				Item::FIELD_NAME_ID,
			),
			new ExpressionField(
				self::ACTIVITY_DEADLINE_SORT_FIELD,
				"COALESCE((SELECT COALESCE(MIN(CASE WHEN EUA.RESPONSIBLE_ID > 0 THEN EUA.MIN_DEADLINE END), MIN(CASE WHEN EUA.RESPONSIBLE_ID = 0 THEN EUA.MIN_DEADLINE END)) FROM {$tableName} EUA WHERE {$whereSql}), {$noDeadline})",
				Item::FIELD_NAME_ID,
			),
		];
	}

	private function getNearestActivitySortRuntimeFieldsFromUserActivity(array $userIds): array
	{
		$tableName = UserActivityTable::getTableName();
		$entityTypeId = (int)$this->factory->getEntityTypeId();
		$userIdsSql = implode(',', $userIds);
		$whereSql = "UA.USER_ID IN ({$userIdsSql}) AND UA.OWNER_ID = %s AND UA.OWNER_TYPE_ID = {$entityTypeId}";

		return [
			new ExpressionField(
				self::ACTIVITY_USER_SORT_FIELD,
				"COALESCE((SELECT MAX(UA.USER_ID) FROM {$tableName} UA WHERE {$whereSql}), -1)",
				Item::FIELD_NAME_ID,
			),
			new ExpressionField(
				self::ACTIVITY_DEADLINE_SORT_FIELD,
				"COALESCE((SELECT MAX(UA.SORT) FROM {$tableName} UA WHERE {$whereSql}), '')",
				Item::FIELD_NAME_ID,
			),
		];
	}

	protected function validateOrder(?array $order): array
	{
		return $this->prepareOrderAndRuntime($order)['order'];
	}

	protected function getListViewType(): string
	{
		return Router::LIST_VIEW_LIST;
	}

	protected function configureAnalyticsEventBuilder(Integration\Analytics\Builder\AbstractBuilder $builder): void
	{
		parent::configureAnalyticsEventBuilder($builder);

		if (!$this->isEmbedded())
		{
			$builder->setSubSection(Dictionary::SUB_SECTION_LIST);
		}
	}

	protected function getToolbarSettingsItems(): array
	{
		$settingsItems = parent::getToolbarSettingsItems();

		if ($this->isRecurring())
		{
			return $settingsItems;
		}

		$permissions = Container::getInstance()->getUserPermissions();

		$categoryId = $this->getCategoryId();
		if (
			is_null($categoryId)
				? $permissions->entityType()->canExportItems($this->entityTypeId)
				: $permissions->entityType()->canExportItemsInCategory($this->entityTypeId, $categoryId)
		)
		{
			$settingsItems[] = ['delimiter' => true];

			$importItem = (new ImportItem($this->entityTypeId))
				->setCategoryId($this->category?->getId())
			;

			if ($importItem->canShow())
			{
				$settingsItems[] = $importItem->toArray();
			}

			$settingsItems[] = [
				'text' => Loc::getMessage('CRM_TYPE_ITEM_EXPORT_CSV'),
				'href' => '',
				'onclick' => new Buttons\JsCode("BX.Crm.Router.Instance.closeSettingsMenu();BX.Event.EventEmitter.emit('BX.Crm.ItemListComponent:onStartExportCsv');"),
			];
			$settingsItems[] = [
				'text' => Loc::getMessage('CRM_TYPE_ITEM_EXPORT_EXCEL'),
				'href' => '',
				'onclick' => new Buttons\JsCode("BX.Crm.Router.Instance.closeSettingsMenu();BX.Event.EventEmitter.emit('BX.Crm.ItemListComponent:onStartExportExcel');",
				),
			];
		}

		return $settingsItems;
	}

	private function signParams(array $params): string
	{
		return (new Signer())->sign(Json::encode($params), self::SIGNED_PARAMS_SALT);
	}

	private function unsignParams(string $signedParams): array
	{
		$eventParams = (new Signer())->unsign($signedParams, self::SIGNED_PARAMS_SALT);

		return Json::decode($eventParams);
	}
}
