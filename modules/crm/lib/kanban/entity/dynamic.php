<?php

namespace Bitrix\Crm\Kanban\Entity;

use Bitrix\Crm\Component\EntityList\FieldRestrictionManager;
use Bitrix\Crm\Component\EntityList\FieldRestrictionManagerTypes;
use Bitrix\Crm\Filter;
use Bitrix\Crm\Filter\ItemDataProvider;
use Bitrix\Crm\Item;
use Bitrix\Crm\Kanban;
use Bitrix\Crm\Merger\EntityMergerFactory;
use Bitrix\Crm\Multifield\TypeRepository;
use Bitrix\Crm\Search\SearchEnvironment;
use Bitrix\Crm\Service;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\ParentFieldManager;
use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\UI\Filter\Options;

class Dynamic extends Kanban\Entity
{
	use DynamicInlineEditorFieldsTrait;

	private const PERSON_FIELD_NAMES = [
		Item::FIELD_NAME_LAST_NAME,
		Item::FIELD_NAME_NAME,
		Item::FIELD_NAME_SECOND_NAME,
		Item::FIELD_NAME_HONORIFIC,
		Item::FIELD_NAME_BIRTHDATE,
	];

	protected $stages;
	protected ?FieldRestrictionManager $dynamicFieldRestrictionManager = null;

	public function initFactory(): void
	{
		// automatic factory initialisation is disabled for dynamic types
		// factory should be set after creating kanban object using $this->setFactory(...)
	}

	public function getTypeName(): string
	{
		return $this->factory->getEntityName();
	}

	public function getTitle(): string
	{
		return \CCrmOwnerType::GetCategoryCaption($this->getTypeId());
	}

	public function getItemsSelectPreset(): array
	{
		$select = array_keys($this->factory->getFieldsInfo());

		$select = array_filter($select, static function ($fieldName) {
			return (
				$fieldName !== Item::FIELD_NAME_CONTACTS
				&& $fieldName !== Item::FIELD_NAME_CONTACT_IDS
				&& $fieldName !== Item::FIELD_NAME_CONTACT_BINDINGS
				&& $fieldName !== Item::FIELD_NAME_OBSERVERS
				&& $fieldName !== Item::FIELD_NAME_PRODUCTS
				&& $fieldName !== Item::FIELD_NAME_BIRTHDAY_SORT
			);
		});

		return $select;
	}

	public function isTotalPriceSupported(): bool
	{
		return $this->factory->isLinkWithProductsEnabled();
	}

	public function isKanbanSupported(): bool
	{
		return $this->factory->isStagesEnabled();
	}

	public function shouldShowFinalStagesWithDefaultFilter(): bool
	{
		return $this->factory->isStagesEnabled();
	}

	public function isCustomPriceFieldsSupported(): bool
	{
		return false;
	}

	public function getCloseDateFieldName(): ?string
	{
		if($this->factory->isBeginCloseDatesEnabled())
		{
			return Item::FIELD_NAME_CLOSE_DATE;
		}

		return null;
	}

	public function isActivityCountersSupported(): bool
	{
		return $this->factory->isCountersEnabled();
	}

	public function getStageFieldName(): string
	{
		return Item::FIELD_NAME_STAGE_ID;
	}

	protected function getDefaultAdditionalSelectFields(): array
	{
		$fields = [
			Item::FIELD_NAME_TITLE => '',
			'LAST_ACTIVITY_BY_TIME' => '',
			'LAST_ACTIVITY_BY_USER_AVATAR' => '',
		];

		if ($this->factory->isLinkWithProductsEnabled())
		{
			$fields[Item::FIELD_NAME_OPPORTUNITY] = '';
		}

		if ($this->factory->isClientEnabled())
		{
			$fields['CLIENT'] = '';
		}

		return $fields;
	}

	protected function getDetailComponentName(): ?string
	{
		return 'bitrix:crm.item.details';
	}

	protected function getDetailComponent(): ?\CBitrixComponent
	{
		/** @var \CrmItemDetailsComponent $component */
		$component = parent::getDetailComponent();
		if(!$component)
		{
			return null;
		}
		//@codingStandardsIgnoreStart
		$component->arParams = [
			'ENTITY_TYPE_ID' => $this->factory->getEntityTypeId(),
			'ENTITY_ID' => 0,
			'categoryId' => $this->getCategoryId(),
		];
		//@codingStandardsIgnoreEnd

		$component->init();
		if ($component->getErrors())
		{
			return null;
		}

		return $component;
	}

	protected function getInlineEditorConfiguration(\CBitrixComponent $component): array
	{
		/** @var \CrmItemDetailsComponent $component */
		return $component->getEditorEntityConfig();
	}

	protected function getFilter(): Filter\Filter
	{
		if (!$this->filter)
		{
			$filterFactory = Container::getInstance()->getFilterFactory();
			$settings = $filterFactory->getSettings(
				$this->factory->getEntityTypeId(),
				$this->getGridId(),
				[
					'categoryId' => $this->getCategoryId(),
					'isRecurring' => $this->isRecurring(),
					'type' => $this->factory->getType(),
				],
			);

			$provider = $filterFactory->getDataProvider($settings);
			$extraProviders = array_merge(
				[$filterFactory->getUserFieldDataProvider($settings)],
				$filterFactory->getSupportedClientDataProviders($settings),
			);

			$this->filter = $filterFactory->createFilter(
				$settings->getID(),
				$provider,
				$extraProviders,
			);
		}

		return $this->filter;
	}

	protected function getTotalSumFieldName(): string
	{
		return 'SUM';
	}

	protected function doGetDataToCalculateTotalSums(string $fieldSum, array $filter, array $runtime): array
	{
		$queryParameters = [
			'filter' => $this->prepareTotalSumsFilter($filter),
			'select' => [
				$this->getStageFieldName(),
				new ExpressionField($fieldSum, 'SUM(%s)', Item::FIELD_NAME_OPPORTUNITY_ACCOUNT),
				new ExpressionField('CNT', 'COUNT(1)'),
			],
		];
		if (!empty($runtime))
		{
			$queryParameters['runtime'] = $runtime;
		}
		$data = [];

		$this->factory->createItem();
		$res = $this->factory->getDataClass()::getList($queryParameters);
		while ($row = $res->fetch())
		{
			$data[] = $row;
		}

		return $data;
	}

	protected function prepareTotalSumsFilter(array $filter): array
	{
		if ($this->factory->isStagesEnabled())
		{
			ItemDataProvider::processStageSemanticFilter($filter, $filter);
		}
		unset($filter[ItemDataProvider::FIELD_STAGE_SEMANTIC]);

		$userPermissions = Container::getInstance()->getUserPermissions();

		$filter = $userPermissions->itemsList()->applyAvailableItemsFilter(
			$filter,
			[
				(new \Bitrix\Crm\Category\PermissionEntityTypeHelper($this->getTypeId()))->getPermissionEntityTypeForCategory($this->getCategoryId())
			]
		);

		return $this->factory->prepareMultifieldFilterForOrm($filter);
	}

	public function fillStageTotalSums(array $filter, array $runtime, array &$stages): void
	{
		if (isset($filter['SEARCH_CONTENT']))
		{
			SearchEnvironment::prepareSearchFilter($this->getTypeId(), $filter, [
				'ENABLE_PHONE_DETECTION' => $this->isSearchPhoneDetectionEnabled($filter),
			]);
			unset($filter['SEARCH_CONTENT']);
		}

		parent::fillStageTotalSums($filter, $runtime, $stages);
	}

	protected function isSearchPhoneDetectionEnabled(array $filter): bool
	{
		// the web kanban normalizes the query itself and turns the detection off by the flag,
		// which prepareSearchFilter() drops: it has to be read before that call
		return ($filter['__ENABLE_SEARCH_CONTENT_PHONE_DETECTION'] ?? null) !== false
			&& \CCrmOwnerType::isPossibleDynamicTypeId($this->getTypeId())
			&& $this->factory->isMultiFieldsEnabled()
		;
	}

	public function getItems(array $parameters): \CDBResult
	{
		if (isset($parameters['select'])) {
			$parameters['select'] = $this->prepareSelect($parameters['select']);
		}

		$filter = $parameters['filter'] ?? [];
		if (isset($filter['SEARCH_CONTENT']))
		{
			SearchEnvironment::prepareSearchFilter($this->getTypeId(), $filter, [
				'ENABLE_PHONE_DETECTION' => $this->isSearchPhoneDetectionEnabled($filter),
			]);
			unset($filter['SEARCH_CONTENT']);
		}
		if($this->factory->isStagesEnabled())
		{
			ItemDataProvider::processStageSemanticFilter($filter, $filter);
		}
		unset($filter[ItemDataProvider::FIELD_STAGE_SEMANTIC]);
		$stageIdFieldName = $this->factory->getEntityFieldNameByMap(Item::FIELD_NAME_STAGE_ID);
		if (isset($filter[$stageIdFieldName]))
		{
			$filter['=' . $stageIdFieldName] = $filter[$stageIdFieldName];
			unset($filter[$stageIdFieldName]);
		}
		$parameters['filter'] = $filter;
		$data = [];
		$items = $this->factory->getItemsFilteredByPermissions($parameters);
		foreach($items as $item)
		{
			$itemData = $item->getData();
			$itemData['LINK'] = Service\Container::getInstance()->getRouter()->getItemDetailUrl(
				$this->factory->getEntityTypeId(),
				$item->getId()
			);
			$itemData[Item::FIELD_NAME_TITLE] = $item->getHeading();
			if(isset($itemData[Item::FIELD_NAME_PREVIOUS_STAGE_ID]))
			{
				$stage = $this->factory->getStage($itemData[Item::FIELD_NAME_PREVIOUS_STAGE_ID]);
				$itemData[Item::FIELD_NAME_PREVIOUS_STAGE_ID] = $stage ? $stage->getName() : $itemData[Item::FIELD_NAME_PREVIOUS_STAGE_ID];
			}

			$data[] = $itemData;
		}

		$result = new \CDBResult();
		$result->InitFromArray($data);

		return $result;
	}

	public function prepareFilter(array &$filter, ?string $viewMode = null): void
	{
		parent::prepareFilter($filter, $viewMode);

		if ($this->factory->isClientEnabled())
		{
			$filter = $this->getClientFieldsPreparer()->normalizeFilter($filter);
		}
	}

	protected function prepareSelect(array $select): array
	{
		if ($this->factory->isClientEnabled())
		{
			$this->getContactDataProvider()->prepareSelect($select);
			$this->getCompanyDataProvider()->prepareSelect($select);
		}

		$enabledFields = $this->factory->getFieldsCollection()->getFieldNameList();

		return array_filter($select, static function ($field) use ($enabledFields)
		{
			return $field !== Item::FIELD_NAME_BIRTHDAY_SORT && in_array($field, $enabledFields, true);
		});
	}

	public function prepareItemCommonFields(array $item): array
	{
		unset($item[Item::FIELD_NAME_BIRTHDAY_SORT]);
		if (!$this->factory->isPersonEnabled())
		{
			foreach (self::PERSON_FIELD_NAMES as $fieldName)
			{
				unset($item[$fieldName]);
			}
		}

		$item['PRICE'] = $item[Item::FIELD_NAME_OPPORTUNITY_ACCOUNT] ?? null;
		$item['ASSIGNED_BY'] = $item[Item::FIELD_NAME_ASSIGNED];
		$item['DATE'] = $item['CREATED_TIME'];
		$item['DATE_CREATE'] = $item['CREATED_TIME'];

		return parent::prepareItemCommonFields($item);
	}

	public function getItemLastId(): int
	{
		if($this->itemLastId === null)
		{
			$this->itemLastId = 0;

			$items = $this->factory->getItemsFilteredByPermissions([
				'select' => ['ID'],
				'order' => [
					'ID' => 'DESC',
				],
				'limit' => 1,
			]);
			if(!empty($items))
			{
				$this->itemLastId = $items[0]->getId();
			}
		}

		return $this->itemLastId;
	}

	public function isStageEmpty(string $stageId): bool
	{
		return $this->factory->getItemsCount([
			'=STAGE_ID' => $stageId,
		]) === 0;
	}

	public function getFilterLazyLoadParams(): ?array
	{
		return null;
	}

	public function getFilterPresets(): array
	{
		return (new Filter\Preset\Dynamic())
			->setDefaultValues($this->getFilter()->getDefaultFieldIDs())
			->setStagesEnabled($this->factory->isStagesEnabled())
			->setCategoryId($this->categoryId)
			->getDefaultPresets()
		;
	}

	public function getItem(int $id, array $fieldsToSelect = []): ?array
	{
		$item = $this->factory->getItem($id, $fieldsToSelect);

		if ($item && Container::getInstance()->getUserPermissions()->item()->canReadItem($item))
		{
			if (empty($fieldsToSelect))
			{
				$this->loadedItems[$id] = $item;
			}

			return $item->getData();
		}

		return null;
	}

	public function isNeedToRunAutomation(): bool
	{
		return false;
	}

	/**
	 * @deprecated
	 */
	public function deleteItems(array $ids, bool $isIgnore = false, $permissions = null, array $params = []): void
	{
		$this->deleteItemsV2($ids, $isIgnore, $params);
	}

	public function deleteItemsV2(array $ids, bool $isIgnore = false, array $params = []): Result
	{
		$items = $this->factory->getItemsFilteredByPermissions([
			'filter' => [
				'@ID' => $ids,
			],
		]);

		$context = clone Container::getInstance()->getContext();
		if (!empty($params['eventId']) && is_string($params['eventId']))
		{
			$context->setEventId($params['eventId']);
		}
		if (!empty($params['ANALYTICS']) && is_array($params['ANALYTICS']))
		{
			$context->setAnalytics($params['ANALYTICS']);
		}

		$result = new Result();
		$deletedIds = [];
		foreach($items as $item)
		{
			$itemId = $item->getId();
			if (!in_array($itemId, $ids))
			{
				continue;
			}

			$operation = $this->factory->getDeleteOperation($item);
			$operation->setContext($context);

			$operationResult = $operation->launch();
			if ($operationResult->isSuccess())
			{
				$deletedIds[] = (int)$itemId;
			}
			else
			{
				$result->addErrors($operationResult->getErrors());
			}
		}

		return $result->setData([
			'deletedIds' => $deletedIds,
		]);
	}

	public function setItemsAssigned(array $ids, int $assignedId): Result
	{
		$result = new Result();

		$items = $this->factory->getItemsFilteredByPermissions([
			'filter' => [
				'@ID' => $ids,
			]
		]);
		foreach($items as $item)
		{
			$item->setAssignedById($assignedId);
			$updateResult = $this->factory->getUpdateOperation($item)->launch();
			if(!$updateResult->isSuccess())
			{
				$result->addErrors($updateResult->getErrors());
			}
			elseif($this->isNeedToRunAutomation())
			{
				$this->runAutomationOnUpdate($item->getId(), $item->getData());
			}
		}

		return $result;
	}

	public function getFilterOptions(): Options
	{
		$options = parent::getFilterOptions();

		$this->getDynamicFieldRestrictionManager()->removeRestrictedFields($options);

		return $options;
	}

	public function getFieldsRestrictionsEngine(): string
	{
		$parentFieldsRestrictions = parent::getFieldsRestrictionsEngine();
		$dynamicFieldsRestrictions = $this->getDynamicFieldRestrictionManager()->fetchRestrictedFieldsEngine(
			$this->getGridId(),
			[],
			$this->getFilter(),
		);

		return implode("\n", [$parentFieldsRestrictions, $dynamicFieldsRestrictions]);
	}

	public function getFieldsRestrictions(): array
	{
		$parentFieldsRestrictions = parent::getFieldsRestrictions();
		$dynamicFieldsRestrictions = $this->getDynamicFieldRestrictionManager()->getFilterFields(
			$this->getGridId(),
			[],
			$this->getFilter(),
		);

		return [...$parentFieldsRestrictions, ...$dynamicFieldsRestrictions];
	}

	protected function getDynamicFieldRestrictionManager(): FieldRestrictionManager
	{
		if (!isset($this->dynamicFieldRestrictionManager))
		{
			$this->dynamicFieldRestrictionManager = new FieldRestrictionManager(
				FieldRestrictionManager::MODE_KANBAN,
				$this->getFieldsRestrictionsTypes(),
				$this->factory->getEntityTypeId(),
			);
		}

		return $this->dynamicFieldRestrictionManager;
	}

	protected function getFieldsRestrictionsTypes(): array
	{
		$result = [
			FieldRestrictionManagerTypes::OBSERVERS,
		];

		if ($this->factory->isClientEnabled())
		{
			$result[] = FieldRestrictionManagerTypes::CLIENT;
		}

		return $result;
	}

	protected function getPopupFieldsBeforeUserFields(): array
	{
		return [];
	}

	protected function getPopupHiddenFields(): array
	{
		$fields = array_merge(parent::getPopupHiddenFields(), [
			'CONTACT.FULL_NAME', 'COMPANY.TITLE', Item::FIELD_NAME_PRODUCTS.'.PRODUCT_ID',
			'CLIENT_INFO', Item::FIELD_NAME_CONTACT_ID, Item::FIELD_NAME_COMPANY_ID,
			Item::FIELD_NAME_MYCOMPANY.'.TITLE',
			'PHONE', 'EMAIL', 'WEB', 'IM',
			Item::FIELD_NAME_HAS_PHONE, Item::FIELD_NAME_HAS_EMAIL, Item::FIELD_NAME_HAS_IMOL,
			Item::FIELD_NAME_BIRTHDAY_SORT,
		]);
		if ($this->factory->isPersonEnabled())
		{
			$fields[] = Item::FIELD_NAME_TITLE;
		}
		else
		{
			$fields = array_merge($fields, self::PERSON_FIELD_NAMES);
		}

		if (!$this->factory->isClientEnabled())
		{
			$fields[] = 'CLIENT';
		}

		if (!$this->factory->isLinkWithProductsEnabled())
		{
			$fields[] = 'OPPORTUNITY_WITH_CURRENCY';
		}

		return $fields;
	}

	public function updateItemsCategory(array $ids, int $categoryId): Result
	{
		$result = new Result();

		$category = $this->factory->getCategory($categoryId);
		if (!$category)
		{
			return $result->addError(new Error('Category not found'));
		}

		foreach($ids as $id)
		{
			$item = $this->factory->getItem($id);
			if(!$item)
			{
				continue;
			}

			if ($item->getCategoryId() === $categoryId)
			{
				continue;
			}

			if (!$this->userPermissions->entityType()->canAddItemsInCategory($this->getTypeId(), $categoryId))
			{
				$result->addError(new Error(Loc::getMessage('CRM_COMMON_ERROR_ACCESS_DENIED')));
				continue;
			}

			$item->setCategoryId($categoryId);
			$operation = $this->factory->getUpdateOperation($item);
			$updateResult = $operation->launch();
			if(!$updateResult->isSuccess())
			{
				$result->addErrors($updateResult->getErrors());
			}
			elseif($this->isNeedToRunAutomation())
			{
				$this->runAutomationOnUpdate($item->getId(), $item->getData());
			}
		}

		return $result;
	}

	public function getRequiredFieldsByStages(array $stages): array
	{
		$fields = static::getRequiredFieldsByStagesByFactory(
			$this->factory,
			$this->getRequiredUserFieldNames(),
			$stages,
			$this->categoryId
		);
		if (\CCrmOwnerType::isPossibleDynamicTypeId($this->getTypeId()) && !$this->factory->isMultiFieldsEnabled())
		{
			unset($fields['PHONE'], $fields['EMAIL'], $fields['WEB'], $fields['IM']);
		}

		return array_filter($fields, $this->isRequiredFieldOfType(...), ARRAY_FILTER_USE_KEY);
	}

	/**
	 * The setting of a required field outlives the field switched off in the settings of the type: the save
	 * does not ask for such a field, and the board would open a form with nothing to fill in. The names are
	 * read the way {@see Service\Operation::checkRequiredFields()} reads them.
	 */
	private function isRequiredFieldOfType(string $fieldName): bool
	{
		$fieldName = $fieldName === 'OBSERVER' ? Item::FIELD_NAME_OBSERVERS : $fieldName;

		return
			$this->factory->getFieldsCollection()->getField($fieldName) !== null
			|| ParentFieldManager::isParentFieldName($fieldName)
			|| isset($this->factory->getDependantFieldsMap()[$fieldName])
			|| TypeRepository::isTypeDefined($fieldName)
		;
	}

	protected function isOwnerAwareMultiFieldsFormat(): bool
	{
		return \CCrmOwnerType::isPossibleDynamicTypeId($this->getTypeId()) && $this->factory->isMultiFieldsEnabled();
	}

	public function getTypeInfo(): array
	{
		return array_merge(
			parent::getTypeInfo(),
			[
				'hasPlusButtonTitle' => true,
				'showPersonalSetStatusNotCompletedText' => true,
				'useFactoryBasedApproach' => true,
				'isRecyclebinEnabled' => $this->factory->isRecyclebinEnabled(),
				'canUseMergeInPanel' => EntityMergerFactory::isEntityTypeSupported($this->factory->getEntityTypeId()),
			]
		);
	}

	public function getUrlTemplate(): string
	{
		return Service\Container::getInstance()->getRouter()->getItemDetailUrlCompatibleTemplate($this->getTypeId());
	}

	protected function getUrl(int $id)
	{
		return Service\Container::getInstance()
			->getRouter()
			->getItemDetailUrl($this->getTypeId(), $id)
			->getPath();
	}

	public function getPopupFields(string $viewType): array
	{
		$fields = parent::getPopupFields($viewType);
		if ($viewType === static::VIEW_TYPE_VIEW && $this->isPersonPhotoAvailable())
		{
			$fields += $this->withoutClosedFields([
				'PHOTO' => [
					'ID' => 'PHOTO',
					'NAME' => 'PHOTO',
					'LABEL' => $this->factory->getFieldCaption('PHOTO'),
				],
			]);
		}
		if ($viewType === static::VIEW_TYPE_EDIT)
		{
			unset(
				$fields[Item::FIELD_NAME_CREATED_BY],
				$fields[Item::FIELD_NAME_UPDATED_BY],
				$fields[Item::FIELD_NAME_MOVED_BY],
				$fields[Item::FIELD_NAME_CREATED_TIME],
				$fields[Item::FIELD_NAME_UPDATED_TIME],
				$fields[Item::FIELD_NAME_MOVED_TIME]
			);
		}

		if ($this->factory->isClientEnabled())
		{
			$this->getClientFieldsPreparer()->prepareFields($fields);
			if ($viewType !== static::VIEW_TYPE_EDIT)
			{
				$clientFields = $this->getClientFieldsPreparer()->getClientFields();
				$fields = array_merge($fields, $clientFields);
			}
		}

		return $fields;
	}

	private function isPersonPhotoAvailable(): bool
	{
		return $this->factory instanceof Service\Factory\Dynamic
			&& $this->factory->isPersonEnabled()
			&& ($this->factory->getFieldsInfo()['PHOTO']['SETTINGS']['DYNAMIC_PERSON_PHOTO'] ?? null) === true;
	}

	/**
	 * @internal
	 */
	public function prepareFieldsSections(array $configuration): array
	{
		$unavailableFields = [Item::FIELD_NAME_BIRTHDAY_SORT];
		$unavailableFields = array_merge(
			$unavailableFields,
			$this->factory->isPersonEnabled() ? [Item::FIELD_NAME_TITLE] : self::PERSON_FIELD_NAMES,
		);
		foreach ($configuration as &$section)
		{
			if (!isset($section['elements']) || !is_array($section['elements']))
			{
				continue;
			}

			$section['elements'] = array_values(array_filter(
				$section['elements'],
				static fn(array $element): bool => !in_array($element['name'] ?? null, $unavailableFields, true),
			));
		}
		unset($section);

		$sections = parent::prepareFieldsSections($configuration);
		if ($this->isPersonPhotoAvailable())
		{
			foreach ($sections as &$section)
			{
				if (($section['name'] ?? null) === 'main' && is_array($section['elements'] ?? null))
				{
					$section['elements']['PHOTO'] = ['name' => 'PHOTO'];

					break;
				}
			}
			unset($section);
		}

		if ($this->factory->isClientEnabled())
		{
			$clientSections = $this->getClientFieldsPreparer()->getClientFieldsSections();
			$sections = array_merge($sections, $clientSections);
		}

		return $sections;
	}

	public function getAdditionalSelectFields(): array
	{
		$fields = parent::getAdditionalSelectFields();
		$unavailableFields = [Item::FIELD_NAME_BIRTHDAY_SORT];
		if ($this->factory->isPersonEnabled())
		{
			$unavailableFields[] = Item::FIELD_NAME_TITLE;
		}
		else
		{
			$unavailableFields = array_merge($unavailableFields, self::PERSON_FIELD_NAMES);
		}

		foreach ($unavailableFields as $fieldName)
		{
			unset($fields[$fieldName]);
		}

		return $fields;
	}

	public function isRecurringSupported(): bool
	{
		return $this->factory->isRecurringEnabled();
	}
}
