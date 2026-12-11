<?php

namespace Bitrix\Crm\Filter;

use Bitrix\Crm\Activity\LastCommunication\LastCommunicationAvailabilityChecker;
use Bitrix\Crm\Counter\EntityCounterType;
use Bitrix\Crm\Currency;
use Bitrix\Crm\Filter\RelatedEntity\FilterApplier;
use Bitrix\Crm\Integration\Main\UISelector;
use Bitrix\Crm\Item;
use Bitrix\Crm\Model\AssignedTable;
use Bitrix\Crm\Model\LastCommunicationTable;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Recurring\RecurringFieldEditorAdapter;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\ParentFieldManager;
use Bitrix\Crm\StatusTable;
use Bitrix\Crm\UI\EntitySelector;
use Bitrix\Crm\UtmTable;
use Bitrix\Crm\V2\Internal\Service\SystemField\FieldDescriptionResolver;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Grid\Column\Editable\Config;
use Bitrix\Main\Grid\Column\Editable\ListConfig;
use Bitrix\Main\Grid\Editor;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Text\StringHelper;
use CCrmOwnerType;

class ItemDataProvider extends EntityDataProvider
{
	public const DISPLAY_IN_GRID = 'grid';
	public const DISPLAY_IN_FILTER = 'filter';
	public const DISPLAY_ANYWHERE = 'anywhere';

	public const TYPE_STRING = 'string';
	public const TYPE_TEXT = 'text';
	public const TYPE_NUMBER = 'number';
	public const TYPE_USER = 'entity_selector';
	public const TYPE_DATE = 'date';
	public const TYPE_BOOLEAN = 'checkbox';
	public const TYPE_CRM_ENTITY = 'crm_entity';
	public const TYPE_ENTITY_SELECTOR = 'entity_selector';
	public const TYPE_LIST = 'list';
	public const TYPE_PARENT = 'parent';

	public const FIELD_STAGE_SEMANTIC = 'STAGE_SEMANTIC_ID';

	public const ACTIVITY_BLOCK_SORT_FIELD = 'nearest_activity';

	protected const PRESET_ENTITY_SELECTOR = 'preset_entity_selector';
	protected const PRESET_DEST_SELECTOR = 'preset_dest_selector';
	protected const PRESET_DATETIME = 'preset_datetime';
	protected const PRESET_DATE = 'preset_date';
	protected const PRESET_BOOLEAN = 'preset_boolean';
	protected const PRESET_LIST = 'preset_list';

	private const MULTIFIELD_TYPE_IDS = [
		\CCrmFieldMulti::PHONE,
		\CCrmFieldMulti::EMAIL,
		\CCrmFieldMulti::WEB,
		\CCrmFieldMulti::IM,
	];

	/** @var ItemSettings */
	protected $settings;
	/** @var Factory */
	protected $factory;
	protected $stages;
	/** Built from the factory and the settings of this instance, so it must not be cached wider */
	private ?array $fieldsInfo = null;

	public function __construct(ItemSettings $settings, Factory $factory)
	{
		$this->settings = $settings;
		$this->factory = $factory;

		Container::getInstance()->getLocalization()->loadMessages();
	}

	protected function getFieldsInfo(): array
	{
		if (!is_null($this->fieldsInfo))
		{
			return $this->fieldsInfo;
		}

		// todo temporary crutch for smart invoices
		$isSmartInvoice = $this->factory instanceof Factory\SmartInvoice;
		$isSmartDocument = $this->factory instanceof Factory\SmartDocument;
		$isSmartB2eDocument = $this->factory instanceof Factory\SmartB2eDocument;

		$fields = [
			Item::FIELD_NAME_ID => [
				'type' => static::TYPE_NUMBER,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => true,
				'defaultFilter' => false,
			],
			Item::FIELD_NAME_TITLE => [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => true,
				'defaultFilter' => !$isSmartInvoice,
				'editable' => new Config(Item::FIELD_NAME_TITLE, Editor\Types::TEXT),
			],
		];
		if ($isSmartInvoice)
		{
			$fields[Item\SmartInvoice::FIELD_NAME_ACCOUNT_NUMBER] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => true,
				'defaultFilter' => true,
			];
		}
		elseif ($isSmartDocument)
		{
			$fields[Item\SmartDocument::FIELD_NAME_NUMBER] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => true,
				'defaultFilter' => true,
			];
		}
		elseif ($isSmartB2eDocument)
		{
			$fields[Item\SmartB2eDocument::FIELD_NAME_NUMBER] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => true,
				'defaultFilter' => true,
			];
		}
		if ($this->factory instanceof Factory\Dynamic && $this->factory->isPersonEnabled())
		{
			unset($fields[Item::FIELD_NAME_TITLE]['editable']);

			$photoField = $this->factory->getFieldsInfo()['PHOTO'] ?? [];
			if (($photoField['SETTINGS']['DYNAMIC_PERSON_PHOTO'] ?? null) === true)
			{
				$fields['PHOTO'] = [
					'type' => static::TYPE_STRING,
					'displayGrid' => true,
					'displayFilter' => false,
					'defaultGrid' => false,
					'defaultFilter' => false,
					'sortField' => null,
					'customCaption' => $this->factory->getFieldCaption('PHOTO'),
				];
			}

			$fields[Item::FIELD_NAME_LAST_NAME] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
			];
			$fields[Item::FIELD_NAME_NAME] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
			];
			$fields[Item::FIELD_NAME_SECOND_NAME] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
			];
			$fields[Item::FIELD_NAME_HONORIFIC] = [
				'type' => static::TYPE_LIST,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_LIST,
			];
			$fields[Item::FIELD_NAME_BIRTHDATE] = [
				'type' => static::TYPE_DATE,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_DATE,
				'sortField' => Item::FIELD_NAME_BIRTHDATE,
			];
		}

		if ($this->factory->isLinkWithProductsEnabled())
		{
			$fields[Item::FIELD_NAME_PRODUCTS.'.PRODUCT_ID'] = [
				'type' => static::TYPE_ENTITY_SELECTOR,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_ENTITY_SELECTOR,
				'customCaption' => Loc::getMessage('CRM_COMMON_PRODUCTS'),
			];
			$fields['OPPORTUNITY_WITH_CURRENCY'] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => false,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_OPPORTUNITY_WITH_CURRENCY'),
				'sortField' => Item::FIELD_NAME_OPPORTUNITY,
			];
			$fields[Item::FIELD_NAME_OPPORTUNITY] = [
				'type' => static::TYPE_NUMBER,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => true,
				'editable' => new Config(Item::FIELD_NAME_OPPORTUNITY, Editor\Types::NUMBER)
			];
			$fields[Item::FIELD_NAME_CURRENCY_ID] = [
				'type' => static::TYPE_LIST,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_LIST,
				'editable' => new ListConfig(Item::FIELD_NAME_CURRENCY_ID, Currency::getCurrencyList())
			];
		}

		if ($this->factory->isClientEnabled())
		{
			$fields[Item::FIELD_NAME_COMPANY_ID] = [
				'type' => static::TYPE_CRM_ENTITY,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => $isSmartInvoice,
				'filterOptionPreset' => static::PRESET_DEST_SELECTOR,
			];
			$fields[Item::FIELD_NAME_CONTACT_ID] = [
				'type' => static::TYPE_CRM_ENTITY,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => $isSmartInvoice,
				'filterOptionPreset' => static::PRESET_DEST_SELECTOR,
			];
			$fields['CLIENT_INFO'] = [
				'displayGrid' => true,
				'displayFilter' => false,
				'defaultGrid' => false,
				'customCaption' => Loc::getMessage('CRM_COMMON_CLIENT'),
				'sortField' => null,
			];
			$fields['CONTACT.FULL_NAME'] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => false,
				'displayFilter' => true,
				'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_CONTACTS_FULL_NAME'),
			];
			$fields['COMPANY.TITLE'] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => false,
				'displayFilter' => true,
				'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_COMPANY_TITLE'),
			];
		}

		if ($this->factory->isObserversEnabled())
		{
			$fields[Item::FIELD_NAME_OBSERVERS] = [
				'type' => static::TYPE_USER,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'sortField' => null,
				'filterOptionPreset' => static::PRESET_ENTITY_SELECTOR,
			];
		}

		$fields[Item::FIELD_NAME_CREATED_BY] = [
			'type' => static::TYPE_USER,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => true,
			'defaultFilter' => true,
			'filterOptionPreset' => static::PRESET_ENTITY_SELECTOR,
		];
		$fields[Item::FIELD_NAME_CREATED_TIME] = [
			'type' => static::TYPE_DATE,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => false,
			'defaultFilter' => false,
			'filterOptionPreset' => static::PRESET_DATETIME,
		];
		$fields[Item::FIELD_NAME_UPDATED_BY] = [
			'type' => static::TYPE_USER,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => false,
			'defaultFilter' => true,
			'filterOptionPreset' => static::PRESET_ENTITY_SELECTOR,
		];
		$fields[Item::FIELD_NAME_UPDATED_TIME] = [
			'type' => static::TYPE_DATE,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => false,
			'defaultFilter' => false,
			'filterOptionPreset' => static::PRESET_DATETIME,
		];
		$fields[Item::FIELD_NAME_ASSIGNED] = [
			'type' => static::TYPE_USER,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => true,
			'defaultFilter' => true,
			'filterOptionPreset' => static::PRESET_ENTITY_SELECTOR,
		];
		$fields[Item::FIELD_NAME_OPENED] = [
			'type' => static::TYPE_BOOLEAN,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => false,
			'defaultFilter' => false,
			'filterOptionPreset' => static::PRESET_BOOLEAN,
		];
		$fields[Item::FIELD_NAME_WEBFORM_ID] = [
			'type' => static::TYPE_ENTITY_SELECTOR,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => false,
			'defaultFilter' => false,
			'filterOptionPreset' => static::PRESET_ENTITY_SELECTOR,
		];

		if ($this->factory->isLastActivityEnabled())
		{
			$fields[Item::FIELD_NAME_LAST_ACTIVITY_TIME] = [
				'type' => static::TYPE_DATE,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_DATETIME,
			];
		}

		if ($this->factory->isBeginCloseDatesEnabled())
		{
			$fields[Item::FIELD_NAME_BEGIN_DATE] = [
				'type' => static::TYPE_DATE,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => $isSmartInvoice,
				'defaultFilter' => $isSmartInvoice,
				'filterOptionPreset' => static::PRESET_DATE,
				'editable' => new Config(Item::FIELD_NAME_BEGIN_DATE, Editor\Types::DATE),
			];
			$fields[Item::FIELD_NAME_CLOSE_DATE] = [
				'type' => static::TYPE_DATE,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => $isSmartInvoice,
				'defaultFilter' => $isSmartInvoice,
				'filterOptionPreset' => static::PRESET_DATE,
				'editable' => new Config(Item::FIELD_NAME_CLOSE_DATE, Editor\Types::DATE),
			];
		}

		if($this->factory->isStagesEnabled())
		{
			$fields = array_merge(
				$fields,
				[
					Item::FIELD_NAME_MOVED_BY => [
						'type' => static::TYPE_USER,
						'displayGrid' => true,
						'displayFilter' => true,
						'defaultGrid' => false,
						'defaultFilter' => true,
						'filterOptionPreset' => static::PRESET_ENTITY_SELECTOR,
					],
					Item::FIELD_NAME_MOVED_TIME => [
						'type' => static::TYPE_DATE,
						'displayGrid' => true,
						'displayFilter' => true,
						'defaultGrid' => false,
						'defaultFilter' => false,
						'filterOptionPreset' => static::PRESET_DATETIME,
					],
					static::FIELD_STAGE_SEMANTIC => [
						'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_STAGE_SEMANTIC_FILTER_NAME'),
						'type' => static::TYPE_LIST,
						'displayGrid' => false,
						'displayFilter' => true,
						'defaultGrid' => false,
						'defaultFilter' => true,
						'filterOptionPreset' => static::PRESET_LIST,
					],
				]
			);

			$fields = array_merge(
				$fields,
				[
					Item::FIELD_NAME_STAGE_ID => [
						'type' => static::TYPE_LIST,
						'displayGrid' => true,
						'displayFilter' => !$this->isAllItemsCategory(),
						'defaultGrid' => true,
						'defaultFilter' => false,
						'filterOptionPreset' => static::PRESET_LIST,
						'editable' =>
							$this->isAllItemsCategory()
								? null
								: new ListConfig(Item::FIELD_NAME_STAGE_ID, $this->getStageListForEditableColumn())
						,
					],
				]
			);

			$fields[Item::FIELD_NAME_PREVIOUS_STAGE_ID] = [
				'type' => static::TYPE_LIST,
				'displayGrid' => true,
				'displayFilter' => !$this->isAllItemsCategory(),
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_LIST,
			];
		}

		if ($this->factory->isCrmTrackingEnabled())
		{
			$utmFieldInfo = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => false,
				'defaultGrid' => false,
				'defaultFilter' => false,
			];
			foreach (UtmTable::getCodeNames() as $code => $codeName)
			{
				$utmFieldInfo['customCaption'] = $codeName;
				$fields[$code] = $utmFieldInfo;
			}
		}

		if ($this->factory->isMyCompanyEnabled())
		{
			$fields[Item::FIELD_NAME_MYCOMPANY_ID] = [
				'type' => self::TYPE_CRM_ENTITY,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_DEST_SELECTOR,
			];
			$fields[Item::FIELD_NAME_MYCOMPANY.'.TITLE'] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => false,
				'displayFilter' => false,
				'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_MYCOMPANY_TITLE'),
			];
		}

		if ($this->factory->isSourceEnabled())
		{
			$fields[Item::FIELD_NAME_SOURCE_ID] = [
				'type' => static::TYPE_LIST,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_LIST,
				'editable' => new ListConfig(
					Item::FIELD_NAME_SOURCE_ID,
					SourceDataProvider::getListWithEmptyValue(),
				),
			];
			$fields[Item::FIELD_NAME_SOURCE_DESCRIPTION] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
			];
		}

		if ($this->factory->isCategoriesEnabled())
		{
			$fields[Item::FIELD_NAME_CATEGORY_ID] = [
				'type' => static::TYPE_LIST,
				'displayGrid' => true,
				'displayFilter' => $this->isAllItemsCategory(),
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_LIST,
			];
		}

		if ($this->factory->isCountersEnabled()) {
			$fields['ACTIVITY_COUNTER'] = [
				'type' => static::TYPE_LIST,
				'displayGrid' => false,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_LIST,
				'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_ACTIVITY_COUNTER')
			];
		}

		if ($this->factory->isCountersEnabled() && $this->isActivityResponsibleEnabled()) {
			$fields['ACTIVITY_RESPONSIBLE_IDS'] = [
				'type' => static::TYPE_USER,
				'displayGrid' => false,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'filterOptionPreset' => static::PRESET_ENTITY_SELECTOR,
				'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_ACTIVITY_RESPONSIBLE_IDS')
			];
		}

		$fields['ACTIVITY_BLOCK'] = [
			'type' => static::TYPE_STRING,
			'displayGrid' => true,
			'displayFilter' => false,
			'defaultGrid' => false,
			'defaultFilter' => false,
			'sortField' => $this->isActivityBlockSortEnabled() ? static::ACTIVITY_BLOCK_SORT_FIELD : null,
			'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_ACTIVITY_BLOCK'),
		];

		if (LastCommunicationAvailabilityChecker::getInstance()->isEnabled())
		{
			[$code, $name] = LastCommunicationTable::getLastStateCodeName();
			$fields[$code] = [
				'type' => static::TYPE_DATE,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'sortField' => $code,
				'customCaption' => $name,
			];
		}

		if ($this->factory->isMultiFieldsEnabled())
		{
			$this->appendMultifieldFields($fields);
		}

		if ($this->settings->isRecurring())
		{
			$this->appendRecurringFields($fields);
		}

		$this->addParentFieldsInfo($fields);

		return $this->fieldsInfo = $fields;
	}

	private function appendMultifieldFields(array &$fields): void
	{
		foreach (self::MULTIFIELD_TYPE_IDS as $typeId)
		{
			$fields[$typeId] = [
				'type' => static::TYPE_STRING,
				'displayGrid' => CCrmOwnerType::isPossibleDynamicTypeId($this->getEntityTypeId()),
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'customCaption' => \CCrmFieldMulti::GetEntityTypeCaption($typeId),
				'editable' => false,
				'sortField' => null,
			];
		}

		$fieldsCollection = $this->factory->getFieldsCollection();
		foreach ([Item::FIELD_NAME_HAS_PHONE, Item::FIELD_NAME_HAS_EMAIL, Item::FIELD_NAME_HAS_IMOL] as $fieldName)
		{
			if ($fieldsCollection->hasField($fieldName))
			{
				$fields[$fieldName] = [
					'type' => static::TYPE_BOOLEAN,
					'displayGrid' => false,
					'displayFilter' => true,
					'defaultGrid' => false,
					'defaultFilter' => false,
					'filterOptionPreset' => static::PRESET_BOOLEAN,
				];
			}
		}
	}

	protected function appendRecurringFields(array &$fields): void
	{
		$fields[RecurringFieldEditorAdapter::RECURRING_ACTIVE] = [
			'type' => static::TYPE_BOOLEAN,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => true,
			'defaultFilter' => false,
			'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_RECURRING_ACTIVE_TITLE'),
			'filterOptionPreset' => static::PRESET_BOOLEAN,
		];

		$code = 'CRM_FILTER_ITEMDATAPROVIDER_RECURRING_COUNTER_REPEAT';
		if ($this->getEntityTypeId() === \CCrmOwnerType::SmartInvoice)
		{
			$code .= '_INVOICE';
		}

		$fields[RecurringFieldEditorAdapter::RECURRING_COUNTER_REPEAT] = [
			'type' => static::TYPE_NUMBER,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => true,
			'defaultFilter' => false,
			'customCaption' => Loc::getMessage($code),
		];
		$fields[RecurringFieldEditorAdapter::RECURRING_NEXT_EXECUTION] = [
			'type' => static::TYPE_DATE,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => true,
			'defaultFilter' => false,
			'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_RECURRING_NEXT_EXECUTION'),
		];
		$fields[RecurringFieldEditorAdapter::RECURRING_START_DATE] = [
			'type' => static::TYPE_DATE,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => true,
			'defaultFilter' => false,
			'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_RECURRING_START_DATE'),
		];
		$fields[RecurringFieldEditorAdapter::RECURRING_LIMIT_DATE] = [
			'type' => static::TYPE_DATE,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => true,
			'defaultFilter' => false,
			'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_RECURRING_LIMIT_DATE'),
		];
		$fields[RecurringFieldEditorAdapter::RECURRING_LIMIT_REPEAT] = [
			'type' => static::TYPE_NUMBER,
			'displayGrid' => true,
			'displayFilter' => true,
			'defaultGrid' => true,
			'defaultFilter' => false,
			'customCaption' => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_RECURRING_LIMIT_REPEAT'),
		];
	}

	/**
	 * @param array $fields
	 */
	protected function addParentFieldsInfo(array &$fields): void
	{
		$relationManager = Container::getInstance()->getRelationManager();
		$parentRelations = $relationManager->getParentRelations($this->getFactory()->getEntityTypeId());
		foreach ($parentRelations as $relation)
		{
			$parentEntityTypeId = $relation->getParentEntityTypeId();

			$fieldInfo = [
				'type' => static::TYPE_PARENT,
				'displayGrid' => true,
				'displayFilter' => true,
				'defaultGrid' => false,
				'defaultFilter' => false,
				'sortField' => null,
			];

			$factory = Container::getInstance()->getFactory($parentEntityTypeId);
			if ($factory && CCrmOwnerType::isPossibleDynamicTypeId($parentEntityTypeId))
			{
				$fieldInfo['customCaption'] = $factory->getEntityDescription();
			}
			elseif (
				!CCrmOwnerType::isPossibleDynamicTypeId($parentEntityTypeId)
				&& !$relation->isPredefined()
			)
			{
				$fieldInfo['customCaption'] = CCrmOwnerType::GetCategoryCaption($parentEntityTypeId);
			}

			if (isset($fieldInfo['customCaption']))
			{
				$fields[ParentFieldManager::getParentFieldName($parentEntityTypeId)] = $fieldInfo;
			}
		}
	}

	protected function getFieldsToDisplay(string $whereToDisplay = self::DISPLAY_ANYWHERE): array
	{
		$fields = $this->getFieldsInfo();
		if ($whereToDisplay === static::DISPLAY_IN_GRID)
		{
			$fields = $this->separateFieldsByParam($fields, 'displayGrid', true);
		}
		elseif ($whereToDisplay === static::DISPLAY_IN_FILTER)
		{
			$fields = $this->separateFieldsByParam($fields, 'displayFilter', true);
		}

		return $fields;
	}

	protected function separateFieldsByParam(array $fields, string $paramName, $paramValue): array
	{
		$separated = [];
		foreach ($fields as $fieldName => $fieldParams)
		{
			if (isset($fieldParams[$paramName]) && $fieldParams[$paramName] === $paramValue)
			{
				$separated[$fieldName] = $fieldParams;
			}
		}

		return $separated;
	}

	public function getGridColumns(): array
	{
		$columns = [];

		$fieldsToDisplay = $this->getFieldsToDisplay(static::DISPLAY_IN_GRID);
		$hints = $this->getSystemFieldHints(array_keys($fieldsToDisplay));

		foreach ($fieldsToDisplay as $field => $fieldParams)
		{
			$sort = $field;
			if (array_key_exists('sortField', $fieldParams))
			{
				$sort = $fieldParams['sortField'];
			}

			$editable = $fieldParams['editable'] ?? null;
			if ($editable instanceof Config)
			{
				$editable = $editable->toArray();
			}

			$column = [
				'id' => $field,
				'name' => $this->getFieldName($field),
				'default' => $fieldParams['defaultGrid'],
				'sort' => $sort,
				'editable' => $editable,
			];

			if (isset($hints[$field]))
			{
				$column['hint'] = $hints[$field];
			}

			$columns[] = $column;
		}
		if ($this->factory->isCrmTrackingEnabled())
		{
			\Bitrix\Crm\Tracking\UI\Grid::appendColumns($columns);
		}

		return $columns;
	}

	/**
	 * The description of a system field for the header of its column: column name => raw text. A column
	 * nobody described is absent, so the header carries no key `hint` at all - the template of the grid
	 * branches on that key and prints a node and an inline script for every column that has it.
	 *
	 * Asked once per page of the list and never per row (rule 6 of the decision): the texts belong to the
	 * set of fields of the entity type, and the rows of a page share them.
	 *
	 * **The text goes raw.** The header sets no `hintHtml`, so the template encodes it into the attribute
	 * and the manager of the hints encodes it again on show; a text encoded here would reach the reader
	 * as `&lt;b&gt;` (ALG-20).
	 *
	 * The columns are asked for by the names the list speaks, and the service folds each of them to the
	 * field it belongs to (API-04). A composite field of the card is shown by several columns here - the
	 * client, an amount together with its currency - and all of them repeat the one text written for the
	 * field of the card. No name of a derived column is spelled out in this class: the registry of the
	 * derived representations owns that knowledge, so a field that grows a new column is covered without
	 * a change of the surface.
	 *
	 * @param list<string> $columnNames
	 * @return array<string, string>
	 */
	private function getSystemFieldHints(array $columnNames): array
	{
		$entityTypeId = $this->getEntityTypeId();
		if ($columnNames === [] || !EntityType::isValid($entityTypeId))
		{
			return [];
		}

		$descriptions = ServiceLocator::getInstance()->get(FieldDescriptionResolver::class)->getDescriptionsByNames(
			EntityType::fromId($entityTypeId),
			$this->settings->getCategoryId(),
			$columnNames,
			Loc::getCurrentLang(),
		);

		$hints = [];
		foreach ($descriptions as $columnName => $description)
		{
			$hints[(string)$columnName] = $description->text;
		}

		return $hints;
	}

	/**
	 * @inheritDoc
	 */
	public function getSettings(): ItemSettings
	{
		return $this->settings;
	}

	protected function getEntityTypeId(): int
	{
		return $this->factory->getEntityTypeId();
	}

	protected function getFieldName($fieldID): string
	{
		$customCaption = $this->getFieldsInfo()[$fieldID]['customCaption'] ?? null;
		if (!empty($customCaption))
		{
			return $customCaption;
		}

		return $this->factory->getFieldCaption($fieldID);
	}

	/**
	 * Prepare fields configs for filter
	 *
	 * @inheritDoc
	 */
	public function prepareFields(): array
	{
		$fields = [];
		foreach ($this->getFieldsToDisplay(static::DISPLAY_IN_FILTER) as $field => $fieldParams)
		{
			$customMethod = $this->getCustomFieldOptionMethodIfExists($field);
			if (!empty($fieldParams['filterOptionPreset']))
			{
				$options = $this->prepareFieldOptionByPreset($fieldParams);
			}
			elseif ($customMethod)
			{
				$options = $this->$customMethod($fieldParams);
			}
			else
			{
				$options = [
					'type' => $fieldParams['type'],
					'default' => $fieldParams['defaultFilter'] ?? null
				];
				if ($options['type'] === 'number' || $options['type'] === 'string') {
					if ($field !== 'ID' && !in_array($field, self::MULTIFIELD_TYPE_IDS, true)) {
						$options['data'] = [
							'additionalFilter' => [
								'isEmpty',
								'hasAnyValue',
							],
						];
					}
				}
			}

			$fields[$field] = [
				'options' => $options,
			];
		}

		$this->prepareParentFields($fields);

		$result = [];
		foreach($fields as $name => $field)
		{
			$result[$name] = $this->createField($name, (!empty($field['options']) ? $field['options'] : []));
		}

		if ($this->factory->isCrmTrackingEnabled())
		{
			\Bitrix\Crm\Tracking\UI\Filter::appendFields($result, $this);
		}

		$relatedEntitiesField = $this->createRelatedEntitiesField();
		if ($relatedEntitiesField !== null)
		{
			$result[FilterApplier::FILTER_KEY] = $relatedEntitiesField;
		}

		return $result;
	}

	protected function prepareParentFields(array &$fields): void
	{
		$parentFields = Container::getInstance()->getParentFieldManager()->getParentFieldsOptionsForFilterProvider(
			$this->getFactory()->getEntityTypeId()
		);

		foreach ($parentFields as $code => $parentField)
		{
			$fields[$code] = [
				'options' => $parentField,
			];
		}
	}

	/**
	 * @return Factory
	 */
	protected function getFactory(): Factory
	{
		return $this->factory;
	}

	protected function prepareFieldOptionByPreset(array $fieldParams): ?array
	{
		if ($fieldParams['filterOptionPreset'] === static::PRESET_DEST_SELECTOR)
		{
			$result = [
				'type' => 'dest_selector',
				'default' => $fieldParams['defaultFilter'],
				'partial' => true
			];
		}
		elseif ($fieldParams['filterOptionPreset'] === static::PRESET_ENTITY_SELECTOR)
		{
			$result = [
				'type' => 'entity_selector',
				'default' => $fieldParams['defaultFilter'],
				'partial' => true
			];
		}
		elseif ($fieldParams['filterOptionPreset'] === static::PRESET_DATETIME)
		{
			$result = [
				'type' => 'date',
				'default' => $fieldParams['defaultFilter'],
				'data' => [
					'time' => true,
					'exclude' => [
						\Bitrix\Main\UI\Filter\DateType::TOMORROW,
						\Bitrix\Main\UI\Filter\DateType::NEXT_DAYS,
						\Bitrix\Main\UI\Filter\DateType::NEXT_WEEK,
						\Bitrix\Main\UI\Filter\DateType::NEXT_MONTH,
					],
					'additionalFilter' => [
						'isEmpty',
						'hasAnyValue',
					],
				],
			];
		}
		elseif ($fieldParams['filterOptionPreset'] === static::PRESET_DATE)
		{
			$result = [
				'type' => 'date',
				'default' => $fieldParams['defaultFilter'],
				'data' => [
					'time' => false,
					'additionalFilter' => [
						'isEmpty',
						'hasAnyValue',
					],
				],
			];
		}
		elseif ($fieldParams['filterOptionPreset'] === static::PRESET_BOOLEAN)
		{
			$result = [
				'type' => 'checkbox',
				'default' => $fieldParams['defaultFilter']
			];
		}
		elseif ($fieldParams['filterOptionPreset'] === static::PRESET_LIST)
		{
			$result = [
				'type' => 'list',
				'default' => $fieldParams['defaultFilter'],
				'partial' => true
			];
		}

		return $result ?? null;
	}

	protected function getCustomFieldOptionMethodIfExists(string $fieldName): ?string
	{
		$methodName = 'prepareFieldOptionFor'.StringHelper::snake2camel($fieldName);
		if (method_exists($this, $methodName))
		{
			return $methodName;
		}

		return null;
	}

	/**
	 * Prepare fields data for filter
	 * @inheritDoc
	 */
	public function prepareFieldData($fieldID): ?array
	{
		if ($fieldID === FilterApplier::FILTER_KEY)
		{
			return $this->prepareRelatedEntitiesFieldData();
		}
		if (
			$fieldID === Item::FIELD_NAME_HONORIFIC
			&& $this->factory instanceof Factory\Dynamic
			&& $this->factory->isPersonEnabled()
		)
		{
			return [
				'params' => ['multiple' => 'N'],
				'items' => \CCrmStatus::GetStatusList(StatusTable::ENTITY_ID_HONORIFIC),
			];
		}

		$result = null;

		if (
			in_array($fieldID, $this->getFieldNamesByType(static::TYPE_USER, static::DISPLAY_IN_FILTER))
			&& $fieldID !== Item::FIELD_NAME_PRODUCTS.'.PRODUCT_ID'
			&& $fieldID !== Item::FIELD_NAME_WEBFORM_ID
		)
		{
			$factory = Container::getInstance()->getFactory($this->getEntityTypeId());
			if ($fieldID === Item::FIELD_NAME_ASSIGNED && $this->canUseAssignedTableForUserProvider())
			{
				$referenceClass = AssignedTable::class;
				$referenceFieldName = 'ASSIGNED_BY';

				$params = [
					'fieldName' => $referenceFieldName,
					'referenceClass' => $referenceClass,
					'referenceFieldName' => $referenceFieldName,
					'referenceAdditionalFilter' => ['ENTITY_TYPE_ID' => $this->getEntityTypeId()],
				];
			}
			else
			{
				$referenceClass = $factory?->getDataClass();

				$params = [
					'fieldName' => $fieldID,
					'referenceClass' => $fieldID !== Item::FIELD_NAME_OBSERVERS ? $referenceClass : null,
				];
			}

			$params['module'] = 'crm';
			$params['entityTypeId'] = $this->getEntityTypeId();

			if ($factory?->isCountersEnabled() && $fieldID === Item::FIELD_NAME_ASSIGNED)
			{
				$params['isEnableAllUsers'] = true;
				$params['isEnableOtherUsers'] = true;
				$params['isEnableStructureNode'] = true;
			}

			if ($fieldID === 'ACTIVITY_RESPONSIBLE_IDS' || $fieldID === Item::FIELD_NAME_OBSERVERS)
			{
				$params['referenceClass'] = null;
				$params['referenceFieldName'] = null;
				$params['referenceAdditionalFilter'] = null;
				$params['isEnableAllUsers'] = true;
				$params['isEnableOtherUsers'] = true;
				$params['isEnableStructureNode'] = true;
			}

			return $this->getDepartmentSelectorParams(EntitySelector::CONTEXT, $params);
		}

		if (in_array($fieldID, $this->getFieldNamesByType(static::TYPE_CRM_ENTITY, static::DISPLAY_IN_FILTER)))
		{
			$result = [
				'params' => [
					'apiVersion' => 3,
					'context' => EntitySelector::CONTEXT,
					'multiple' => 'N',
					'contextCode' => 'CRM',
					'useClientDatabase' => 'N',
					'enableAll' => 'N',
					'enableUsers' => 'N',
					'enableSonetgroups' => 'N',
					'enableDepartments' => 'N',
					'allowEmailInvitation' => 'N',
					'allowSearchEmailUsers' => 'N',
					'departmentSelectDisable' => 'Y',
					'isNumeric' => 'Y',
					'enableCrm' => 'Y',
				]
			];

			if ($fieldID === Item::FIELD_NAME_CONTACT_ID)
			{
				$result['params']['enableCrmContacts'] = 'Y';
				$result['params']['prefix'] = UISelector\CrmContacts::PREFIX_FULL;
			}
			elseif ($fieldID === Item::FIELD_NAME_COMPANY_ID || $fieldID === Item::FIELD_NAME_MYCOMPANY_ID)
			{
				$result['params']['enableCrmCompanies'] = 'Y';
				$result['params']['prefix'] = UISelector\CrmCompanies::PREFIX_FULL;

				if ($fieldID === Item::FIELD_NAME_MYCOMPANY_ID)
				{
					$result['params']['onlyMyCompanies'] = 'Y';
				}
			}
			elseif ($fieldID === Item::FIELD_NAME_PRODUCTS.'.PRODUCT_ID')
			{
				$result['params']['enableCrmProducts'] = 'Y';
				$result['params']['prefix'] = UISelector\CrmProducts::PREFIX_FULL;
			}
		}
		elseif (in_array($fieldID, $this->getFieldNamesByType(static::TYPE_ENTITY_SELECTOR, static::DISPLAY_IN_FILTER)))
		{
			$result = [
				'params' => [
					'multiple' => 'N',
					'dialogOptions' => [
						'height' => 200,
						'context' => EntitySelector::CONTEXT,
						'entities' => [],
					],
				],
			];
			if (
				$fieldID === Item::FIELD_NAME_PRODUCTS.'.PRODUCT_ID'
				&& Loader::includeModule('iblock')
				&& Loader::includeModule('catalog')
			)
			{
				$result['params']['dialogOptions']['context'] = 'catalog-products';
				$result['params']['dialogOptions']['entities'] = [
					[
						'id' => 'product',
						'options' => [
							'iblockId' => \Bitrix\Crm\Product\Catalog::getDefaultId(),
							'basePriceId' => \Bitrix\Crm\Product\Price::getBaseId(),
						],
					]
				];
			}
			elseif ($fieldID === Item::FIELD_NAME_WEBFORM_ID)
			{
				$result['params'] = \Bitrix\Crm\WebForm\Helper::getEntitySelectorParams(
					$this->factory->getEntityTypeId(),
					Item::FIELD_NAME_WEBFORM_ID
				)['params'];
			}
		}
		elseif ($fieldID === Item::FIELD_NAME_CURRENCY_ID)
		{
			$result = [
				'params' => ['multiple' => 'Y'],
				'items' => Currency::getCurrencyList(),
			];
		}
		elseif ($fieldID === Item::FIELD_NAME_STAGE_ID || $fieldID === Item::FIELD_NAME_PREVIOUS_STAGE_ID)
		{
			$result = [
				'params' => ['multiple' => 'Y'],
				'items' => [],
			];
			foreach($this->factory->getStages($this->settings->getCategoryId()) as $stage)
			{
				$result['items'][$stage->getStatusId()] = $stage->getName();
			}
		}
		elseif ($fieldID === Item::FIELD_NAME_CATEGORY_ID)
		{
			$result = [
				'params' => ['multiple' => 'Y'],
				'items' => [],
			];

			$categories = Container::getInstance()
				->getUserPermissions()
				->category()
				->filterAvailableForReadingCategories($this->factory->getCategories())
			;
			foreach ($categories as $category)
			{
				$result['items'][$category->getId()] = $category->getName();
			}
		}
		elseif ($fieldID === static::FIELD_STAGE_SEMANTIC)
		{
			$result = [
				'params' => ['multiple' => 'Y'],
				'items' => [
					PhaseSemantics::PROCESS => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_STAGE_SEMANTIC_IN_WORK'),
					PhaseSemantics::SUCCESS => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_STAGE_SEMANTIC_SUCCESS'),
					PhaseSemantics::FAILURE => Loc::getMessage('CRM_FILTER_ITEMDATAPROVIDER_STAGE_SEMANTIC_FAIL'),
				],
			];
		}
		elseif (\Bitrix\Crm\Tracking\UI\Filter::hasField($fieldID))
		{
			$result = \Bitrix\Crm\Tracking\UI\Filter::getFieldData($fieldID);
		}
		elseif ($fieldID === Item::FIELD_NAME_SOURCE_ID)
		{
			$result = [
				'params' => ['multiple' => 'Y'],
				'items' => SourceDataProvider::getListWithEmptyValue(),
			];
		}
		elseif (ParentFieldManager::isParentFieldName($fieldID))
		{
			$result = Container::getInstance()->getParentFieldManager()->prepareParentFieldDataForFilterProvider(
				$this->factory->getEntityTypeId(),
				$fieldID
			);
		}
		elseif($fieldID === 'ACTIVITY_COUNTER')
		{
			return EntityCounterType::getListFilterInfo(
				['params' => ['multiple' => 'Y']],
				['ENTITY_TYPE_ID' => CCrmOwnerType::SmartInvoice]
			);
		}

		return $result;
	}

	private function isActivityBlockSortEnabled(): bool
	{
		return $this->factory->isCountersEnabled()
			&& !RestrictionManager::getActivityFieldRestriction()->isExceeded()
		;
	}

	private function canUseAssignedTableForUserProvider(): bool
	{
		$socialNetworkVersion = ModuleManager::getVersion('socialnetwork');
		if (!$socialNetworkVersion)
		{
			return false;
		}

		return version_compare($socialNetworkVersion, '25.100.0') >= 0;
	}

	/**
	 * Prepare ORM filter from data, received from the frontend filter
	 *
	 * @param array $filter
	 * @param array $requestFilter
	 */
	public function prepareListFilter(array &$filter, array $requestFilter): void
	{
		$listFilter = new ListFilter($this->getEntityTypeId(), $this->getFieldsToDisplay(static::DISPLAY_IN_FILTER));
		$listFilter->prepareListFilter($filter, $requestFilter);

		if ($this->factory->isMultiFieldsEnabled())
		{
			$this->prepareMultifieldListFilter($filter);
		}

		// RELATED_ENTITIES is a custom dropdown registered via createRelatedEntitiesField in
		// prepareFields(), but not in getFieldsInfo() schema. ListFilter only processes fields
		// listed in getFieldsToDisplay(DISPLAY_IN_FILTER) which derives from getFieldsInfo(),
		// so the value would be dropped. Pass it through to let FilterApplier pick it up.
		if (!empty($requestFilter[FilterApplier::FILTER_KEY]))
		{
			$filter[FilterApplier::FILTER_KEY] = $requestFilter[FilterApplier::FILTER_KEY];
		}
	}

	/**
	 * ListFilter writes a string field as '%PHONE', while the classic multifield filter reads the plain type key.
	 */
	private function prepareMultifieldListFilter(array &$filter): void
	{
		foreach (self::MULTIFIELD_TYPE_IDS as $typeId)
		{
			$prefixedKey = '%' . $typeId;
			if (!array_key_exists($prefixedKey, $filter))
			{
				continue;
			}

			if (!isset($filter[$typeId]))
			{
				$filter[$typeId] = $filter[$prefixedKey];
			}
			unset($filter[$prefixedKey]);
		}

		\CCrmEntityHelper::PrepareMultiFieldFilter($filter, self::MULTIFIELD_TYPE_IDS, '=%', false);
	}

	public function prepareFilterValue(array $rawFilterValue): array
	{
		$result = parent::prepareFilterValue($rawFilterValue);

		static::processStageSemanticFilter($rawFilterValue, $result);
		unset($result[static::FIELD_STAGE_SEMANTIC]);

		return $result;
	}

	public function getFieldNamesByType(string $type, string $whereToDisplay = self::DISPLAY_ANYWHERE): array
	{
		$fields = $this->getFieldsToDisplay($whereToDisplay);

		$separated = [];
		foreach ($fields as $fieldName => $fieldParams)
		{
			if (!empty($fieldParams['type']) && $fieldParams['type'] === $type)
			{
				$separated[] = $fieldName;
			}
		}

		return $separated;
	}

	public static function processStageSemanticFilter(array $requestFilter, array &$filter): void
	{
		Filter::applyStageSemanticFilter($filter, $requestFilter, static::FIELD_STAGE_SEMANTIC);
	}

	protected function applySettingsDependantFilter(array &$filterFields): void
	{
		if ($this->getSettings()?->checkFlag(ItemSettings::FLAG_RECURRING))
		{
			$filterFields['=IS_RECURRING'] = 'Y';
		}
		else
		{
			$filterFields['!=IS_RECURRING'] = 'Y';
		}

		$categoryId = $this->getSettings()->getCategoryId();
		if ($categoryId > 0)
		{
			$filterFields['=CATEGORY_ID'] = $categoryId;
		}
	}

	private function getStageListForEditableColumn(): array
	{
		if (!$this->factory->isStagesSupported() || $this->isAllItemsCategory())
		{
			throw new InvalidOperationException();
		}

		$list = [];
		foreach ($this->factory->getStages($this->settings->getCategoryId()) as $stage)
		{
			$list[$stage->getStatusId()] = $stage->getName();
		}

		return $list;
	}

	private function isAllItemsCategory(): bool
	{
		return $this->settings->getCategoryId() <= 0;
	}
}
