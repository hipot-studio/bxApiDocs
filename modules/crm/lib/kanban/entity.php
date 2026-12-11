<?php

namespace Bitrix\Crm\Kanban;

use Bitrix\Crm\Activity\TodoPingSettingsProvider;
use Bitrix\Crm\Attribute\FieldAttributeManager;
use Bitrix\Crm\Automation;
use Bitrix\Crm\Component\EntityDetails\BaseComponent;
use Bitrix\Crm\Component\EntityList\ClientDataProvider;
use Bitrix\Crm\Component\EntityList\ClientDataProvider\KanbanDataProvider;
use Bitrix\Crm\Component\EntityList\FieldRestrictionManager;
use Bitrix\Crm\Component\EntityList\FieldRestrictionManagerTypes;
use Bitrix\Crm\Component\EntityList\GridId;
use Bitrix\Crm\Counter\EntityCounter;
use Bitrix\Crm\Entity\EntityEditorConfigScope;
use Bitrix\Crm\EO_Status;
use Bitrix\Crm\Exclusion;
use Bitrix\Crm\Filter;
use Bitrix\Crm\Integration\BizProc\Starter\CrmStarter;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\DocumentDto;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\RunDataDto;
use Bitrix\Crm\Item;
use Bitrix\Crm\Kanban\Helper\ClientFieldsPreparer;
use Bitrix\Crm\Observer\Entity\ObserverTable;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Service;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display\Field;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\Statistics\StatisticEntryManager;
use Bitrix\Crm\StatusTable;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\ListRequestSanitizer;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Filter\DataProvider;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\Filter\FieldAdapter;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\UI\Form\EntityEditorConfiguration;

abstract class Entity
{
	private array $filterOptionsFields = [];

	protected const OPTION_CATEGORY = 'crm';
	protected const EDITOR_CONFIG_PREFIX = 'quick_editor_v6_';
	protected const EDITOR_CONFIGURATION_CATEGORY = 'crm.entity.editor';
	protected const OPTION_NAME_VIEW_FIELDS_PREFIX = 'kanban_select_more_v4_';
	protected const OPTION_NAME_EDIT_FIELDS_PREFIX = 'kanban_edit_more_v4_';
	protected const OPTION_NAME_CURRENT_SORT_PREFIX = 'kanban_current_sort_';
	public const VIEW_TYPE_VIEW = 'view';
	public const VIEW_TYPE_EDIT = 'edit';

	protected $canEditCommonSettings = false;
	protected $filter;
	protected $categoryId = 0;
	protected ?string $customSectionCode = null;
	protected $itemLastId;
	protected $entityEditorConfiguration;
	protected $userFields;
	protected $loadedItems = [];
	protected $displayedFields;
	protected $dateFormatter;
	protected FieldRestrictionManager $fieldRestrictionManager;

	/** @var Service\Factory */
	protected $factory;

	protected $dateFormats = [
		'short' => [
			'en' => 'F j',
			'de' => 'j. F',
			'ru' => 'j F',
		],
		'full' => [
			'en' => 'F j, Y',
			'de' => 'j. F Y',
			'ru' => 'j F Y',
		],
	];

	protected static array $instances = [];
	protected static array $gridIdInstances = [];

	protected const PATH_MARKERS = [
		'#lead_id#',
		'#contact_id#',
		'#company_id#',
		'#deal_id#',
		'#quote_id#',
		'#invoice_id#',
	];

	protected ?ClientFieldsPreparer $clientFieldsPreparer = null;
	/** @var $contactDataProvider KanbanDataProvider */
	protected $contactDataProvider;
	/** @var $companyDataProvider KanbanDataProvider */
	protected $companyDataProvider;

	protected UserPermissions $userPermissions;
	protected bool $isRecurring = false;
	protected bool $isFilterOnlyItems = false;

	public function __construct()
	{
		Service\Container::getInstance()->getLocalization()->loadMessages();
		$this->dateFormatter = new \Bitrix\Crm\Format\Date();
		$this->fieldRestrictionManager = new FieldRestrictionManager(
			FieldRestrictionManager::MODE_KANBAN,
			[FieldRestrictionManagerTypes::ACTIVITY]
		);

		$this->initFactory();
		$this->userPermissions = Container::getInstance()->getUserPermissions();
	}

	public function initFactory(): void
	{
		$this->initFactoryByEntityTypeId($this->getTypeId());
	}

	public function initFactoryByEntityTypeId(int $entityTypeId): self
	{
		$this->factory = Container::getInstance()->getFactory($entityTypeId);

		return $this;
	}

	public function setFactory(Service\Factory $factory): self
	{
		$this->factory = $factory;

		return $this;
	}

	/**
	 * Mark that current user can or not edit common settings.
	 *
	 * @param bool $canEditCommonSettings
	 * @return $this
	 */
	public function setCanEditCommonSettings(bool $canEditCommonSettings): self
	{
		$this->canEditCommonSettings = $canEditCommonSettings;

		return $this;
	}

	/**
	 * Set current category id to work with.
	 *
	 * @param int $categoryId
	 * @return $this
	 */
	public function setCategoryId(int $categoryId): Entity
	{
		if ($categoryId !== (int)$this->categoryId)
		{
			$this->forgetTheStateOfThePipeline();
		}

		$this->categoryId = $categoryId;

		return $this;
	}

	/**
	 * One instance serves every pipeline of a request - it is kept by the entity type and the view mode -
	 * so what it assembled for one pipeline must not answer for the next: the set of the fields of a tile
	 * and the filter are cut by the rules of the pipeline (TPL-60), and the fields of the user are asked
	 * again with them.
	 */
	private function forgetTheStateOfThePipeline(): void
	{
		$this->displayedFields = null;
		$this->filter = null;
		$this->filterOptionsFields = [];
		$this->userFields = null;
	}

	/**
	 * Get current category id.
	 *
	 * @return int
	 */
	public function getCategoryId(): int
	{
		return $this->categoryId;
	}

	public function isCustomSectionSupported(): bool
	{
		return false;
	}

	public function setCustomSectionCode(?string $customSectionCode): void
	{
		$this->customSectionCode = $customSectionCode;
	}

	public function getCustomSectionCode(): ?string
	{
		return $this->customSectionCode;
	}

	/**
	 * Get string identifier of the entity.
	 *
	 * @return string
	 */
	abstract public function getTypeName(): string;

	/**
	 * Get ENTITY_ID identifier to StatusTable.
	 *
	 * @return null|string
	 */
	public function getStatusEntityId(): ?string
	{
		return $this->factory->getStagesEntityId($this->getCategoryId());
	}

	public function getStagesList(): array
	{
		$statusEntityId = $this->getStatusEntityId();
		if ($statusEntityId === null)
		{
			return [];
		}

		return StatusTable::getStatusesByEntityId($statusEntityId);
	}

	/**
	 * Get initial fields to select items
	 *
	 * @return array
	 */
	abstract public function getItemsSelectPreset(): array;

	/**
	 * Get integer identifier of the entity.
	 *
	 * @return int
	 */
	public function getTypeId(): int
	{
		return \CCrmOwnerType::ResolveID($this->getTypeName());
	}

	public function getTitle(): string
	{
		$message = Loc::getMessage('CRM_KANBAN_TITLE2_' . $this->getTypeName() . '_MSGVER_1');

		return $message ? $message : Loc::getMessage('CRM_KANBAN_TITLE2_' . $this->getTypeName());
	}

	public function getConfigurationPlacementUrlCode(): string
	{
		return 'crm_'.mb_strtolower($this->getTypeName());
	}

	public function getGridId(): string
	{
		$gridId = $this->getGridIdInstance($this->getTypeId());
		if($this->factory && $this->factory->isCategoriesSupported())
		{
			return $gridId->getValueForCategory($this->getCategoryId());
		}

		return $gridId->getValue();
	}

	protected function getGridIdInstance(int $typeId): GridId
	{
		if (!isset(static::$gridIdInstances[$typeId]))
		{
			static::$gridIdInstances[$typeId] = new \Bitrix\Crm\Component\EntityList\GridId($typeId);
		}

		return static::$gridIdInstances[$typeId];
	}

	public function setGridIdInstance(GridId $gridId, int $typeId): self
	{
		static::$gridIdInstances[$typeId] = $gridId;

		return $this;
	}

	public function getFilterPresets(): array
	{
		return [];
	}

	/**
	 * Return true if this entity supports kanban at all.
	 *
	 * @return bool
	 */
	public function isKanbanSupported(): bool
	{
		return true;
	}

	/**
	 * Return true if this entity supports categories
	 *
	 * @return bool
	 */
	public function isCategoriesSupported(): bool
	{
		return $this->factory->isCategoriesSupported();
	}

	/**
	 * Return true if this entity can show elements from all categories
	 *
	 * @return bool
	 */
	public function canUseAllCategories(): bool
	{
		return false;
	}

	/**
	 * Returns true if this entity supports rest placement to kanban.
	 *
	 * @return bool
	 */
	public function isRestPlacementSupported(): bool
	{
		return false;
	}

	/**
	 * Returns true if this entity supports custom field for price.
	 *
	 * @return bool
	 */
	public function isCustomPriceFieldsSupported(): bool
	{
		return true;
	}

	/**
	 * Returns true if this entity supports a total sum in the kanban columns.
	 *
	 * @return bool
	 */
	public function isTotalPriceSupported(): bool
	{
		return true;
	}

	/**
	 * Returns true if this entity supports quick inline editor in the kanban.
	 *
	 * @return bool
	 */
	public function isInlineEditorSupported(): bool
	{
		return true;
	}

	private function isRestartAutomationSupported(): bool
	{
		return $this->factory?->isAutomationEnabled() && Automation\Factory::isAutomationRunnable($this->getTypeId());
	}

	public function isContactCenterSupported(): bool
	{
		return false;
	}

	/**
	 * Returns true if this entity has entity links in the filter.
	 *
	 * @return bool
	 */
	public function isEntitiesLinksInFilterSupported(): bool
	{
		return false;
	}

	/**
	 * Returns true if this entity has overdue field in the filter.
	 *
	 * @return bool
	 */
	public function isOverdueFilterSupported(): bool
	{
		return $this->getCloseDateFieldName() !== null;
	}

	/**
	 * Returns field name of the close date.
	 *
	 * @return string|null
	 */
	public function getCloseDateFieldName(): ?string
	{
		return null;
	}

	/**
	 * Returns true if this entity has counters field in the filter.
	 *
	 * @return bool
	 */
	public function isActivityCountersFilterSupported(): bool
	{
		return $this->factory && $this->factory->isCountersEnabled();
	}

	/**
	 * Returns true if this entity supports recurring.
	 *
	 * @return bool
	 */
	public function isRecurringSupported(): bool
	{
		return false;
	}

	/**
	 * Returns true if this entity has own multi fields.
	 *
	 * @return bool
	 */
	public function hasOwnMultiFields(): bool
	{
		return $this->getOwnMultiFieldsClientType() !== null;
	}

	/**
	 * Returns true if this entity supports clients fields.
	 *
	 * @return bool
	 */
	public function hasClientFields(): bool
	{
		return true;
	}

	/**
	 * Returns true if this entity has counters.
	 *
	 * @return bool
	 */
	public function isActivityCountersSupported(): bool
	{
		return $this->factory->isCountersEnabled();
	}

	/**
	 * Returns true if this entity supports exclusion.
	 *
	 * @return bool
	 */
	public function isExclusionSupported(): bool
	{
		return false;
	}

	/**
	 * Returns true if item of this entity should be deleted after exclusion.
	 *
	 * @return bool
	 */
	public function isDeleteAfterExclusion(): bool
	{
		return false;
	}

	/**
	 * Returns true if automation should be started after updating items of this entity.
	 *
	 * @return bool
	 */
	public function isNeedToRunAutomation(): bool
	{
		return false;
	}

	/**
	 * Returns type of this entity for multi fields
	 *
	 * @return string|null
	 */
	public function getOwnMultiFieldsClientType(): ?string
	{
		return null;
	}

	/**
	 * Returns string identifier for
	 *
	 * @return string
	 */
	public function getEditorConfigId(): string
	{
		return static::EDITOR_CONFIG_PREFIX.
			mb_strtolower($this->getTypeName()) . '_' .
			$this->categoryId;
	}

	/**
	 * Returns true if items of this entity has "OPENED" field.
	 *
	 * @return bool
	 */
	public function hasOpenedField(): bool
	{
		return true;
	}

	protected function getEntityEditorConfiguration(): EntityEditorConfiguration
	{
		if(!$this->entityEditorConfiguration)
		{
			$this->entityEditorConfiguration = new EntityEditorConfiguration(static::EDITOR_CONFIGURATION_CATEGORY);
		}

		return $this->entityEditorConfiguration;
	}

	/**
	 * Returns true if scope of current editor configuration is common.
	 *
	 * @return bool
	 */
	public function isEditorConfigScopeCommon(): bool
	{
		$scope = $this->getEntityEditorConfiguration()->getScope($this->getEditorConfigId());
		if(!$scope)
		{
			return true;
		}

		return ($scope === EntityEditorConfigScope::COMMON);
	}

	protected function getAdditionalSelectFieldsOptionName(bool $isAddCommonSuffix = false): string
	{
		return static::OPTION_NAME_VIEW_FIELDS_PREFIX.
			mb_strtolower($this->getTypeName()) . '_' . $this->categoryId .
			($isAddCommonSuffix && $this->isEditorConfigScopeCommon() ? '_common' : '');
	}

	protected function getAdditionalEditFieldsOptionName(bool $isAddCommonSuffix = false): string
	{
		return static::OPTION_NAME_EDIT_FIELDS_PREFIX.
			mb_strtolower($this->getTypeName()) . '_' . $this->categoryId .
			($isAddCommonSuffix && $this->isEditorConfigScopeCommon() ? '_common' : '');
	}

	/**
	 * Clears settings of current user additional fields for view in kanban card.
	 */
	public function removeUserAdditionalSelectFields(): void
	{
		\CUserOptions::deleteOptionsByName(static::OPTION_CATEGORY, $this->getAdditionalSelectFieldsOptionName());
	}

	/**
	 * Resets settings of additional fields for view in kanban card.
	 *
	 * @param bool $canEditCommon
	 * @return array|string[]
	 */
	public function resetAdditionalSelectFields(bool $canEditCommon): array
	{
		// Cut by the author of the reset: the board is built from this very set right after it, and the
		// common set is written for everybody.
		$fields = $this->withoutClosedFields($this->getDefaultAdditionalSelectFields());

		$isCommon = $this->isEditorConfigScopeCommon() && $canEditCommon;

		\CUserOptions::setOption(static::OPTION_CATEGORY, $this->getAdditionalSelectFieldsOptionName($isCommon), $fields, $isCommon);

		return $fields;
	}

	protected function getAdditionalSelectFieldsFromOptions(): ?array
	{
		$isAddCommonSuffix = $this->canEditCommonSettings;

		$fields = \CUserOptions::getOption(
			static::OPTION_CATEGORY,
			$this->getAdditionalSelectFieldsOptionName($isAddCommonSuffix),
			null
		);

		if(!$isAddCommonSuffix && !$fields)
		{
			$fields = \CUserOptions::getOption(
				static::OPTION_CATEGORY,
				$this->getAdditionalSelectFieldsOptionName(true),
				null
			);
		}

		return (is_array($fields) ? $fields : null);
	}

	protected function getDefaultAdditionalSelectFields(): array
	{
		return [
			'TITLE' => '',
			'OPPORTUNITY' => '',
			'DATE_CREATE' => '',
			'CLIENT' => '',
			'LAST_ACTIVITY_BY_TIME' => '',
			'LAST_ACTIVITY_BY_USER_AVATAR' => '',
		];
	}

	/**
	 * Returns additional fields that should be selected to view them in the kanban card.
	 *
	 * @return array|string[]
	 */
	public function getAdditionalSelectFields(): array
	{
		$fields = $this->getAdditionalSelectFieldsFromOptions();
		if(!$fields)
		{
			$fields = $this->getDefaultAdditionalSelectFields();
		}

		$this->removeNotVisibleFieldsForUser($fields);

		return $this->withoutClosedFieldsOfTheClient($fields);
	}

	/**
	 * A set of fields of a tile, of a quick form or of the dialog of the fields without the system fields
	 * closed to the current user (TPL-60): the fields of the entity type and the fields of its client, the
	 * latter told by the type of the client and taken whole once the binding to it is closed.
	 *
	 * @param array<string, mixed> $fields field name => anything
	 * @return array<string, mixed>
	 */
	public function withoutClosedFields(array $fields): array
	{
		$entityTypeId = $this->getTypeId();
		if ($fields === [] || !EntityType::isValid($entityTypeId))
		{
			return $fields;
		}

		$closedNames = static::getUnavailableSystemFieldNames(
			$entityTypeId,
			$this->getCategoryIdOfAvailability(),
			NameDictionary::Legacy,
		);

		return $this->withoutClosedFieldsOfTheClient(array_diff_key($fields, array_flip($closedNames)));
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function withoutClosedFieldsOfTheClient(array $fields): array
	{
		if ($fields === [] || !$this->hasClientFields() || !EntityType::isValid($this->getTypeId()))
		{
			return $fields;
		}

		foreach ([$this->getContactDataProvider(), $this->getCompanyDataProvider()] as $provider)
		{
			if ($provider instanceof KanbanDataProvider)
			{
				$fields = array_diff_key($fields, $provider->getClosedFieldIds());
			}
		}

		return $fields;
	}

	/**
	 * Remove fields that have visibility settings and are not visible to the current user
	 *
	 * The system fields closed to the reader (API-08) are cut here as well, on the way out rather than
	 * where the columns are chosen: the set of columns comes from the settings of the user, an
	 * administrator fills the common one for everybody, and a field closed today may well be sitting
	 * there from before.
	 *
	 * @param array $fields
	 */
	protected function removeNotVisibleFieldsForUser(array &$fields): void
	{
		$visibleUserFields = VisibilityManager::filterNotAccessibleFields($this->getTypeId(), array_keys($fields));
		$unavailableSystemFields = static::getUnavailableSystemFieldNames(
			$this->getTypeId(),
			$this->getCategoryIdOfAvailability(),
			NameDictionary::Legacy,
		);

		foreach ($fields as $fieldName => $fieldTitle)
		{
			if (
				!in_array($fieldName, $visibleUserFields)
				|| in_array($fieldName, $unavailableSystemFields, true)
			)
			{
				unset($fields[$fieldName]);
			}
		}
	}

	/**
	 * The pipeline the availability of the fields is asked about. A kanban of every pipeline at once
	 * answers -1 to {@see self::getCategoryId()}, and that is the "pipeline is not known" of API-08:
	 * the union over every pipeline of the entity type.
	 */
	private function getCategoryIdOfAvailability(): ?int
	{
		$categoryId = $this->getCategoryId();

		return $categoryId < 0 ? null : $categoryId;
	}

	/**
	 * Save field settings
	 *
	 * @param array $fields
	 * @param string $type - type of fields, either "view" or "edit"
	 * @param bool $canEditCommon
	 * @return array
	 */
	public function saveAdditionalFields(array $fields, string $type, bool $canEditCommon): array
	{
		// What the client sent is checked against the author of the record, the common set included.
		$fields = $this->withoutClosedFields($fields);

		$name =
			($type === static::VIEW_TYPE_VIEW)
				? $this->getAdditionalSelectFieldsOptionName($canEditCommon)
				: $this->getAdditionalEditFieldsOptionName($canEditCommon);

		$fieldsKeys = $fields ? array_keys($fields) : [];
		$currentFields = \CUserOptions::GetOption(static::OPTION_CATEGORY, $name);
		$currentFieldsKeys = $currentFields ? array_keys($currentFields) : [];
		$delete = array_diff($currentFieldsKeys, $fieldsKeys);
		$add = array_diff($fieldsKeys, $currentFieldsKeys);

		\CUserOptions::setOption('crm', $name, $fields, ($canEditCommon && $this->isEditorConfigScopeCommon()));

		return [
			'delete' => array_values($delete),
			'add' => array_values($add),
		];
	}

	public function getDefaultAdditionalFields(string $viewType): array
	{
		if ($viewType === self::VIEW_TYPE_VIEW)
		{
			return $this->getDefaultAdditionalSelectFields();
		}

		if ($viewType === self::VIEW_TYPE_EDIT)
		{
			return $this->getDefaultAdditionalEditFields();
		}

		throw new ArgumentException("Must be 'view' or 'edit'", 'viewType');
	}

	/**
	 * Returns fields for edit in quick form.
	 *
	 * @return array
	 */
	public function getAdditionalEditFields(): array
	{
		$fields = $this->getAdditionalEditFieldsFromOptions();
		if(!$fields)
		{
			$fields = $this->getDefaultAdditionalEditFields();
		}

		return (array)$fields;
	}

	protected function getDefaultAdditionalEditFields(): array
	{
		return [
			'TITLE' => '',
			'OPPORTUNITY_WITH_CURRENCY' => '',
			'CLIENT' => '',
		];
	}

	protected function getAdditionalEditFieldsFromOptions(): ?array
	{
		$isAddCommonSuffix = $this->canEditCommonSettings;

		$fields = \CUserOptions::getOption(
			static::OPTION_CATEGORY,
			$this->getAdditionalEditFieldsOptionName($isAddCommonSuffix),
			null
		);

		if(!$isAddCommonSuffix && !$fields)
		{
			$fields = \CUserOptions::getOption(
				static::OPTION_CATEGORY,
				$this->getAdditionalEditFieldsOptionName(true),
				null
			);
		}

		return $fields;
	}

	/**
	 * Returns custom field name for price if it is customized.
	 */
	public function getCustomPriceFieldName(): ?string
	{
		if(!$this->isCustomPriceFieldsSupported())
		{
			return null;
		}
		$slots = StatisticEntryManager::prepareSlotBingingData($this->getTypeName() .  '_SUM_STATS');
		if (is_array($slots) && isset($slots['SLOT_BINDINGS']) && is_array($slots['SLOT_BINDINGS']))
		{
			foreach ($slots['SLOT_BINDINGS'] as $slot)
			{
				if ($slot['SLOT'] === 'SUM_TOTAL')
				{
					//todo check that field goes to the particular entity
					$res = \CUserTypeEntity::getList(
						[],
						['FIELD_NAME' => $slot['FIELD']]
					);
					if ($row = $res->fetch())
					{
						return $slot['FIELD'];
					}
				}
			}
		}

		return null;
	}

	/**
	 * Returns field name in which status id is stored.
	 *
	 * @return string
	 */
	public function getStageFieldName(): string
	{
		return 'STATUS_ID';
	}

	public function getDbStageFieldName(): string
	{
		return $this->getStageFieldName();
	}

	public function getCurrency(): ?string
	{
		return \CCrmCurrency::GetAccountCurrencyID();
	}

	protected function getDetailComponentName(): ?string
	{
		return null;
	}

	protected function getDetailComponent(): ?\CBitrixComponent
	{
		$componentName = $this->getDetailComponentName();
		if(!$componentName)
		{
			return null;
		}

		$componentClassName = \CBitrixComponent::includeComponentClass($componentName);
		/** @var BaseComponent $component */
		$component = new $componentClassName;

		//@codingStandardsIgnoreStart
		$component->initComponent($componentName);
		$component->arResult = [
			'READ_ONLY' => false,
			'PATH_TO_USER_PROFILE' => '',
		];
		$component->setEntityID(0);
		//@codingStandardsIgnoreEnd

		// The quick form of the board of a pipeline is cut by the rules of that pipeline, not of the first one.
		$categoryId = $this->getCategoryIdOfAvailability();
		if ($categoryId !== null && method_exists($component, 'setCategoryID'))
		{
			$component->setCategoryID($categoryId);
		}

		return $component;
	}

	protected function getInlineEditorConfiguration(\CBitrixComponent $component): array
	{
		/** @var \CCrmDealDetailsComponent|\CCrmLeadDetailsComponent $component */
		return $component->prepareConfiguration();
	}

	/**
	 * @internal
	 */
	public function prepareFieldsSections(array $configuration): array
	{
		$sections = [];
		foreach ($configuration as $configurationSection)
		{
			if (
				isset($configurationSection['elements']) &&
				is_array($configurationSection['elements'])
			)
			{
				$tmpItems = $configurationSection['elements'];
				$configurationSection['elements'] = [];
				foreach ($tmpItems as $item)
				{
					if ($item['name'] === 'OPPORTUNITY_WITH_CURRENCY')
					{
						$configurationSection['elements']['OPPORTUNITY'] = [
							'name' => 'OPPORTUNITY',
							'title' => '',
						];
					}
					$configurationSection['elements'][$item['name']] = [
						'name' => $item['name'],
						'title' => $item['title'] ?? null,
					];
				}

				if (in_array($configurationSection['name'], ['main', 'additional', 'properties']))
				{
					if ($configurationSection['name'] === 'additional')
					{
						$configurationSection['elements'] = '*';
					}
					$sections[] = $configurationSection;
				}
			}
		}

		return $sections;
	}

	public function getPreparedCustomFieldsConfig(string $viewType, array $selectedFields = []): array
	{
		$component = $this->getDetailComponent();
		if (!$component)
		{
			return [];
		}

		$popupFieldsPreparer = new PopupFieldsPreparer($this, $component, $viewType);

		return $popupFieldsPreparer->setSelectedFields($selectedFields)->getData();
	}

	/**
	 * Returns parameters for inline editor in quick form.
	 *
	 * @return array|array[]
	 */
	public function getInlineEditorParameters(): array
	{
		$result = [
			'fieldsSections' => [],
			'schemeFields' => [],
		];

		$component = $this->getDetailComponent();
		if(!$component)
		{
			return $result;
		}
		$result['userFields'] = $this->getUserFields();
		$fieldInfos = $component->prepareFieldInfos();

		$configuration = $this->getInlineEditorConfiguration($component);
		$result['fieldsSections'] = $this->prepareFieldsSections($configuration);

		$availableFields = $this->getAdditionalEditFields();
		if (isset($availableFields['OPPORTUNITY']))
		{
			$availableFields['OPPORTUNITY_WITH_CURRENCY'] = '';
		}
		foreach ($fieldInfos as $field)
		{
			if (isset($availableFields[$field['name']]))
			{
				$result['schemeFields'][$field['name']] = $field;
			}
		}
		unset($result['schemeFields']['TITLE']['visibilityPolicy'], $result['schemeFields']['TITLE']['isHeading']);

		return $result;
	}

	public function getBaseFields(): array
	{
		return $this->factory->getFieldsInfo();
	}

	/**
	 * Returns user fields of this entity and their description.
	 *
	 * @return array
	 */
	public function getUserFields(): array
	{
		if(!$this->userFields)
		{
			global $USER_FIELD_MANAGER;
			$userType = new \CCrmUserType($USER_FIELD_MANAGER, \CCrmOwnerType::ResolveUserFieldEntityID($this->getTypeId()));

			$this->userFields = $userType->GetEntityFields(0);
		}

		return $this->userFields;
	}

	/**
	 * Returns additional permission parameters for the crm.kanban component.
	 *
	 * @return array
	 */
	public function getPermissionParameters(): array
	{
		return [];
	}

	public function getUserPermissions(): UserPermissions
	{
		return $this->userPermissions;
	}

	protected function hasStageDependantRequiredFields(): bool
	{
		return false;
	}

	protected function getRequiredUserFieldNames(): array
	{
		$requiredFieldNamesForAllStages = [];
		$userFields = $this->getUserFields();
		foreach ($userFields as $row)
		{
			if ($row['MANDATORY'] === 'Y')
			{
				$requiredFieldNamesForAllStages[] = $row['FIELD_NAME'];
			}
		}

		return $requiredFieldNamesForAllStages;
	}

	/**
	 * Returns array where key is field name and value - list of stages where this field is required.
	 *
	 * @param array $stages
	 * @return array
	 */
	public function getRequiredFieldsByStages(array $stages): array
	{
		$requiredFieldNamesForAllStages = $this->getRequiredUserFieldNames();

		$requiredFields = [];
		if (FieldAttributeManager::isEnabled())
		{
			foreach($stages as $stage)
			{
				$stageRequiredFields = FieldAttributeManager::getRequiredFields(
					$this->getTypeId(),
					0,
					[
						$this->getStageFieldName() => $stage['STATUS_ID'],
					]
				);
				foreach ($stageRequiredFields as $requiredFieldsBlock)
				{
					foreach ($requiredFieldsBlock as $fieldName)
					{
						$requiredFields[$fieldName] = $requiredFields[$fieldName] ?? [];
						$requiredFields[$fieldName][] = $stage['STATUS_ID'];
					}
				}
				foreach ($requiredFieldNamesForAllStages as $fieldName)
				{
					$requiredFields[$fieldName] = $requiredFields[$fieldName] ?? [];
					$requiredFields[$fieldName][] = $stage['STATUS_ID'];
				}
			}
		}

		return $requiredFields;
	}

	protected static function getRequiredFieldsByStagesByFactory(
		Service\Factory $factory,
		array $requiredFieldNamesForAllStages,
		array $stages,
		?int $categoryId = null
	): array
	{
		$requiredFields = [];
		if (FieldAttributeManager::isEnabled())
		{
			$fieldsData = FieldAttributeManager::getList(
				$factory->getEntityTypeId(),
				FieldAttributeManager::resolveEntityScope(
					$factory->getEntityTypeId(),
					0,
					[
						'CATEGORY_ID' => $categoryId,
					]
				)
			);
			$stagesCollection = $factory->getStages($categoryId);
			$unavailableSystemFields = static::getUnavailableSystemFieldNames(
				$factory->getEntityTypeId(),
				$categoryId,
			);
			foreach($stages as $stage)
			{
				$stageRequiredFields = FieldAttributeManager::processFieldsForStages(
					$fieldsData,
					$stagesCollection,
					$stage['STATUS_ID']
				);
				$stageRequiredFields = VisibilityManager::filterNotAccessibleFields(
					$factory->getEntityTypeId(),
					$stageRequiredFields
				);
				$stageRequiredFields = array_diff($stageRequiredFields, $unavailableSystemFields);
				foreach ($stageRequiredFields as $fieldName)
				{
					$requiredFields[$fieldName] = $requiredFields[$fieldName] ?? [];
					$requiredFields[$fieldName][] = $stage['STATUS_ID'];
				}
				foreach ($requiredFieldNamesForAllStages as $fieldName)
				{
					$requiredFields[$fieldName] = $requiredFields[$fieldName] ?? [];
					$requiredFields[$fieldName][] = $stage['STATUS_ID'];
				}
			}
		}

		return $requiredFields;
	}

	/**
	 * System fields the current user may not see, in the dictionary the asking surface speaks (API-08).
	 * The board does not offer them among the fields a stage requires - the window would have nothing to
	 * fill in - while the move itself is still refused by the operation if such a field is empty; and the
	 * tile of a kanban shows none of it.
	 *
	 * The dictionary belongs to the caller: the names of the attributes of the fields are those of the
	 * factory, while the tile and its selector of fields speak the old dictionary of CRM - the one the
	 * filter builds them out of. Which of the two a surface speaks is pinned by a test of that surface
	 * and not assumed here.
	 *
	 * @return string[]
	 */
	protected static function getUnavailableSystemFieldNames(
		int $entityTypeId,
		?int $categoryId,
		NameDictionary $dictionary = NameDictionary::Canonical,
	): array
	{
		if (!EntityType::isValid($entityTypeId))
		{
			return [];
		}

		return ServiceLocator::getInstance()
			->get(SurfaceAvailability::class)
			->unavailableNames(
				EntityType::fromId($entityTypeId),
				$categoryId === null ? null : [$categoryId],
				Container::getInstance()->getContext()->getUserId(),
				$dictionary,
			)
		;
	}

	/**
	 * Returns true if user with can add item to stage with identifier $stageId.
	 */
	public function canAddItemToStage(string $stageId, string $semantics): bool
	{
		if (!$this->isInlineEditorSupported())
		{
			return false;
		}

		return $this->userPermissions->stage()->canAddInStage(
			$this->getTypeId(),
			$this->categoryId,
			$stageId
		);
	}

	/**
	 * Returns per-stage aggregates for kanban summary.
	 *
	 * Default implementation transparently caches results via {@see TotalSumsCache}.
	 *
	 * **Subclass contract:** to participate in caching, subclasses with custom
	 * aggregation must override {@see self::doGetDataToCalculateTotalSums()},
	 * not this method. Overriding this method directly opts out of caching
	 * (currently the case for {@see Entity\Invoice} and {@see Entity\Order}).
	 */
	protected function getDataToCalculateTotalSums(string $fieldSum, array $filter, array $runtime): array
	{
		$cache = $this->getTotalSumsCache();
		if (!$cache->isEnabled())
		{
			return $this->doGetDataToCalculateTotalSums($fieldSum, $filter, $runtime);
		}

		$userId = (int)\Bitrix\Crm\Service\Container::getInstance()->getContext()->getUserId();
		if ($userId <= 0)
		{
			// Invalidation is per-user and skips userId <= 0, so such a slice
			// would live by TTL only; keep read/write consistent with it.
			return $this->doGetDataToCalculateTotalSums($fieldSum, $filter, $runtime);
		}

		$categoryId = $this->getCategoryId();
		$cached = $cache->get($this->getTypeId(), $userId, $categoryId, $fieldSum, $filter, $runtime);
		if ($cached !== null)
		{
			return $cached;
		}

		$data = $this->doGetDataToCalculateTotalSums($fieldSum, $filter, $runtime);
		$cache->set($this->getTypeId(), $userId, $categoryId, $fieldSum, $filter, $runtime, $data);
		return $data;
	}

	private function getTotalSumsCache(): TotalSumsCache
	{
		return ServiceLocator::getInstance()->get(TotalSumsCache::class);
	}

	protected function doGetDataToCalculateTotalSums(string $fieldSum, array $filter, array $runtime): array
	{
		$data = [];

		$provider = $this->getItemsProvider();
		if (class_exists($provider))
		{
			$stageFieldName = $this->getStageFieldName();
			if (method_exists($provider, 'getListEx'))
			{
				$options = [];

				$select = [$stageFieldName];
				if (mb_strpos($fieldSum, 'UF_') === 0)
				{
					$options['FIELD_OPTIONS'] = [
						'UF_FIELDS' => [
							$fieldSum => [
								'FIELD' => $fieldSum,
								'TYPE' => 'double',
							],
						],
					];
				}
				else
				{
					$select[] = $fieldSum;
				}
				if (is_array($filter) && (int)($filter['CATEGORY_ID'] ?? -1) === 0)
				{
					$filter['@CATEGORY_ID'] = $filter['CATEGORY_ID'];
					unset($filter['CATEGORY_ID']);
				}
				$res = $provider::GetListEx(
					[],
					$filter,
					[$stageFieldName, 'SUM' => $fieldSum],
					false,
					$select,
					$options
				);
			}
			else
			{
				$res = $provider::GetList(
					[],
					$filter,
					[$stageFieldName, 'SUM' => $fieldSum],
					false,
					[$stageFieldName, $fieldSum]
				);
			}
			while ($row = $res->fetch())
			{
				$data[] = $row;
			}
		}

		return $data;
	}

	protected function getTotalSumFieldName(): string
	{
		return 'OPPORTUNITY_ACCOUNT';
	}

	/**
	 * Fills 'count', 'total' and 'total_format' keys in $stages.
	 *
	 * @param array $filter
	 * @param array $runtime
	 * @param array $stages
	 */
	public function fillStageTotalSums(array $filter, array $runtime, array &$stages): void
	{
		if ($this->factory && !$this->factory->isStagesSupported())
		{
			return;
		}
		$fieldName = $this->getCustomPriceFieldName();
		if(!$fieldName)
		{
			$fieldName = $this->getTotalSumFieldName();
		}
		$data = $this->getDataToCalculateTotalSums($fieldName, $filter, $runtime);

		$stageFieldName = $this->getStageFieldName();
		foreach ($data as $stageSum)
		{
			$stageId = ($stageSum[$stageFieldName] ?? null);
			if (isset($stages[$stageId]))
			{
				$stages[$stageId]['count'] = $stageSum['CNT'];

				$stages[$stageId]['total'] = $stageSum[$fieldName];
				$stages[$stageId]['total_format'] = \CCrmCurrency::MoneyToString(round($stageSum[$fieldName]), $this->getCurrency());
			}
		}

		$this->prepareStageTotalSums($stages);
	}

	private function prepareStageTotalSums(array &$stages): void
	{
		$currencyId = $this->getCurrency();
		$currencyFormat = $this->getCurrencyFormat($currencyId);

		foreach ($stages as &$stage)
		{
			$stage['currencyFormat'] = $currencyFormat;

			if (!$this->havePermissionToDisplayColumnSum($stage['id']))
			{
				$stage['hiddenTotalSum'] = true;

				$stage['total'] = null;
				$stage['total_format'] = $this->getHiddenPriceFormattedText($currencyFormat);
			}
		}
		unset($stage);
	}

	public function havePermissionToDisplayColumnSum(string $stageId): bool
	{
		$entityTypeId = $this->getTypeId();

		return $this->userPermissions
			->kanban()
			->canReadKanbanSumInStage($entityTypeId, $this->categoryId, $stageId)
		;
	}

	public function getHiddenPriceFormattedText(string $currencyFormat): string
	{
		return '***** ' . $currencyFormat;
	}

	/**
	 * Returns field name for the filter of this entity by $typeName.
	 *
	 * @param string $typeName
	 * @return string
	 */
	public function getFilterFieldNameByEntityTypeName(string $typeName): string
	{
		return $typeName . '_ID';
	}

	/**
	 * Prepare field name to filter items of this entity.
	 *
	 * @param string $field
	 * @return string
	 */
	public function prepareFilterField(string $field): string
	{
		return $field;
	}

	/**
	 * Returns table alias.
	 *
	 * @return string
	 */
	public function getTableAlias(): string
	{
		return '';
	}

	/**
	 * Returns field name for assigned.
	 *
	 * @return string
	 */
	public function getAssignedByFieldName(): string
	{
		return 'ASSIGNED_BY_ID';
	}

	/**
	 * Returns full select by $additionalFields.
	 *
	 * @param array $additionalFields
	 * @return array
	 */
	public function getItemsSelect(array $additionalFields): array
	{
		$select = $this->getItemsSelectPreset();

		if(!empty($additionalFields))
		{
			$select = array_merge($select, $additionalFields);
		}

		return $select;
	}

	/**
	 * Returns result of query for items by $parameters.
	 *
	 * @param array $parameters
	 * @return \CDBResult
	 * @throws Exception
	 */
	public function getItems(array $parameters): \CDBResult
	{
		$listEntity = \Bitrix\Crm\ListEntity\Entity::getInstance($this->getTypeName());
		if (!$listEntity)
		{
			throw new ArgumentException('Wrong entity type name');
		}

		return $listEntity->getItems($parameters);
	}

	/**
	 * Reformat some entity-specific field names to common names.
	 *
	 * @param array $item
	 * @return array
	 */
	public function prepareItemCommonFields(array $item): array
	{
		$item['FORMAT_TIME'] = $item['FORMAT_TIME'] ?? true;

		if (!isset($item['ASSIGNED_BY']))
		{
			$item['ASSIGNED_BY'] = $item['RESPONSIBLE_ID'] ?? null;
		}

		$fieldSum = $this->getCustomPriceFieldName();
		if ($fieldSum && array_key_exists($fieldSum, $item))
		{
			$item['PRICE'] = $item[$fieldSum];
		}
		elseif (!empty($item['OPPORTUNITY_ACCOUNT']))
		{
			$item['PRICE'] = $item['OPPORTUNITY_ACCOUNT'];
		}

		$item['ENTITY_CURRENCY_ID'] = $item['CURRENCY_ID'] ?? null;
		if (!empty($item['ACCOUNT_CURRENCY_ID']))
		{
			$item['CURRENCY_ID'] = $item['ACCOUNT_CURRENCY_ID'];
		}

		$item['CONTACT_TYPE'] = ($item['CONTACT_TYPE'] ?? '');

		$currency = $this->getCurrency();
		if (empty($item['CURRENCY_ID']) || $item['CURRENCY_ID'] === $currency)
		{
			$item['PRICE'] = (float)($item['PRICE'] ?? 0.0);
			$item['PRICE_FORMATTED'] = \CCrmCurrency::MoneyToString(
				$item['OPPORTUNITY'] ?? 0.0,
				$item['ENTITY_CURRENCY_ID']
			);
		}
		else
		{
			$item['PRICE'] = \CCrmCurrency::ConvertMoney($item['PRICE'], $item['CURRENCY_ID'], $currency);
			$item['PRICE_FORMATTED'] = \CCrmCurrency::MoneyToString(
				$item['OPPORTUNITY'] ?? 0.0,
				$item['ENTITY_CURRENCY_ID']
			);
		}

		$item['CURRENCY_FORMAT'] = $this->getCurrencyFormat($item['ENTITY_CURRENCY_ID']);
		$item['OPPORTUNITY_VALUE'] = $item['OPPORTUNITY'] ?? 0.0;

		$item['OPPORTUNITY'] = [
			'SUM' => $item['OPPORTUNITY'] ?? 0.0,
			'CURRENCY' => $item['ENTITY_CURRENCY_ID'],
		];

		$opened = $item['OPENED'] ?? null;
		$item['OPENED'] = in_array($opened, ['Y', '1', 1, true], true) ? 'Y' : 'N';
		$date = $item['DATE'] ?? '';
		if ($date !== '' && $item['FORMAT_TIME'] && $this->shouldUseListDateTimeFormat())
		{
			$timestamp = $date instanceof \DateTime ? $date->getTimestamp() : \MakeTimeStamp($date);
			$item['DATE_FORMATTED'] = \FormatDate(
				\CCrmDateTimeHelper::getDefaultDateTimeFormat(),
				$timestamp,
				time() + \CTimeZone::GetOffset(),
			);
		}
		else
		{
			$item['DATE_FORMATTED'] = $this->dateFormatter->format($date, (bool)$item['FORMAT_TIME']);
		}

		return $item;
	}

	private function shouldUseListDateTimeFormat(): bool
	{
		$typeId = $this->getTypeId();

		return in_array($typeId, [
			\CCrmOwnerType::Deal,
			\CCrmOwnerType::Lead,
			\CCrmOwnerType::Invoice,
			\CCrmOwnerType::Quote,
			\CCrmOwnerType::SmartInvoice,
		], true) || \CCrmOwnerType::isPossibleDynamicTypeId($typeId);
	}

	private function getCurrencyFormat(?string $currencyId): string
	{
		return \CCrmCurrency::getCurrencyText($currencyId);
	}

	public function getField(string $fieldName): ?\Bitrix\Crm\Field
	{
		return $this->factory?->getFieldsCollection()->getField($fieldName);
	}

	public function appendRelatedEntitiesValues(array $items, array $selectedFields): array
	{
		if (in_array('OBSERVER', $selectedFields))
		{
			$observers = $this->loadObserversByEntityIds(array_keys($items));
			foreach ($items as $itemId => $item)
			{
				$items[$itemId]['OBSERVER'] = $observers[$itemId] ?? [];
			}
		}

		$factory = Container::getInstance()->getFactory($this->getTypeId());
		if ($factory && $factory->isCrmTrackingEnabled() && in_array('TRACKING_SOURCE_ID', $selectedFields))
		{
			$traces = $this->loadTracesByEntityIds(array_keys($items));
			foreach ($items as $itemId => $item)
			{
				$items[$itemId]['TRACKING_SOURCE_ID'] = $traces[$itemId] ?? '';
			}
		}

		$this->appendClientData($items, $selectedFields);

		return $items;
	}

	/**
	 * @deprecated since crm 24.0.0. Use deleteItemsV2
	 * Delete items of this entity with $ids.
	 *
	 */
	public function deleteItems(array $ids, bool $isIgnore = false, $permissions = null, array $params = []): void
	{
		$this->deleteItemsV2($ids, $isIgnore, $params);
	}

	public function deleteItemsV2(array $ids, bool $isIgnore = false, array $params = []): Result
	{
		$result = new Result();

		$provider = $this->getItemsProvider();
		if (!method_exists($provider, 'delete'))
		{
			return $result;
		}

		$entity = new $provider();
		if ($this->isExclusionSupported() || !Exclusion\Access::current()->canWrite())
		{
			$isIgnore = false;
		}

		$deletedIds = [];

		foreach ($ids as $id)
		{
			if (!$this->checkDeletePermissions((int)$id))
			{
				$result->addError(new Error(
					Loc::getMessage('CRM_KANBAN_ERROR_ACCESS_DENIED'),
					0,
					['id' => $id],
				));

				continue;
			}

			$isDeleted = null;

			if ($isIgnore)
			{
				Exclusion\Manager::excludeEntity($this->getTypeId(), $id);
				if ($this->isDeleteAfterExclusion())
				{
					$isDeleted = $entity->delete($id, $params);
				}
			}
			else
			{
				$isDeleted = $entity->delete($id, $params);
			}

			if ($isDeleted === null)
			{
				continue;
			}

			if ($isDeleted)
			{
				$deletedIds[] = (int)$id;
			}
			else
			{
				//@codingStandardsIgnoreStart
				$errorText = (
					empty($entity->LAST_ERROR)
						? Loc::getMessage('CRM_KANBAN_ENTITY_COMMON_DELETION_ERROR')
						: $entity->LAST_ERROR
				);
				//@codingStandardsIgnoreEnd
				$result->addError(new Error($errorText, 0, ['id' => $id]));
			}
		}

		$result->setData([
			'deletedIds' => $deletedIds,
		]);

		return $result;
	}

	/**
	 * Returns data of item by $id.
	 *
	 * @param int $id
	 * @return array|null
	 */
	public function getItem(int $id, array $fieldsToSelect = []): ?array
	{
		$data = null;
		$entityTypeId = $this->getTypeId();
		$factory = Container::getInstance()->getFactory($entityTypeId);

		if (empty($fieldsToSelect) || !$factory)
		{
			$provider = $this->getItemsProvider();
			$data = $provider::getById($id);

			$this->loadedItems[$id] = $data;
		}
		else
		{
			$item = $factory->getItem($id, $fieldsToSelect);

			if (!$item || !$this->userPermissions->item()->canReadItem($item))
			{
				return null;
			}

			$data = $item->getCompatibleData();
		}

		return is_array($data) ? $data : null;
	}

	/**
	 * Returns true if user with $permissions can update item with $id.
	 *
	 * @param int $id
	 * @return bool
	 */
	public function checkUpdatePermissions(int $id): bool
	{
		return $this->userPermissions->item()->canUpdate($this->getTypeId(), $id);
	}

	public function checkDeletePermissions(int $id): bool
	{
		return $this->userPermissions->item()->canDelete($this->getTypeId(), $id);
	}

	/**
	 * Returns true if user with $permissions can read item with $id.
	 *
	 * @param int $id
	 * @return bool
	 */
	public function checkReadPermissions(): bool
	{
		return $this->userPermissions->entityType()->canReadItemsInCategory($this->getTypeId(), $this->categoryId);
	}

	/**
	 * Set assigned of items with $ids.
	 *
	 * @param array $ids
	 * @param int $assignedId
	 * @return Result
	 */
	public function setItemsAssigned(array $ids, int $assignedId): Result
	{
		$result = new Result();

		$provider = $this->getItemsProvider();
		$entity = new $provider();
		$fieldName = $this->getAssignedByFieldName();
		foreach ($ids as $id)
		{
			if (!$this->checkUpdatePermissions($id))
			{
				continue;
			}

			$fields = [
				$fieldName => $assignedId,
			];

			if ($this->isItemsAssignedNotificationSupported())
			{
				$entity->update($id, $fields, true, true, ['REGISTER_SONET_EVENT' => true]);
			}
			else
			{
				$entity->update($id, $fields);
			}

			//@codingStandardsIgnoreStart
			if (!empty($entity->LAST_ERROR))
			{
				$result->addError(new Error($entity->LAST_ERROR));
			}
			elseif($this->isNeedToRunAutomation())
			{
				$this->runAutomationOnUpdate($id, $fields);
			}
			//@codingStandardsIgnoreEnd
		}

		return $result;
	}

	/**
	 * Set opened field of items with $ids.
	 *
	 * @param array $ids
	 * @param bool $isOpened
	 * @return Result
	 */
	public function updateItemsOpened(array $ids, bool $isOpened): Result
	{
		$result = new Result();

		if(!$this->hasOpenedField())
		{
			return $result;
		}

		$provider = '\CCrm' . $this->getTypeName();
		$entity = new $provider();
		$fields = [
			'OPENED' => ($isOpened ? 'Y' : 'N'),
		];
		foreach($ids as $id)
		{
			$entity->update($id, $fields);
			//@codingStandardsIgnoreStart
			if (!empty($entity->LAST_ERROR))
			{
				$result->addError(new Error($entity->LAST_ERROR));
			}
			elseif ($this->isNeedToRunAutomation())
			{
				$this->runAutomationOnUpdate($id, $fields);
			}
			//@codingStandardsIgnoreEnd
		}

		return $result;
	}

	/**
	 * Moves item with $id to stage with id $stageId.
	 *
	 * @param int $id
	 * @param string $stageId
	 * @param array $newStateParams
	 * @param array $stages
	 * @return Result
	 */
	public function updateItemStage(int $id, string $stageId, array $newStateParams, array $stages): Result
	{
		$result = new Result();

		if (!$this->factory->isStagesEnabled())
		{
			return $result->addError(new Error("Entity {{$this->getTypeName()}} doesn't support stages."));
		}

		$item = $this->factory->getItem($id);
		if (!$item)
		{
			return $result->addError(new Error(Loc::getMessage('CRM_TYPE_ITEM_NOT_FOUND')));
		}

		if (!$item->hasField(Item::FIELD_NAME_STAGE_ID))
		{
			return $result->addError(new Error("Item {{$id}} doesn't support stages."));
		}

		$item->setStageId($stageId);

		$operation = $this->factory->getUpdateOperation($item);

		$eventId = $newStateParams['eventId'] ?? null;
		if ($eventId)
		{
			$context = clone Container::getInstance()->getContext();
			$context->setEventId($eventId);

			$operation->setContext($context);
		}

		return $operation->launch();
	}

	protected function runAutomationOnUpdate(int $id, array $fields): void
	{
		try
		{
			$starter = new CrmStarter(new DocumentDto($this->getTypeId(), $id));
		}
		catch (ArgumentException $e)
		{
			return;
		}

		$starter->runOnDocumentUpdate(
			new RunDataDto(
				actualFields: $fields,
				previousFields: [],
				userId: \Bitrix\Crm\Service\Container::getInstance()->getContext()->getUserId(),
				isManual: true,
			)
		);
	}

	/**
	 * Moves items with $ids to the $categoryId.
	 *
	 * @param array $ids
	 * @param int $categoryId
	 * @return Result
	 */
	public function updateItemsCategory(array $ids, int $categoryId): Result
	{
		return new Result();
	}

	/**
	 * Returns last item identifier.
	 *
	 * @return int
	 */
	public function getItemLastId(): int
	{
		if($this->itemLastId === null)
		{
			$lastId = 0;

			$provider = $this->getItemsProvider();
			$method = method_exists($provider, 'getListEx') ? 'getListEx' : 'getList';
			if (method_exists($provider, 'getTopIDs'))
			{
				$lastId = $provider::getTopIDs(1, 'DESC');
				$lastId = !empty($lastId) ? array_shift($lastId) : 0;
			}
			else if (is_callable(array($provider, $method)))
			{
				$res = $provider::$method(
					array(
						'ID' => 'DESC',
					),
					array(
						//
					),
					false,
					array(
						'nTopCount' => 1,
					),
					array(
						'ID',
					)
				);
				if ($row = $res->fetch())
				{
					$lastId = $row['ID'];
				}
			}

			$this->itemLastId = $lastId;
		}

		return (int) $this->itemLastId;
	}

	/**
	 * Returns true if there are no items on the stage.
	 *
	 * @param string $stageId
	 * @return bool
	 */
	public function isStageEmpty(string $stageId): bool
	{
		$provider = $this->getItemsProvider();
		$method = method_exists($provider, 'getListEx') ? 'getListEx' : 'getList';
		$checkFilter = [
			$this->getStageFieldName() => $stageId,
			'CHECK_PERMISSIONS' => 'N',
		];
		if($this->isCategoriesSupported())
		{
			$checkFilter['CATEGORY_ID'] = $this->getCategoryId();
		}
		$entities = $provider::$method(
			['ID' => 'DESC'],
			$checkFilter,
			false,
			[
				'nTopCount' => 1,
			],
			['ID']
		);

		return !$entities->fetch();
	}

	protected function getCurrentUserInfo(): array
	{
		return [
			'id' => CurrentUser::get()->getId(),
			'name' => CurrentUser::get()->getFormattedName(),
		];
	}

	public function getFilterOptionFields(Options $filterOptions, array $sourceFields): array
	{
		$key = $filterOptions->getId() . '-' . $filterOptions->getCurrentFilterPresetId();
		if (empty($this->filterOptionsFields[$key]))
		{
			$this->filterOptionsFields[$key] = $this->withoutClosedSystemFieldConditions(
				$filterOptions->getFilter($sourceFields)
			);
		}

		return $this->filterOptionsFields[$key];
	}

	/**
	 * The saved conditions without the ones addressing a system field closed to the reader (API-09).
	 *
	 * This is the one place the code of a kanban reads the raw saved values in, so the cut belongs
	 * here rather than in a component: the mobile kanban and a board assembled by hand never go
	 * through one.
	 *
	 * The selection of a board is a different path and is already fenced elsewhere: it is built out of
	 * the descriptors of the fields of the filter ({@see self::getGridFilter()}), and a closed field
	 * has no descriptor because {@see \Bitrix\Main\Filter\Filter::getField()} reads the composition of
	 * the panel, which the rule of the availability filters ([P3.T1]). Both halves are asserted by
	 * tests rather than assumed.
	 */
	protected function withoutClosedSystemFieldConditions(array $requestFilter): array
	{
		$entityTypeId = $this->getTypeId();
		if (!EntityType::isValid($entityTypeId))
		{
			return $requestFilter;
		}

		$categoryId = $this->getCategoryIdOfAvailability();

		return ServiceLocator::getInstance()->get(ListRequestSanitizer::class)->sanitizeFilter(
			$requestFilter,
			EntityType::fromId($entityTypeId),
			$categoryId === null ? null : [$categoryId],
			Container::getInstance()->getContext()->getUserId(),
		);
	}

	/**
	 * Whether the saved conditions hold one over a system field closed to the reader: the board then
	 * applies fewer conditions than the filter the reader chose holds, and tells them so.
	 */
	public function hasClosedSystemFieldConditions(array $requestFilter): bool
	{
		return count($this->withoutClosedSystemFieldConditions($requestFilter)) !== count($requestFilter);
	}

	public function getFilterOptions(): Options
	{
		$options = new Options($this->getGridId(), $this->getFilterPresets());

		$this->fieldRestrictionManager->removeRestrictedFields($options);

		return $options;
	}

	protected function getFilter(): Filter\Filter
	{
		if(!$this->filter)
		{
			$this->filter = Filter\Factory::createEntityFilter(
				Filter\Factory::createEntitySettings($this->getTypeId(), $this->getGridId())
			);
		}

		return $this->filter;
	}

	protected function getPersistentFilterFields(): array
	{
		return [
			'ASSIGNED_BY_ID', 'ACTIVITY_COUNTER', 'STAGE_ID', 'ACTIVITY_RESPONSIBLE_IDS'
		];
	}

	public function getGridFilter(?string $filterId = null, array $extraFieldIds = []): array
	{
		$result = [];

		$filter = $this->getFilter();
		$grid = $this->getFilterOptions();
		if ($filterId)
		{
			$grid->setCurrentFilterPresetId($filterId);
		}
		$usedFields = $grid->getUsedFields();
		foreach($this->getPersistentFilterFields() as $fieldName)
		{
			$usedFields[] = $fieldName;
		}
		foreach ($this->getAllowedExtraFilterFieldIds($extraFieldIds) as $fieldName)
		{
			$usedFields[] = $fieldName;
		}
		$usedFields = array_unique($usedFields);

		foreach ($usedFields as $filterFieldID)
		{
			$filterField = $filter->getField($filterFieldID);
			if ($filterField)
			{
				$result[$filterFieldID] = $filterField->toArray();
			}
		}

		return $result;
	}

	protected function getAllowedExtraFilterFieldIds(array $extraFieldIds): array
	{
		if (empty($extraFieldIds))
		{
			return [];
		}

		$restrictedFieldIds = array_fill_keys($this->getFieldsRestrictions(), true);
		$result = [];

		foreach ($extraFieldIds as $fieldName)
		{
			if (
				!is_string($fieldName)
				|| $fieldName === ''
				|| isset($restrictedFieldIds[$fieldName])
			)
			{
				continue;
			}

			$result[] = $fieldName;
		}

		return array_unique($result);
	}

	public function getFilterLazyLoadParams(): ?array
	{
		$path = '/bitrix/components/bitrix/crm.'.mb_strtolower($this->getTypeName()) . '.list/filter.ajax.php'
			. '?filter_id=' . urlencode($this->getGridId()) . '&siteID=' . SITE_ID . '&' . bitrix_sessid_get();

		return [
			'GET_LIST' => $path . '&action=list',
			'GET_FIELD' => $path . '&action=field',
			'GET_FIELDS' => $path . '&action=fields',
		];
	}

	/**
	 * @return \CCrmLead|\CCrmDeal|\CCrmInvoice|\CCrmQuote|\CCrmActivity
	 */
	protected function getItemsProvider(): string
	{
		return '\CCrm' . $this->getTypeName();
	}

	public function getPopupFields(string $viewType): array
	{
		$result = array_merge(
			$this->getPopupGeneralFields(),
			$this->getPopupUserFields($viewType),
			$this->getPopupAdditionalFields($viewType)
		);

		if (isset($result['OPPORTUNITY']))
		{
			$result['OPPORTUNITY']['LABEL'] = Loc::getMessage('CRM_KANBAN_FIELD_OPPORTUNITY_WITH_CURRENCY');
		}

		foreach ($this->getPopupHiddenFields() as $code)
		{
			unset($result[$code]);
		}

		// The fields listed beside the filter carry no cut of their own.
		return $this->withoutClosedFields($result);
	}

	protected function getPopupFieldsBeforeUserFields(): array
	{
		return [
			'OBSERVER' => [
				'ID' => 'field_OBSERVER',
				'NAME' => 'OBSERVER',
				'LABEL' => Loc::getMessage('CRM_KANBAN_FIELD_OBSERVER'),
			],
			'SOURCE_DESCRIPTION' => [
				'ID' => 'field_SOURCE_DESCRIPTION',
				'NAME' => 'SOURCE_DESCRIPTION',
				'LABEL' => Loc::getMessage('CRM_KANBAN_FIELD_SOURCE_DESCRIPTION'),
			],
		];
	}

	protected function getPopupGeneralFields(): array
	{
		$result = [];

		$fields = $this->getPopupFieldsBeforeUserFields();
		$isFieldsInserted = empty($fields);
		$filter = $this->getFilter();

		foreach ($filter->getFields() as $field)
		{
			// if this is the first user field - insert additional fields before it
			if (!$isFieldsInserted && mb_strpos($field->getId(), 'UF_') === 0)
			{
				/** @noinspection SlowArrayOperationsInLoopInspection */
				$result = array_merge(
					$result,
					$fields
				);
				$isFieldsInserted = true;
			}

			$result[$field->getId()] = FieldAdapter::adapt($field->toArray(
				['lightweight' => true]
			));
		}

		if (!$isFieldsInserted && !empty($fields))
		{
			$result = array_merge($result, $fields);
		}

		return $result;
	}

	protected function getPopupUserFields(string $viewType): array
	{
		$result = [];

		$labelCodes = [
			'LIST_COLUMN_LABEL', 'EDIT_FORM_LABEL', 'LIST_FILTER_LABEL',
		];
		foreach($this->getUserFields() as $fieldName => $userField)
		{
			if(isset($result[$fieldName]))
			{
				continue;
			}
			// detect field's label
			$fieldLabel = '';
			foreach ($labelCodes as $code)
			{
				if (isset($userField[$code]))
				{
					$fieldLabel = trim($userField[$code]);
					if ($fieldLabel)
					{
						break;
					}
				}
			}
			if (!$fieldLabel)
			{
				$fieldLabel = $fieldName;
			}
			// add to the result
			$result[$fieldName] =  [
				'ID' => 'field_' . $fieldName,
				'NAME' => $fieldName,
				'LABEL' => $fieldLabel,
			];
			if ($userField['USER_TYPE_ID'] === 'resourcebooking')
			{
				unset($result[$fieldName]);
				continue;
			}
			if (
				$viewType === static::VIEW_TYPE_EDIT &&
				$userField['USER_TYPE_ID'] === 'money'
			)
			{
				unset($result[$fieldName]);
				continue;
			}
		}

		return $result;
	}

	protected function getPopupAdditionalFields(string $viewType = self::VIEW_TYPE_VIEW): array
	{
		$fields = [
			'CLIENT' => [
				'ID' => 'CLIENT',
				'NAME' => 'CLIENT',
				'LABEL' => Loc::getMessage('CRM_COMMON_CLIENT'),
			],
		];

		if ($viewType === static::VIEW_TYPE_EDIT)
		{
			$fields['OPPORTUNITY_WITH_CURRENCY'] = [
				'ID' => 'OPPORTUNITY_WITH_CURRENCY',
				'NAME' => 'OPPORTUNITY_WITH_CURRENCY',
				'LABEL' =>  Loc::getMessage('CRM_KANBAN_FIELD_OPPORTUNITY_WITH_CURRENCY'),
			];
		}
		elseif ($viewType === static::VIEW_TYPE_VIEW)
		{
			$fields['LAST_ACTIVITY_BY_TIME'] = [
				'ID' => 'LAST_ACTIVITY_BY_TIME',
				'NAME' => 'LAST_ACTIVITY_BY_TIME',
				'LABEL' => Loc::getMessage('CRM_KANBAN_ENTITY_LAST_ACTIVITY_TIME'),
			];
			$fields['LAST_ACTIVITY_BY_USER_AVATAR'] = [
				'ID' => 'LAST_ACTIVITY_BY_USER_AVATAR',
				'NAME' => 'LAST_ACTIVITY_BY_USER_AVATAR',
				'LABEL' => Loc::getMessage('CRM_KANBAN_ENTITY_LAST_ACTIVITY_USER_AVATAR'),
			];
		}

		return $fields;
	}

	protected function getPopupHiddenFields(): array
	{
		return [
			'STAGE_ID', 'STATUS', 'STATUS_ID', 'OBSERVER_IDS',
		];
	}

	public static function getInstance(string $entityTypeName, string $viewMode = ViewMode::MODE_STAGES): ?Entity
	{
		Loc::loadMessages(Path::combine(__DIR__, 'helper.php'));
		Loc::loadMessages(Application::getDocumentRoot() . BX_ROOT . '/components'.\CComponentEngine::makeComponentPath('bitrix:crm.kanban') . '/ajax.fields.php');

		$instanceId = $entityTypeName . '_' . $viewMode;

		if(!array_key_exists($instanceId, static::$instances))
		{
			$instance = null;
			if($entityTypeName === \CCrmOwnerType::LeadName)
			{
				$instance = ServiceLocator::getInstance()->get(
					$viewMode === \Bitrix\Crm\Kanban\ViewMode::MODE_ACTIVITIES
						? 'crm.kanban.entity.lead.activities'
						: 'crm.kanban.entity.lead'
				);
			}
			elseif($entityTypeName === \CCrmOwnerType::DealName)
			{
				$instance = ServiceLocator::getInstance()->get(
					$viewMode === ViewMode::MODE_ACTIVITIES
						? 'crm.kanban.entity.deal.activities'
						: 'crm.kanban.entity.deal'
				);
			}
			elseif($entityTypeName === \CCrmOwnerType::ContactName)
			{
				$instance = ServiceLocator::getInstance()->get('crm.kanban.entity.contact');
			}
			elseif($entityTypeName === \CCrmOwnerType::CompanyName)
			{
				$instance = ServiceLocator::getInstance()->get('crm.kanban.entity.company');
			}
			elseif($entityTypeName === \CCrmOwnerType::InvoiceName)
			{
				$instance = ServiceLocator::getInstance()->get('crm.kanban.entity.invoice');
			}
			elseif($entityTypeName === \CCrmOwnerType::QuoteName)
			{
				$instance = ServiceLocator::getInstance()->get(
					$viewMode === ViewMode::MODE_DEADLINES
						? 'crm.kanban.entity.quote.deadlines'
						: 'crm.kanban.entity.quote'
				);
			}
			elseif($entityTypeName === \CCrmOwnerType::OrderName)
			{
				$instance = ServiceLocator::getInstance()->get('crm.kanban.entity.order');
			}
			elseif($entityTypeName === \CCrmOwnerType::ActivityName)
			{
				$instance = ServiceLocator::getInstance()->get('crm.kanban.entity.activity');
			}
			elseif($entityTypeName === \CCrmOwnerType::SmartInvoiceName)
			{
				$alias = $viewMode === ViewMode::MODE_DEADLINES
					? 'crm.kanban.entity.smartInvoiceDeadlines'
					: 'crm.kanban.entity.smartInvoice';

				$factory = Container::getInstance()->getFactory(\CCrmOwnerType::SmartInvoice);
				$instance = ServiceLocator::getInstance()->get($alias);
				if ($factory)
				{
					$instance->setFactory($factory);
				}
				else
				{
					return null;
				}
			}
			elseif($entityTypeName === \CCrmOwnerType::SmartDocumentName)
			{
				$instance = ServiceLocator::getInstance()->get('crm.kanban.entity.smartDocument');
				$instance->setFactory(Container::getInstance()->getFactory(\CCrmOwnerType::SmartDocument));
			}
			elseif($entityTypeName === \CCrmOwnerType::SmartB2eDocumentName)
			{
				$instance = ServiceLocator::getInstance()->get('crm.kanban.entity.smartB2eDocument');
				$instance->setFactory(Container::getInstance()->getFactory(\CCrmOwnerType::SmartB2eDocument));
			}
			else
			{
				$typeId = \CCrmOwnerType::ResolveID($entityTypeName);
				if (\CCrmOwnerType::isPossibleDynamicTypeId($typeId))
				{
					$factory = Service\Container::getInstance()->getFactory($typeId);
					if ($factory)
					{
						if (
							$viewMode === ViewMode::MODE_DEADLINES
							&& !$factory->isListViewSupported(Service\Router::LIST_VIEW_DEADLINES)
						)
						{
							// no deadline-oriented read-model for this type: fail loudly instead of
							// silently falling back to the stage-based one
							return null;
						}

						$alias = $viewMode === ViewMode::MODE_ACTIVITIES
							? 'crm.kanban.entity.dynamic.activities'
							: 'crm.kanban.entity.dynamic';

						if (ServiceLocator::getInstance()->has($alias))
						{
							$instance = clone ServiceLocator::getInstance()->get($alias);
						}
						else
						{
							$instance = ServiceLocator::getInstance()->get($alias);
						}
						$instance->setFactory($factory);
					}
				}
			}
			static::$instances[$instanceId] = $instance;
		}

		return static::$instances[$instanceId];
	}

	/**
	 * @param array|null $data
	 * @param array|null $params
	 * @return array
	 */
	public function createPullItem(?array $data = null, ?array $params = null): array
	{
		// The message is read by everybody who watches the list, and the hit is served to the author of the
		// change: the full item is built for nobody in particular, so a heading cut for the author is not
		// taken for the whole one.
		$message = LegacyRowConcealment::forNoReader(
			fn (): array => $this->buildPullItem($this->prepareItemCommonFields($data)),
		);

		$configuredKeys = $this->getConfiguredSystemFieldKeys($data['CATEGORY_ID'] ?? null);
		if ($configuredKeys === [])
		{
			return $message;
		}

		// Emptying a key that carries no value changes no input, so the item is not built a second time:
		// the message differs from the full one by the configured keys of the raw data alone.
		$carriedKeys = array_filter(
			array_intersect_key($data, $configuredKeys),
			static fn (mixed $value): bool => $value !== null,
		);
		if ($carriedKeys === [])
		{
			$message['rawData'] = array_diff_key($message['rawData'], $configuredKeys);

			return $message;
		}

		// The value of a key the cut changed is left out of the message rather than emptied: the client
		// copies only the keys it gets, so the tile of a reader who may see the field keeps its value.
		$cutMessage = $this->buildPullItem($this->prepareItemCommonFields(array_merge(
			$data,
			array_fill_keys(array_keys($carriedKeys), null),
		)));
		foreach ($cutMessage['data'] as $key => $value)
		{
			if ($value !== ($message['data'][$key] ?? null))
			{
				unset($cutMessage['data'][$key]);
			}
		}
		// A configured key stays out of the raw data so its value reaches no one it is closed to;
		// the client cannot tell a missing key from an empty one.
		foreach ($cutMessage['rawData'] as $key => $value)
		{
			if (isset($configuredKeys[$key]) || $value !== ($message['rawData'][$key] ?? null))
			{
				unset($cutMessage['rawData'][$key]);
			}
		}

		return $cutMessage;
	}

	/**
	 * The keys of the row of an item whose fields carry a setting of the availability, whoever it closes
	 * them to (TPL-60, [P3.T3]).
	 *
	 * The message of the push channel is built once, before its addressees are known, and the channel of
	 * an item goes to the watchers of a tag without any list of them - the addressees cannot be grouped by
	 * what is closed to them. A configured field leaves the message for everybody, and the tile of a reader
	 * who may see it gets the value with the next ordinary load. An entity type with no setting at all keeps
	 * the full message.
	 *
	 * @return array<string, true>
	 */
	private function getConfiguredSystemFieldKeys(mixed $categoryId): array
	{
		$entityTypeId = $this->getTypeId();
		if (!EntityType::isValid($entityTypeId))
		{
			return [];
		}

		$keys = [];
		$names = (new LegacySurfaceGuard())->configuredNames(
			EntityType::fromId($entityTypeId),
			is_numeric($categoryId) && (int)$categoryId >= 0 ? [(int)$categoryId] : null,
			NameDictionary::Legacy,
		);
		foreach ($names as $name)
		{
			$keys[$name] = true;
			$keys['~' . $name] = true;
		}

		return $keys;
	}

	private function buildPullItem(array $data): array
	{
		return [
			'id'=> $data['ID'],
			'data' => [
				'id' =>  $data['ID'],
				'name' => HtmlFilter::encode($data['TITLE'] ?: '#' . $data['ID']),
				'link' => $this->getUrl($data['ID']),
				'columnId' => $this->getColumnId($data),
				'price' => $data['PRICE'],
				'price_formatted' => $data['PRICE_FORMATTED'],
				'date' => $data['DATE_FORMATTED'],
				'categoryId' => $data['CATEGORY_ID'] ?? null,
				'sort' => $this->prepareItemSort($data),
				'lastActivity' => $this->prepareItemLastActivity($data),
			],
			'rawData' => $data // @todo get only visible values for current user
		];
	}

	public function getUrlTemplate(): string
	{
		$entityName = mb_strtoupper($this->getTypeName());
		$pathKey = 'PATH_TO_' . $entityName . '_DETAILS';
		$url = \CrmCheckPath($pathKey, '', '');
		if (
			$url === ''
			|| !\CCrmOwnerType::IsSliderEnabled($this->getTypeId())
		)
		{
			$pathKey = 'PATH_TO_' . $entityName . '_SHOW';
			$url = \CrmCheckPath($pathKey, '', '');
		}

		return $url ?? '';
	}

	/**
	 * @param int $id
	 * @return mixed
	 */
	protected function getUrl(int $id)
	{
		return str_replace(
			static::PATH_MARKERS,
			$id,
			$this->getUrlTemplate()
		);
	}

	/**
	 * @param array $data
	 * @return string
	 */
	public function getColumnId(array $data): string
	{
		return ($data[$this->getStageFieldName()] ?? '');
	}

	/**
	 * @param array|null $fields
	 * @param array|null $params
	 * @return array
	 */
	public function createPullStage(?array $fields = null, ?array $params = null): array
	{
		$statusId = (string)($fields['STATUS_ID'] ?? '');
		$categoryId = $fields['CATEGORY_ID'] ?? null;

		return [
			'id' => $statusId,
			'statusId' => $statusId,
			'entityId' => (string)($fields['ENTITY_ID'] ?? ''),
			'sort' => (int)($fields['SORT'] ?? 0),
			'name' => (string)($fields['NAME'] ?? ''),
			'name_init' => (string)($fields['NAME_INIT'] ?? ''),
			'color' => (string)($fields['COLOR'] ?? ''),
			'semantics' => $fields['SEMANTICS'] ?? null,
			'type' => $this->getStageType($fields['SEMANTICS'] ?? null),
			'categoryId' => $categoryId === null ? null : (int)$categoryId,
			'description' => (string)($fields['DESCRIPTION'] ?? ''),
		];
	}

	public function createPullStageByObj(EO_Status $stage): array
	{
		$statusId = $stage->getStatusId() ?? '';
		$categoryId = $stage->getCategoryId();

		return [
			'id' => $statusId,
			'statusId' => $statusId,
			'entityId' => $stage->getEntityId() ?? '',
			'sort' => $stage->getSort() ?? 0,
			'name' => $stage->getName() ?? '',
			'name_init' => $stage->getNameInit(),
			'color' => $stage->getColor() ?? '',
			'semantics' => $stage->getSemantics(),
			'type' => $this->getStageType($stage->getSemantics()),
			'categoryId' => $categoryId === null ? null : (int)$categoryId,
			'description' => $stage->getDescription() ?? '',
		];
	}

	private function getStageType(?string $semantics): string
	{
		if ($semantics === PhaseSemantics::SUCCESS)
		{
			return 'WIN';
		}

		if ($semantics === PhaseSemantics::FAILURE)
		{
			return 'LOOSE';
		}

		return 'PROGRESS';
	}

	/**
	 * @param bool $clearCache Clear static cache.
	 * @param string|null $context
	 * @return Field[]
	 */
	public function getDisplayedFieldsList(bool $clearCache = false, ?string $context = null): array
	{
		if (is_array($this->displayedFields) && !$clearCache)
		{
			return $this->displayedFields;
		}

		$this->displayedFields = [];

		$visibleFields = $this->getAdditionalSelectFields();
		$baseFields = $this->getBaseFields();
		$this->prepareBaseFields($baseFields);

		$userFields = $this->getUserFields();
		$extraFields = $this->getExtraDisplayedFields();
		$dateFormat = $this->dateFormatter->getDateFormat('full');

		foreach ($visibleFields as $fieldId => $title)
		{
			if (isset($extraFields[$fieldId]) && $extraFields[$fieldId] instanceof Field)
			{
				$this->displayedFields[$fieldId] = $extraFields[$fieldId];
			}
			elseif (isset($baseFields[$fieldId]))
			{
				$this->prepareValueType($fieldId, $baseFields[$fieldId]);
				$this->displayedFields[$fieldId] = Field::createFromBaseField($fieldId, $baseFields[$fieldId]);
			}
			elseif (isset($userFields[$fieldId]))
			{
				$this->displayedFields[$fieldId] = Field::createFromUserField($fieldId, $userFields[$fieldId]);
			}
			else
			{
				$this->displayedFields[$fieldId] =
					(Field::createByType('string', $fieldId))
					->setTitle($title)
				;
			}

			if ($title !== '')
			{
				$this->displayedFields[$fieldId]->setTitle($title);
			}
			if (in_array($this->displayedFields[$fieldId]->getType(), ['date', 'datetime']))
			{
				$fieldDateFormat = in_array($fieldId, [
					'DATE_CREATE',
					'DATE_MODIFY',
					'DATE_INSERT',
					'DATE_UPDATE',
					'CONTACT_DATE_CREATE',
					'CONTACT_DATE_MODIFY',
					'COMPANY_DATE_CREATE',
					'COMPANY_DATE_MODIFY',
					Item::FIELD_NAME_CREATED_TIME,
					Item::FIELD_NAME_UPDATED_TIME,
				], true) && $this->shouldUseListDateTimeFormat()
						? \CCrmDateTimeHelper::getDefaultDateTimeFormat()
						: $dateFormat;
				$this->displayedFields[$fieldId]->addDisplayParam('DATETIME_FORMAT', $fieldDateFormat);
			}
			if ($fieldId === $this->getAssignedByFieldName())
			{
				$this->displayedFields[$fieldId]->addDisplayParam('AS_ARRAY', true);
			}
		}

		$context = ($context ?? Field::KANBAN_CONTEXT);
		foreach ($this->displayedFields as $field)
		{
			$field->setContext($context);
		}

		return $this->displayedFields;
	}

	/*
	 * If the field name in the entity differs from the field name in the base Bitrix\Crm\Item,
	 * but the field needs to be processed according to its type in the getDisplayedFieldsList method,
	 * then add the field to $baseFields with its real name from the current entity
	 */
	private function prepareBaseFields(array &$baseFields): void
	{
		$additionalFieldNames = $this->getAdditionalBaseFieldNames();
		if ($this->shouldUseListDateTimeFormat())
		{
			$additionalFieldNames[] = Item::FIELD_NAME_CREATED_TIME;
			$additionalFieldNames[] = Item::FIELD_NAME_UPDATED_TIME;
		}

		$map = $this->factory?->getFieldsMap() ?? [];

		foreach ($map as $entityFieldName => $entityTypeFieldName)
		{
			if (
				!in_array($entityFieldName, $additionalFieldNames, true)
				|| $entityFieldName === $entityTypeFieldName
				|| !isset($baseFields[$entityFieldName])
			)
			{
				continue;
			}

			$baseFields[$entityTypeFieldName] = $baseFields[$entityFieldName];
			unset($baseFields[$entityFieldName]);
		}
	}

	protected function getAdditionalBaseFieldNames(): array
	{
		return [Item::FIELD_NAME_MOVED_BY];
	}

	/**
	 * @param string $id
	 * @param array $fieldInfo
	 */
	protected function prepareValueType(string $id, array &$fieldInfo): void
	{
		if ($id === 'OPPORTUNITY')
		{
			$fieldInfo['TYPE'] = 'money';
		}
		else
		{
			$fieldInfo['TYPE'] = ($fieldInfo['TYPE'] ?? 'string');
		}
	}

	/**
	 * @return Field[]
	 */
	protected function getExtraDisplayedFields()
	{
		$result = [];
		$factory = Container::getInstance()->getFactory($this->getTypeId());
		if (!$factory)
		{
			return $result;
		}

		if ($factory->isClientFieldsEnabled())
		{
			$contactDataProvider = $this->getContactDataProvider();
			$companyDataProvider = $this->getCompanyDataProvider();

			$result = array_merge(
				$result,
				$contactDataProvider->getDisplayFields(),
				$companyDataProvider->getDisplayFields(),
			);
		}

		if ($factory->isObserversEnabled())
		{
			$observerFieldCode = \CCrmOwnerType::isUseDynamicTypeBasedApproach($this->getTypeId())
				? Item::FIELD_NAME_OBSERVERS
				: 'OBSERVER';
			$result[$observerFieldCode] =
				(Field::createByType('user', $observerFieldCode))
					->setIsMultiple(true)
			;
		}

		if ($factory->isCrmTrackingEnabled())
		{
			$result['TRACKING_SOURCE_ID'] = Field::createByType('string', 'TRACKING_SOURCE_ID');
		}

		if ($factory->isClientEnabled())
		{
			$result['CLIENT'] = (Field::createByType('string', 'CLIENT'))
				->setTitle(Loc::getMessage('CRM_COMMON_CLIENT'))
			;
		}

		return $result;
	}

	/**
	 * @return array
	 */
	public static function getPathMarkers(): array
	{
		return static::PATH_MARKERS;
	}

	/**
	 * Settings for JS of the kanban
	 *
	 * @return array
	 */
	public function getTypeInfo(): array
	{
		return [
			'disableMoveToWin' => false,
			'canShowPopupForLeadConvert' => false,
			'showTotalPrice' => $this->isTotalPriceSupported(),
			'showPersonalSetStatusNotCompletedText' => false,
			'hasPlusButtonTitle' => false,
			'useFactoryBasedApproach' => false,
			'hasRestictionToMoveToWinColumn' => false,
			'useRequiredVisibleFields' => false,
			'isQuickEditorEnabled' => $this->isInlineEditorSupported(),
			// the plus button of a column has no markup of ours to read attributes from, so the
			// decision reaches it as data: null or the smart process and the form to open
			'createByForm' => (new Service\StartCatalog\CreateByForm())->getOpenParameters($this->getTypeId()),
			'isRecyclebinEnabled' => false,

			'canUseIgnoreItemInPanel' => false,
			'canUseCreateTaskInPanel' => false,
			'canUseCallListInPanel' => false,
			'canUseMergeInPanel' => false,
			'canUseRestartAutomationInPanel' => $this->isRestartAutomationSupported(),

			'stageIdKey' => 'STAGE_ID',
			'defaultQuickFormFields' => ['TITLE', 'OPPORTUNITY_WITH_CURRENCY', 'CLIENT'],
			'kanbanItemClassName' => 'crm-kanban-item',
		];
	}

	public function appendClientData(array &$items, array $visibleFields): void
	{
		if (!$this->hasClientFields())
		{
			return;
		}

		$contactDataProvider = $this->getContactDataProvider();
		$contactDataProvider->addFieldsToSelect([
			'NAME',
			'LAST_NAME',
			'SECOND_NAME',
			'HONORIFIC',
		]);
		$contactDataProvider->appendResult($items, $visibleFields);

		$companyDataProvider = $this->getCompanyDataProvider();
		$companyDataProvider->addFieldsToSelect([
			'TITLE',
		]);
		$companyDataProvider->appendResult($items, $visibleFields);
	}

	public function appendMultiFieldData(array &$items, array $allowedTypes): void
	{
		if ($this->isOwnerAwareMultiFieldsFormat())
		{
			$this->appendOwnerAwareMultiFieldData($items, $allowedTypes);

			return;
		}

		if ($this->hasOwnMultiFields())
		{
			$multifieldValues = $this->loadMultiFields(
				array_keys($items),
				mb_strtoupper($this->getOwnMultiFieldsClientType()),
				$allowedTypes
			);

			$items = $this->addMultiFieldValues($items, $multifieldValues);
		}
		if ($this->hasClientFields())
		{
			$contacts = [];
			$companies = [];
			foreach ($items as $itemId => $item)
			{
				if (isset($item['contactId']))
				{
					$contacts[$itemId] = $item['contactId'];
				}
				if (isset($item['companyId']))
				{
					$companies[$itemId] = $item['companyId'];
				}
			}

			$accessItem = Container::getInstance()->getUserPermissions()->item();
			$accessItem->preloadPermissionAttributes(\CCrmOwnerType::Contact, $contacts);
			$accessItem->preloadPermissionAttributes(\CCrmOwnerType::Company, $companies);

			$contacts = array_filter(
				$contacts,
				static fn ($contactId) => $accessItem->canRead(\CCrmOwnerType::Contact, $contactId),
			);

			$companies = array_filter(
				$companies,
				static fn ($companyId) => $accessItem->canRead(\CCrmOwnerType::Company, $companyId),
			);

			$items = $this->addClientMultiFieldValues($items, $allowedTypes, $contacts, \CCrmOwnerType::Contact);
			$items = $this->addClientMultiFieldValues($items, $allowedTypes, $companies, \CCrmOwnerType::Company);
		}
	}

	protected function isOwnerAwareMultiFieldsFormat(): bool
	{
		return false;
	}

	private function appendOwnerAwareMultiFieldData(array &$items, array $allowedTypes): void
	{
		if (empty($items) || empty($allowedTypes))
		{
			return;
		}

		$allowedTypes = array_map('strtoupper', $allowedTypes);
		$entityTypeId = $this->getTypeId();
		$collections = Container::getInstance()->getMultifieldStorage()->getForMultipleOwners(
			$entityTypeId,
			array_keys($items),
		);
		foreach ($collections as $itemId => $collection)
		{
			$values = $collection->getAll();
			usort($values, static fn ($left, $right) => $left->getId() <=> $right->getId());
			foreach ($values as $value)
			{
				if (!in_array($value->getTypeId(), $allowedTypes, true))
				{
					continue;
				}

				$code = mb_strtolower($value->getTypeId());
				$items[$itemId][$code]['own'][] = [
					'value' => htmlspecialcharsbx($value->getValue()),
					'title' => \CCrmFieldMulti::GetEntityNameByComplex($value->getComplexId(), false),
					'owner' => ['entityTypeId' => $entityTypeId, 'id' => (int)$itemId],
				];
				$items[$itemId]['required_fm'][$value->getTypeId()] = false;
			}
		}

		if (!$this->hasClientFields())
		{
			return;
		}

		$accessItem = Container::getInstance()->getUserPermissions()->item();
		foreach ([\CCrmOwnerType::Contact => 'contact', \CCrmOwnerType::Company => 'company'] as $typeId => $group)
		{
			$clientIds = [];
			foreach ($items as $itemId => $item)
			{
				if (isset($item[$group . 'Id']))
				{
					$clientIds[$itemId] = (int)$item[$group . 'Id'];
				}
			}
			$accessItem->preloadPermissionAttributes($typeId, $clientIds);
			$clientIds = array_filter($clientIds, static fn ($id) => $accessItem->canRead($typeId, $id));
			$clientValues = $this->loadMultiFields(
				array_values($clientIds),
				\CCrmOwnerType::ResolveName($typeId),
				$allowedTypes,
			);
			foreach ($clientIds as $itemId => $clientId)
			{
				foreach ($clientValues[$clientId] ?? [] as $code => $values)
				{
					foreach ($values as $value)
					{
						$value['owner'] = ['entityTypeId' => $typeId, 'id' => $clientId];
						$items[$itemId][$code][$group][] = $value;
					}
				}
			}
		}
	}

	public function getFieldsRestrictionsEngine(): string
	{
		return $this->fieldRestrictionManager->fetchRestrictedFieldsEngine(
			$this->getGridId(),
			[],
			$this->getFilter()
		);
	}

	public function getFieldsRestrictions(): array
	{
		return $this->fieldRestrictionManager->getFilterFields(
			$this->getGridId(),
			[],
			$this->getFilter()
		);
	}

	protected function getClientFieldsPreparer(): ClientFieldsPreparer
	{
		if (!$this->clientFieldsPreparer)
		{
			$this->clientFieldsPreparer = new ClientFieldsPreparer(
				$this->getContactDataProvider(),
				$this->getCompanyDataProvider(),
				ClientDataProvider::getPriorityEntityTypeId(),
			);
		}

		return $this->clientFieldsPreparer;
	}

	protected function getContactDataProvider()
	{
		if (!$this->contactDataProvider)
		{
			$this->contactDataProvider = new KanbanDataProvider(\CCrmOwnerType::Contact);
			$this->contactDataProvider->setGridId($this->getGridId());
		}

		return $this->withTheOwnerOfTheRows($this->contactDataProvider);
	}

	/**
	 * The provider of a client learns whose rows it serves every time it is asked for: the instance lives
	 * across the pipelines and the readers of a request, and a closed binding takes the client away whole.
	 */
	private function withTheOwnerOfTheRows(ClientDataProvider $provider): ClientDataProvider
	{
		$entityTypeId = $this->getTypeId();
		if (EntityType::isValid($entityTypeId))
		{
			$categoryId = $this->getCategoryIdOfAvailability();
			$provider->setOwner(
				EntityType::fromId($entityTypeId),
				$categoryId === null ? null : [$categoryId],
				Container::getInstance()->getContext()->getUserId(),
			);
		}

		return $provider;
	}

	protected function getCompanyDataProvider()
	{
		if (!$this->companyDataProvider)
		{
			$this->companyDataProvider = new KanbanDataProvider(\CCrmOwnerType::Company);
			$this->companyDataProvider->setGridId($this->getGridId());
		}

		return $this->withTheOwnerOfTheRows($this->companyDataProvider);
	}

	protected function loadMultiFields(array $elementIds, string $entityTypeName, array $allowedTypes): array
	{
		$result = [];

		if (empty($elementIds) || empty($allowedTypes))
		{
			return $result;
		}

		$items = \CCrmFieldMulti::GetListEx($this->isOwnerAwareMultiFieldsFormat() ? ['ID' => 'ASC'] : [], [
			'=ENTITY_ID' => $entityTypeName,
			'@ELEMENT_ID' => $elementIds,
			'@TYPE_ID' => array_map( 'strtoupper', $allowedTypes),
		]);

		$closedTypeIdsByElement = $this->getClosedMultifieldTypeIds($entityTypeName, $elementIds);
		while ($multifield = $items->fetch())
		{
			if (in_array($multifield['TYPE_ID'], $closedTypeIdsByElement[(int)$multifield['ELEMENT_ID']] ?? [], true))
			{
				continue;
			}

			$value = $multifield['VALUE'];
			$elementId = $multifield['ELEMENT_ID'];
			$complexId = $multifield['COMPLEX_ID'];
			$typeId = mb_strtolower($multifield['TYPE_ID']);

			if (!isset($result[$elementId]))
			{
				$result[$elementId] = [];
			}
			if (!isset($result[$elementId][$typeId]))
			{
				$result[$elementId][$typeId] = [];
			}
			$result[$elementId][$typeId][] = [
				'value' => htmlspecialcharsbx($value),
				'title' => \CCrmFieldMulti::GetEntityNameByComplex($complexId, false),
			];
		}

		return $result;
	}

	/**
	 * The types of a multifield closed to the current user in each of the records, every record by its own
	 * pipeline (API-30, ALG-32): the owner of the value decides, not the board it is shown on. The desktop
	 * and the mobile boards both load the values here.
	 *
	 * @param int[] $elementIds
	 * @return array<int, list<string>>
	 */
	private function getClosedMultifieldTypeIds(string $entityTypeName, array $elementIds): array
	{
		$entityTypeId = \CCrmOwnerType::ResolveID($entityTypeName);
		if (!EntityType::isValid($entityTypeId))
		{
			return [];
		}

		return ServiceLocator::getInstance()->get(MultifieldAvailability::class)->unavailableTypeIdsByElement(
			EntityType::fromId($entityTypeId),
			$elementIds,
			Container::getInstance()->getContext()->getUserId(),
		);
	}

	protected function addMultiFieldValues(array $items, array $multifieldValues, int $entityTypeId = null): array
	{
		$isOpenLinesInstalled = \Bitrix\Main\ModuleManager::isModuleInstalled('imopenlines');
		$clientType = $entityTypeId ? mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId)) : '';

		foreach ($items as $itemId => $item)
		{
			$itemMultifieldValues = $multifieldValues[$itemId] ?? [];
			foreach ($itemMultifieldValues as $code => $values)
			{
				if($clientType)
				{
					$item[$code][$clientType] = $values;
				}
				else
				{
					$item[$code] = $values;
				}
				$item['required_fm'][mb_strtoupper($code)] = false;
			}

			$items[$itemId] = $item;
		}

		return $items;
	}

	protected function addClientMultiFieldValues(
		array $items,
		array $allowedTypes,
		array $clientIds,
		int $clientEntityTypeId
	): array
	{
		$clientsMultiFields = $this->loadMultiFields(
			array_values($clientIds),
			\CCrmOwnerType::ResolveName($clientEntityTypeId),
			$allowedTypes
		);
		$adaptedMultiFields = [];
		foreach ($clientIds as $itemId => $contactId)
		{
			$adaptedMultiFields[$itemId] = $clientsMultiFields[$contactId] ?? [];
		}

		return $this->addMultiFieldValues($items, $adaptedMultiFields, $clientEntityTypeId);
	}

	protected function loadObserversByEntityIds(array $entityIds): array
	{
		if (empty($entityIds))
		{
			return [];
		}
		$items = ObserverTable::getList([
			'select' => [
				'USER_ID', 'ENTITY_ID'
			],
			'filter' => [
				'=ENTITY_TYPE_ID' => $this->getTypeId(),
				'=ENTITY_ID' => $entityIds,
			],
			'order' => [
				'SORT' => 'ASC'
			]
		]);
		$observers = [];
		while ($item = $items->fetch())
		{
			if (!isset($observers[$item['ENTITY_ID']]))
			{
				$observers[$item['ENTITY_ID']] = [];
			}
			$observers[$item['ENTITY_ID']][] = $item['USER_ID'];
		}

		return $observers;
	}

	protected function loadTracesByEntityIds(array $entityIds): array
	{
		if (empty($entityIds))
		{
			return [];
		}

		$traces = [];
		$traceEntities = [];

		$actualSources = \Bitrix\Crm\Tracking\Provider::getActualSources();
		$actualSources = array_combine(
			array_column($actualSources, 'ID'),
			array_values($actualSources)
		);

		$channelNames = \Bitrix\Crm\Tracking\Channel\Factory::getNames();

		// get the actual trace of each entity, the one the details card shows
		$actualTraceIds = \Bitrix\Crm\Tracking\EntityTrace::getActualTraceIds($this->getTypeId(), $entityIds);
		foreach ($actualTraceIds as $entityId => $traceId)
		{
			$traces[$entityId] = ['ENTITY_ID' => $entityId, 'TRACE_ID' => $traceId];
			$traceEntities[$traceId] = [];
		}

		if (!$traceEntities)
		{
			return [];
		}

		// fill paths for traces
		$res = \Bitrix\Crm\Tracking\Internals\TraceTable::getList([
			'select' => [
				'ID', 'SOURCE_ID',
			],
			'filter' => [
				'=ID' => array_keys($traceEntities),
			],
		]);
		while ($row = $res->fetch())
		{
			if (
				$row['SOURCE_ID'] &&
				isset($actualSources[$row['SOURCE_ID']])
			)
			{
				$source = $actualSources[$row['SOURCE_ID']];
				$traceEntities[$row['ID']] = [
					'NAME' => $source['NAME'],
					'DESC' => $source['DESCRIPTION'],
					'ICON' => $source['ICON_CLASS'],
					'ICON_COLOR' => $source['ICON_COLOR'],
					'IS_SOURCE' => true,
				];
			}
		}

		// additional filling
		$res = \Bitrix\Crm\Tracking\Internals\TraceChannelTable::getList([
			'select' => [
				'TRACE_ID', 'CODE',
			],
			'filter' => [
				'TRACE_ID' => array_keys($traceEntities),
			],
		]);
		while ($row = $res->fetch())
		{
			$traceEntities[$row['TRACE_ID']] = [
				'NAME' => $channelNames[$row['CODE']] ?? \Bitrix\Crm\Tracking\Channel\Base::getNameByCode($row['CODE']),
				'DESC' => '',
				'ICON' => '',
				'ICON_COLOR' => '',
				'IS_SOURCE' => true,
			];
		}

		// fill entities by full path
		foreach ($traces as $id => $trace)
		{
			if (isset($traceEntities[$trace['TRACE_ID']]))
			{
				$traces[$id] = $traceEntities[$trace['TRACE_ID']]['NAME'];
			}
			else
			{
				unset($traces[$id]);
			}
		}

		return $traces;
	}

	/**
	 * @return array
	 */
	public function getSemanticIds(): array
	{
		return [];
	}

	public function shouldShowFinalStagesWithDefaultFilter(): bool
	{
		return false;
	}

	public function shouldShowFinalStagesWithEmptyFilter(): bool
	{
		return $this->shouldShowFinalStagesWithDefaultFilter();
	}

	public function getAllowStages(array $filter = []): array
	{
		return [];
	}

	public function setContactDataProvider(ClientDataProvider $dataProvider): self
	{
		$this->contactDataProvider = $dataProvider;

		return $this;
	}

	public function setCompanyDataProvider(ClientDataProvider $dataProvider): self
	{
		$this->companyDataProvider = $dataProvider;

		return $this;
	}

	public function prepareFilter(array &$filter, ?string $viewMode = null): void
	{
		// may be implemented in child class
	}

	/**
	 * Apply filter fields that have to transform to sql query
	 * @param array $filter
	 * @return void
	 * @throws \Bitrix\Main\NotSupportedException
	 */
	public function applySubQueryBasedFilters(array &$filter, ?string $viewMode = null): void
	{
		$filterFactory = Container::getInstance()->getFilterFactory();
		$provider = $filterFactory->getDataProvider(
			$filterFactory::getSettingsByGridId($this->getTypeId(), $this->getGridId()),
		);

		// counters
		if ($this->isActivityCountersFilterSupported())
		{
			$this->applyCountersFilter($filter, $provider);
		}

		if ($provider instanceof Filter\EntityDataProvider && $viewMode !== ViewMode::MODE_ACTIVITIES)
		{
			$provider->applyActivityResponsibleFilter($this->getTypeId(), $filter);
		}

		$provider->applyActivityFastSearchFilter($this->getTypeId(), $filter);
	}

	public function applyCountersFilter(array &$filter, DataProvider $provider): void
	{
		if (!$this->isActivityCountersFilterSupported())
		{
			return;
		}

		if ($provider instanceof Filter\EntityDataProvider)
		{
			$provider->applyCounterFilter(
				$this->getTypeId(),
				$filter,
				EntityCounter::internalizeExtras($_REQUEST)
			);
		}
	}

	public function getSortSettings(): Sort\Settings
	{
		if (\Bitrix\Crm\Settings\Crm::isUniversalActivityScenarioEnabled() && $this->isLastActivityEnabled())
		{
			$currentSort = (string)\CUserOptions::GetOption(static::OPTION_CATEGORY, $this->getCurrentSortOptionName());
			if (!Sort\Type::isDefined($currentSort))
			{
				$currentSort = $this->getDefaultSortType();
			}
		}
		else
		{
			$currentSort = Sort\Type::BY_ID;
		}

		return new Sort\Settings($this->getSupportedSortTypes(), $currentSort);
	}

	protected function getCurrentSortOptionName(): string
	{
		$typePostfix = mb_strtolower($this->getTypeName()) . '_' . $this->categoryId;

		return (static::OPTION_NAME_CURRENT_SORT_PREFIX . $typePostfix);
	}

	protected function getDefaultSortType(): string
	{
		if ($this->isLastActivitySupported())
		{
			return Sort\Type::BY_LAST_ACTIVITY_TIME;
		}

		return Sort\Type::BY_ID;
	}

	protected function getSupportedSortTypes(): array
	{
		$types = [Sort\Type::BY_ID];

		if ($this->isLastActivitySupported())
		{
			$types[] = Sort\Type::BY_LAST_ACTIVITY_TIME;
		}

		return $types;
	}

	final public function setCurrentSortType(string $sortType): Result
	{
		$result = new Result();

		if (!Sort\Type::isDefined($sortType))
		{
			return $result->addError(
				new Error('Sort type is invalid'),
			);
		}

		if (!in_array($sortType, $this->getSupportedSortTypes(), true))
		{
			return $result->addError(
				new Error('Sort type is not supported by this entity'),
			);
		}

		$isSuccess = \CUserOptions::SetOption(static::OPTION_CATEGORY, $this->getCurrentSortOptionName(), $sortType);
		if (!$isSuccess)
		{
			return $result->addError(
				new Error('Sort type saving failed for unknown reason'),
			);
		}

		return $result;
	}

	final public function prepareItemSort(array $rawRow): array
	{
		$sort = [];

		$lastActivityTimeAsString = $rawRow[Item::FIELD_NAME_LAST_ACTIVITY_TIME] ?? null;
		if (is_string($lastActivityTimeAsString))
		{
			try
			{
				// time was converted automatically to user time on the DB read
				$lastActivityTime = DateTime::createFromUserTime($lastActivityTimeAsString);
			}
			catch (\Throwable $throwable)
			{
				$lastActivityTime = null;
			}

			if ($lastActivityTime)
			{
				// in server timezone
				$sort['lastActivityTimestamp'] = $lastActivityTime->getTimestamp();
			}
		}

		$sort['id'] = (int)($rawRow['ID'] ?? 0);

		return $sort;
	}

	/**
	 * @param Array<string, mixed> $rawRow
	 * @return Array<string, mixed>|null
	 */
	final public function prepareItemLastActivity(array $rawRow): ?array
	{
		$id = (int)($rawRow['ID'] ?? null);
		if ($id <= 0)
		{
			return null;
		}

		$info = $this->prepareMultipleItemsLastActivity([$rawRow]);

		return $info[$id] ?? null;
	}

	/**
	 * @param Array<Array<string, mixed>> $rawRows
	 * @param bool $shortUserInfo
	 * @return Array<int, Array<string, mixed>>
	 */
	final public function prepareMultipleItemsLastActivity(array $rawRows, bool $shortUserInfo = false): array
	{
		$allUserIds = [];
		$result = [];
		foreach ($rawRows as $singleRawRow)
		{
			$rowId = (int)($singleRawRow['ID'] ?? null);
			if ($rowId <= 0)
			{
				continue;
			}

			$lastActivityBy = (int)($singleRawRow[Item::FIELD_NAME_LAST_ACTIVITY_BY] ?? null);
			if ($lastActivityBy > 0)
			{
				$allUserIds[$rowId] = $lastActivityBy;
			}

			$lastActivityTimeString = (string)($singleRawRow[Item::FIELD_NAME_LAST_ACTIVITY_TIME] ?? null);

			if ($lastActivityTimeString === '')
			{
				$lastActivityTime = null;
			}
			else
			{
				try
				{
					// time was converted automatically to user time on the DB read
					$lastActivityTime = DateTime::createFromUserTime($lastActivityTimeString);
				}
				catch (\Throwable $throwable)
				{
					$lastActivityTime = null;
				}
			}

			if ($lastActivityTime)
			{
				$result[$rowId]['timestamp'] = $lastActivityTime->toUserTime()->getTimestamp();
			}
		}

		if (!empty($allUserIds))
		{
			$users = Container::getInstance()->getUserBroker()->getBunchByIds(array_unique($allUserIds));

			foreach ($allUserIds as $rowId => $userId)
			{
				$user = $users[$userId] ?? null;
				if ($user)
				{
					$result[$rowId]['user'] = [
						'id' => $userId,
					];

					if ($shortUserInfo)
					{
						continue;
					}

					$result[$rowId]['user']['link'] = $user['SHOW_URL'] ?? null;
					$result[$rowId]['user']['picture'] = $user['PHOTO_URL'] ?? null;
				}
			}
		}

		return $result;
	}

	final public function prepareMultipleItemsPingSettings(int $entityTypeId, ?int $categoryId = null): array
	{
		if ($entityTypeId <= 0)
		{
			return [];
		}

		$categoryIds = $this->userPermissions->category()->getAvailableForReadingCategoriesIds($this->getTypeId());
		if (empty($categoryIds) || $categoryId > 0)
		{
			$categoryId = $categoryId ?? 0;

			return [
				$categoryId => (new TodoPingSettingsProvider($entityTypeId, $categoryId))->fetchForJsComponent(),
			];
		}

		$result = [];
		foreach ($categoryIds as $categoryId)
		{
			$result[$categoryId] = (new TodoPingSettingsProvider($entityTypeId, $categoryId))
				->fetchForJsComponent()
			;
		}

		return $result;
	}

	public function isLastActivityEnabled(): bool
	{
		return ($this->factory && $this->factory->isLastActivityEnabled());
	}

	private function isLastActivitySupported(): bool
	{
		return ($this->factory && $this->factory->isLastActivitySupported());
	}

	public function isSmartActivityNotificationEnabled(): bool
	{
		return ($this->factory && $this->factory->isSmartActivityNotificationEnabled());
	}

	public function isSmartActivityNotificationSupported(): bool
	{
		return ($this->factory && $this->factory->isSmartActivityNotificationSupported());
	}

	protected function getItemViaLoadedItems(int $id): Result
	{
		$result = new Result();

		$item = ($this->loadedItems[$id] ?? $this->getItem($id));
		if($item)
		{
			$result->setData([
				'item' => $item,
			]);
		}
		else
		{
			$result->addError(new Error($this->getTypeName() . ' not found'));
		}

		return $result;
	}

	/**
	 * Returns true if this entity supports notification about add/update assigned user field.
	 *
	 * @return bool
	 */
	protected function isItemsAssignedNotificationSupported(): bool
	{
		return false;
	}

	public function skipClientField(array $row, string $code): bool
	{
		return false;
	}

	public function appendAdditionalData(array &$rows): void
	{
		// may implement in child class
	}

	public function getCategoriesWithAddPermissions(): array
	{
		$result = [];
		if (!$this->factory->isCategoriesSupported())
		{
			return $result;
		}

		$router = Container::getInstance()->getRouter();
		$categories = $this->factory->getCategories();
		foreach ($categories as $category)
		{
			$categoryId = $category->getId();
			if ($this->userPermissions->category()->canAddItems($category))
			{
				$result[$categoryId] = $category->getData();
				$result[$categoryId]['url'] = $router->getKanbanUrl($this->getTypeId(), $categoryId);
			}
		}

		return $result;
	}

	public function setIsRecurring(bool $isRecurring = true): self
	{
		$this->isRecurring = $isRecurring;

		return $this;
	}

	public function isRecurring(): bool
	{
		return $this->isRecurring;
	}

	public function isFilterOnlyItems(): bool
	{
		return $this->isFilterOnlyItems;
	}

	public function setIsFilterOnlyItems(bool $isFilterOnlyItems): self
	{
		$this->isFilterOnlyItems = $isFilterOnlyItems;

		return $this;
	}
}
