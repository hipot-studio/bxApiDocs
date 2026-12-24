<?php

namespace Bitrix\CrmMobile\Kanban\ControllerStrategy;

use Bitrix\Crm\Binding\ContactCompanyTable;
use Bitrix\Crm\Category\Entity\Category;
use Bitrix\Crm\Component\EntityList\FieldRestrictionManager;
use Bitrix\Crm\Component\EntityList\FieldRestrictionManagerTypes;
use Bitrix\Crm\Counter\EntityCounterFactory;
use Bitrix\Crm\Counter\EntityCounterType;
use Bitrix\Crm\Field\Collection;
use Bitrix\Crm\FieldMultiTable;
use Bitrix\Crm\Filter\ClientDataProvider;
use Bitrix\Crm\Filter\ClientUserFieldDataProvider;
use Bitrix\Crm\Filter\CompanySettings;
use Bitrix\Crm\Filter\ContactSettings;
use Bitrix\Crm\Filter\FactoryOptionable;
use Bitrix\Crm\Filter\Preset\Company;
use Bitrix\Crm\Filter\Preset\Contact;
use Bitrix\Crm\Item;
use Bitrix\Crm\Kanban;
use Bitrix\Crm\Multifield;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display;
use Bitrix\Crm\Service\Display\Field;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\CrmMobile\Filter\NumberFields;
use Bitrix\CrmMobile\Kanban\Client;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Filter\DataProvider;
use Bitrix\Main\Result;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Mobile\Filter\FilterRequest;
use Bitrix\Crm\Kanban\Entity;

final class ListStrategy extends Base
{
	protected const LIMIT = 20;
	protected const DEFAULT_SHOW_FIELD_NAMES = ['CREATED_TIME', 'ASSIGNED_BY_ID'];

	protected ?Options $filterOptions = null;
	protected array $showedFieldsList = [];
	protected ?Collection $fieldsCollection = null;
	protected ?array $fieldsMap = null;
	protected ?\Bitrix\Main\Grid\Options $gridOptions = null;
	protected ?DataProvider $provider = null;
	protected ?DataProvider $ufProvider = null;
	/** @var DataProvider[]|null */
	protected ?array $clientFilterProviders = null;
	/** @var Client\ListDataProvider[]|null */
	protected ?array $clientProviders = null;
	protected ?FieldRestrictionManager $fieldRestrictionManager = null;

	public function updateItemStage(int $id, int $stageId): Result
	{
		throw new Kanban\Exception('UpdateItemStage not implemented');
	}

	public function deleteItem(int $id, array $params = []): Result
	{
		$factory = Container::getInstance()->getFactory($this->getEntityTypeId());
		if (!$factory)
		{
			return new Result();
		}

		$item = $factory->getItem($id);
		if (!$item)
		{
			return new Result();
		}

		$context = clone Container::getInstance()->getContext();
		if (isset($params['eventId']))
		{
			$context->setEventId($params['eventId']);
		}

		return $factory->getDeleteOperation($item, $context)->launch();
	}

	public function changeCategory(array $ids, int $categoryId): Result
	{
		$factory = Container::getInstance()->getFactory($this->getEntityTypeId());

		if ($factory && $factory->isCategoriesEnabled())
		{
			return parent::changeCategory($ids, $categoryId);
		}

		throw new Kanban\Exception('Entity categories not supported or disabled');
	}

	public function getList(?PageNavigation $pageNavigation): array
	{
		$filter = $this->getPreparedFilter();
		$parameters = $this->buildParameters($filter, $pageNavigation);

		return $this->getPreparedItems($parameters);
	}

	public function getItemParams(array $items): array
	{
		$fieldsCollection = $this->getFieldsCollection();
		$fieldsMap = $this->getFieldsMap();

		$displayedFields = $this->getDisplayedFields($fieldsCollection, $fieldsMap);

		$allDisplayValues =
			(new Display($this->getEntityTypeId(), $displayedFields))
				->setItems($items)
				->getAllValues()
		;

		$entityAttributes = $this->getEntityAttributes($items, 'ID');

		return [
			'displayValues' => $allDisplayValues,
			'fieldsCollection' => $fieldsCollection,
			'permissionEntityAttributes' => $entityAttributes,
		];
	}

	protected function getProvider(): DataProvider
	{
		if (!$this->provider)
		{
			$filterFactory = Container::getInstance()->getFilterFactory();

			$this->provider = $filterFactory->getDataProvider($this->getFilterSettings());
			if ($this->provider instanceof FactoryOptionable)
			{
				$this->provider->setForceUseFactory(true);
			}
		}

		return $this->provider;
	}

	protected function getUfProvider(): DataProvider
	{
		if (!$this->ufProvider)
		{
			$filterFactory = Container::getInstance()->getFilterFactory();

			$this->ufProvider = $filterFactory->getUserFieldDataProvider($this->getFilterSettings());
		}

		return $this->ufProvider;
	}

	/**
	 * @return DataProvider[]
	 */
	protected function getClientFilterProviders(): array
	{
		if ($this->clientFilterProviders === null)
		{
			$filterFactory = Container::getInstance()->getFilterFactory();
			$this->clientFilterProviders = $filterFactory->getSupportedClientDataProviders(
				$this->getFilterSettings(),
			);
		}

		return $this->clientFilterProviders;
	}

	/**
	 * @return Client\ListDataProvider[]
	 */
	protected function getClientProviders(): array
	{
		if ($this->clientProviders === null)
		{
			$clientProviders = [];
			$factory = $this->getFactory($this->getEntityTypeId());
			if ($factory->isClientContactEnabled())
			{
				$clientProviders[] = $this->createClientProvider(\CCrmOwnerType::Contact);
			}
			if ($factory->isClientCompanyEnabled())
			{
				$clientProviders[] = $this->createClientProvider(\CCrmOwnerType::Company);
			}

			$this->clientProviders = $clientProviders;
		}

		return $this->clientProviders;
	}

	protected function createClientProvider(int $clientEntityTypeId): Client\ListDataProvider
	{
		$dataProvider = new Client\ListDataProvider($clientEntityTypeId);
		$dataProvider->setGridId($this->getGridId());

		$entityTypeId = $this->getEntityTypeId();
		if (EntityType::isValid($entityTypeId))
		{
			$categoryId = $this->getCategoryIdOfTheSelection();
			$dataProvider->setOwner(
				EntityType::fromId($entityTypeId),
				$categoryId === null ? null : [$categoryId],
				Container::getInstance()->getContext()->getUserId(),
			);
		}

		return $dataProvider;
	}

	final protected function getFieldRestrictionManager(): FieldRestrictionManager
	{
		if ($this->fieldRestrictionManager === null)
		{
			$restrictionTypes = [
				FieldRestrictionManagerTypes::OBSERVERS,
			];
			if ($this->getFactory($this->getEntityTypeId())->isClientFieldsEnabled())
			{
				$restrictionTypes[] = FieldRestrictionManagerTypes::CLIENT;
			}

			$this->fieldRestrictionManager = new FieldRestrictionManager(
				FieldRestrictionManager::MODE_KANBAN,
				$restrictionTypes,
				$this->getEntityTypeId(),
			);
		}

		return $this->fieldRestrictionManager;
	}

	protected function getPreparedFilter(): array
	{
		$filter = $this->getBaseFilter();
		$filterParams = $this->getFilterParams();

		$presetId = (string)($filterParams['FILTER_PRESET_ID'] ?? '');

		if ($this->usesStoredFilter($presetId))
		{
			// read only: the pointer already names the filter the list is under, nothing to write. The
			// preset it names may have been saved before a field was closed, so it is cut like any other
			return $this->getUnavailableFieldFilter()->sanitizeFilter(
				$this->readStoredFilter($this->getFilterOptions(), $filter)
			);
		}

		if ($presetId !== '')
		{
			// the pointer of the list is written under the resolved id too, so it is resolved here and
			// not only inside setFilterPreset()
			$presetId = FilterRequest::resolvePresetId($presetId);
			$filterOptions = $this->getFilterOptions();
			$this->setFilterPreset($presetId, $filterOptions);

			$params = $filterOptions->setCurrentFilterPresetId($presetId)->getFilter();
			$filter = array_merge($params, $filter);
		}

		// A preset saved before a field was closed still carries its condition in the options.
		return $this->getUnavailableFieldFilter()->sanitizeFilter($filter);
	}

	protected function setFilterPreset(string $presetId, Options $filterOptions): void
	{
		$presetId = FilterRequest::resolvePresetId($presetId);

		// "filter_rows" do not contain restricted columns, but "fields" still contain
		// we need to remove restricted columns from "fields" to remove them from actual search conditions
		$this->removeValuesWithoutRows($filterOptions, $presetId);

		parent::setFilterPreset($presetId, $filterOptions);
	}

	protected function getFilterOptions(): Options
	{
		if (!$this->filterOptions)
		{
			$filterOptions = new Options($this->getGridId(), $this->getFilterPresets());
			$this->getFieldRestrictionManager()->removeRestrictedFields($filterOptions);
			$this->filterOptions = $filterOptions;
		}

		return $this->filterOptions;
	}

	protected function getFilterPresets(): array
	{
		if ($this->getEntityTypeId() === \CCrmOwnerType::Company)
		{
			return (new Company())->getDefaultPresets();
		}

		if ($this->getEntityTypeId() === \CCrmOwnerType::Contact)
		{
			return (new Contact())->getDefaultPresets();
		}

		return [];
	}

	protected function buildParameters(array $filter = [], ?PageNavigation $pageNavigation = null): array
	{
		$params = [
			'limit' => self::LIMIT,
			'offset' => $pageNavigation ? $pageNavigation->getOffset() : 0,
		];

		if (!empty($filter))
		{
			$params['filter'] = $filter;
		}
		else
		{
			$params['filter'] = $this->getUnavailableFieldFilter()->sanitizeFilter($this->getFilterParams());
		}

		$params['order'] = ['ID' => 'DESC'];

		return $params;
	}

	protected function getPreparedItems(array $parameters = []): array
	{
		$entityTypeId = $this->getEntityTypeId();
		$fieldsCollection = $this->getFieldsCollection();
		$fieldsMap = $this->getFieldsMap();

		$displayedFields = $this->getDisplayedFields($fieldsCollection, $fieldsMap);

		$parameters['select'] = $this->getSelectFields($displayedFields);
		$items = $this->getItems($entityTypeId, $parameters);
		$this->appendRelatedEntitiesValues($items);
		$this->prepareActivityCounters($items);

		return $items;
	}

	protected function getFieldsCollection(): Collection
	{
		if ($this->fieldsCollection === null)
		{
			$fieldsCollection = clone $this->getFactory($this->getEntityTypeId())->getFieldsCollection();
			foreach ($this->getClientProviders() as $clientProvider)
			{
				$fieldsCollection->merge($clientProvider->getFieldsCollection());
			}

			$this->fieldsCollection = $fieldsCollection;
		}

		return $this->fieldsCollection;
	}

	protected function getFieldsMap(): array
	{
		if ($this->fieldsMap === null)
		{
			$this->fieldsMap = array_flip($this->getFactory($this->getEntityTypeId())->getFieldsMap());
		}

		return $this->fieldsMap;
	}

	protected function getDisplayedFields(Collection $fieldsCollection, array $fieldsMap): array
	{
		$showedFields = $this->getShowedFieldsList($fieldsCollection, $fieldsMap);

		$results = [];
		foreach ($showedFields as $displayFieldName)
		{
			$results[$displayFieldName] =
				$this
					->createField($displayFieldName, $fieldsCollection)
					->setContext(Field::MOBILE_CONTEXT) // @todo need more flexible just like in kanban
			;
		}

		return $results;
	}

	protected function getShowedFieldsList(Collection $fieldsCollection, array $fieldsMap): array
	{
		if (empty($this->showedFieldsList))
		{
			$showedFieldsNames = $this->getShowedFieldsNames($fieldsCollection);

			$this->showedFieldsList = [];
			foreach ($showedFieldsNames as $showedFieldName)
			{
				$showedFieldName = trim($showedFieldName);
				$showedFieldName = ($fieldsMap[$showedFieldName] ?? $showedFieldName);

				if (!empty($showedFieldName) && $fieldsCollection->hasField($showedFieldName))
				{
					$this->showedFieldsList[] = $showedFieldName;
				}
			}
		}

		return $this->showedFieldsList;
	}

	protected function getShowedFieldsNames(Collection $fieldsCollection): array
	{
		$compactFieldsNames = $this->resolveCompactShowedFields();
		if ($compactFieldsNames !== null)
		{
			return $this->withoutHiddenColumns($compactFieldsNames);
		}

		$options = $this->getCurrentOptions();

		if ($options['columns'] === '' || $options['columns'] === null)
		{
			$visibleFieldsNames = [];
			foreach ($fieldsCollection as $field)
			{
				if ($field === null)
				{
					continue;
				}

				$showUserFieldInList = ($field->isUserField() && $field->getUserField()['SHOW_IN_LIST'] === 'Y');
				if (
					$showUserFieldInList
					|| in_array($field->getName(), self::DEFAULT_SHOW_FIELD_NAMES)
				)
				{
					$visibleFieldsNames[] = $field->getName();
				}
			}
		}
		else
		{
			$visibleFieldsNames = explode(',', $options['columns']);
		}

		$this->addFieldAliases($visibleFieldsNames);

		return $this->withoutHiddenColumns($visibleFieldsNames);
	}

	/**
	 * Saved columns come from the settings of the desktop grid and may name a field closed to the reader
	 * after they were saved; the compact set is fixed by the product and may name one too.
	 */
	private function withoutHiddenColumns(array $fieldNames): array
	{
		$filter = $this->getUnavailableFieldFilter();
		if (!$filter->isActive())
		{
			return $fieldNames;
		}

		$hidden = array_fill_keys([...$filter->hiddenColumnNames(), ...$filter->hiddenFieldNames()], true);

		return array_filter($fieldNames, static fn ($fieldName): bool => !isset($hidden[trim((string)$fieldName)]));
	}

	protected function getCurrentOptions(): array
	{
		$options = $this->getOptions();

		return ($options ? $options['views'][$options['current_view']] : []);
	}

	/**
	 * @return array|false|mixed
	 */
	protected function getOptions()
	{
		return $this->getGridOptions()->GetOptions();
	}

	protected function getGridOptions(): \Bitrix\Main\Grid\Options
	{
		// Built anew on every call, as the check of the cache never matched
		$this->gridOptions = new \Bitrix\Main\Grid\Options($this->getGridId(), $this->getFilterPresets());

		return $this->gridOptions;
	}

	protected function addFieldAliases(array &$fieldNames): void
	{
		foreach ($this->getFieldAliases() as $name => $alias)
		{
			$index = array_search($name, $fieldNames, true);
			if ($index !== false)
			{
				unset($fieldNames[$index]);
				$fieldNames[] = $alias;
			}
		}
	}

	protected function getFieldAliases(): array
	{
		if ($this->getEntityTypeId() === \CCrmOwnerType::Company)
		{
			return [
				'ASSIGNED_BY' => 'ASSIGNED_BY_ID',
				'CREATED_BY' => 'CREATED_BY_ID',
				'MODIFY_BY' => 'MODIFY_BY_ID',
			];
		}

		if ($this->getEntityTypeId() === \CCrmOwnerType::Contact)
		{
			return [
				'ASSIGNED_BY' => 'ASSIGNED_BY_ID',
				'CREATED_BY' => 'CREATED_BY_ID',
				'MODIFY_BY' => 'MODIFY_BY_ID',
			];
		}

		return [];
	}

	protected function getSelectFields(array $displayedFields = []): array
	{
		$displayedFieldNames = array_keys($displayedFields);
		foreach ($this->getClientProviders() as $clientProvider)
		{
			$clientProvider->prepareSelect($displayedFieldNames);
		}

		$selectFields = array_unique([
			...$displayedFieldNames,
			...$this->getDefaultSelectFieldNames(),
		]);

		return $this->withoutHiddenSelectFields($selectFields);
	}

	/**
	 * The default select names multifields and other fields past the settings of the columns, and it
	 * spells some of them the way the entity does, so both spellings of a closed field are dropped.
	 */
	private function withoutHiddenSelectFields(array $selectFields): array
	{
		$filter = $this->getUnavailableFieldFilter();
		if (!$filter->isActive())
		{
			return $selectFields;
		}

		$factory = $this->getFactory($this->getEntityTypeId());
		$hidden = [];
		foreach ($filter->hiddenFieldNames() as $fieldName)
		{
			$hidden[$fieldName] = true;
			$hidden[$factory->getEntityFieldNameByMap($fieldName)] = true;
		}

		return array_filter($selectFields, static fn ($fieldName): bool => !isset($hidden[$fieldName]));
	}

	protected function getDefaultSelectFieldNames(): array
	{
		if ($this->getEntityTypeId() === \CCrmOwnerType::Company)
		{
			return [
				'DATE_CREATE',
				'ID',
				'TITLE',
				'PHONE',
				'EMAIL',
				'ASSIGNED_BY_ID',
			];
		}

		if ($this->getEntityTypeId() === \CCrmOwnerType::Contact)
		{
			return [
				'DATE_CREATE',
				'ID',
				'HONORIFIC',
				'NAME',
				'SECOND_NAME',
				'LAST_NAME',
				'COMPANY_ID',
				'PHONE',
				'EMAIL',
				'ASSIGNED_BY_ID',
			];
		}

		if ($this->isMultifieldsCapable())
		{
			// the block of communications does not depend on the columns and the view of the list
			$factory = $this->getFactory($this->getEntityTypeId());
			$fieldNames = ['TITLE', Item::FIELD_NAME_FM];
			// the columns of the links exist in the table of every type, the client switches of the type tell
			$linkFields = [
				Item::FIELD_NAME_CONTACT_ID => $factory->isClientContactEnabled(),
				Item::FIELD_NAME_COMPANY_ID => $factory->isClientCompanyEnabled(),
			];
			foreach ($linkFields as $fieldName => $isClientEnabled)
			{
				if ($isClientEnabled && $factory->isFieldExists($fieldName))
				{
					$fieldNames[] = $fieldName;
				}
			}

			return $fieldNames;
		}

		return [
			'TITLE',
		];
	}

	protected function getItems(int $entityTypeId, array $parameters): array
	{
		// the drawer answers about a field of its own numbers with the keys of a numeric form, while
		// the provider of the list reads that field as the text one the CRM filter calls it
		[$filter, $requestFilter] = NumberFields::conditionsAndRest($parameters['filter'] ?? []);
		$filterFields = $this->getFilterFieldsArray();
		// @phpstan-ignore method.notFound (every crm data provider of a list declares it, the factory types the base)
		$this->getProvider()->prepareListFilter($filter, $requestFilter);
		// @phpstan-ignore method.notFound (every crm data provider of a list declares it, the factory types the base)
		$this->getUfProvider()->prepareListFilter($filter, $filterFields, $requestFilter);
		$this->prepareActivityFilter($filter);
		$this->prepareEntityTypeFilter($filter);
		$this->prepareCategoryFilter($filter, $requestFilter);
		$this->prepareClientFilter($filter, $filterFields, $requestFilter);
		$parameters['filter'] = $this->getProvider()->prepareFilterValue($filter);

		$items = $this->getFactory($entityTypeId)->getItemsFilteredByPermissions($parameters);

		return $this->getFormattedItemsResults($items);
	}

	protected function getFilterFieldsArray(): array
	{
		$entityFilter = \Bitrix\Crm\Filter\Factory::createEntityFilter($this->getFilterSettings());

		return $entityFilter->getFieldArrays();
	}

	protected function prepareActivityFilter(array &$filter): void
	{
		if (isset($filter['=ACTIVITY_COUNTER']))
		{
			if (is_array($filter['=ACTIVITY_COUNTER']))
			{
				$counterTypeId = EntityCounterType::joinType(
					array_filter($filter['=ACTIVITY_COUNTER'], 'is_numeric')
				);
			}
			else
			{
				$counterTypeId = (int)$filter['=ACTIVITY_COUNTER'];
			}

			if ($counterTypeId > 0)
			{
				$counterUserIds = [];
				if (isset($filter['=ASSIGNED_BY_ID']))
				{
					if (is_array($filter['=ASSIGNED_BY_ID']))
					{
						$counterUserIds = array_filter($filter['=ASSIGNED_BY_ID'], 'is_numeric');
					}
					elseif ($filter['=ASSIGNED_BY_ID'] > 0)
					{
						$counterUserIds[] = (int)$filter['=ASSIGNED_BY_ID'];
					}
				}

				$counter = EntityCounterFactory::create($this->getEntityTypeId(), $counterTypeId);
				$filter['@ID'] = new SqlExpression($counter->getEntityListSqlExpression([
					'USER_IDS' => $counterUserIds,
				]));

				unset($filter['=ASSIGNED_BY_ID'], $filter['=ACTIVITY_COUNTER']);
			}
		}
	}

	protected function prepareEntityTypeFilter(array &$filter): void
	{
		if ($this->getEntityTypeId() === \CCrmOwnerType::Company)
		{
			$filter['=IS_MY_COMPANY'] = 'N';
		}
	}

	protected function prepareCategoryFilter(array &$filter, array $requestFilter): void
	{
		if (isset($requestFilter['CATEGORY_ID']))
		{
			$category = $this->initCategory((int)$requestFilter['CATEGORY_ID']);
			if ($category)
			{
				$filter = $category->getItemsFilter($filter);
			}
		}
	}

	protected function prepareClientFilter(array &$filter, array $filterFields, array $requestFilter): void
	{
		foreach ($this->getClientFilterProviders() as $clientDataProvider)
		{
			if ($clientDataProvider instanceof ClientDataProvider)
			{
				$clientDataProvider->prepareListFilter($filter, $requestFilter);
			}
			elseif ($clientDataProvider instanceof ClientUserFieldDataProvider)
			{
				$clientDataProvider->prepareListFilter($filter, $filterFields, $requestFilter);
			}
		}
	}

	protected function getFormattedItemsResults(array $items = []): array
	{
		$results = [];
		foreach ($items as $item)
		{
			$results[$item->getId()] = $this->getItemData($item);
		}

		return $results;
	}

	protected function getItemData(Item $item): array
	{
		if (
			$this->getEntityTypeId() === \CCrmOwnerType::Company
			|| $this->getEntityTypeId() === \CCrmOwnerType::Contact
			|| $this->isMultifieldsCapable()
		)
		{
			$data = array_merge(
				$item->getData(),
				[
					'FM' => $item->getFm(),
				]
			);
		}
		else
		{
			$data = $item->getData();
		}

		return $this->getUnavailableFieldFilter()->filterItemData($data);
	}

	protected function appendRelatedEntitiesValues(array &$items): void
	{
		foreach ($this->getClientProviders() as $clientProvider)
		{
			$clientProvider->appendResult($items);
		}

		if ($this->isMultifieldsCapable())
		{
			$this->appendMultifieldsClient($items);

			return;
		}

		if ($this->entityTypeId !== \CCrmOwnerType::Company && $this->entityTypeId !== \CCrmOwnerType::Contact)
		{
			return;
		}

		if ($this->entityTypeId === \CCrmOwnerType::Company)
		{
			$clientType = \CCrmOwnerType::ContactName;
			$companyIdsMap = [];
			$companyIds = array_column($items, 'ID');
			$bindingsByCompany = ContactCompanyTable::getBulkCompanyBindings($companyIds);

			$unavailableFieldFilter = $this->getUnavailableFieldFilter();
			foreach ($items as $item)
			{
				// The contacts of a company are the value of its binding, closed or open by the category of the row.
				if ($unavailableFieldFilter->isHiddenInItem(Item::FIELD_NAME_CONTACT_IDS, $item))
				{
					continue;
				}

				foreach ($bindingsByCompany[$item['ID']] ?? [] as $binding)
				{
					$companyIdsMap[(int)$binding['CONTACT_ID']] = $item['ID'];
				}
			}

			$contacts = $this->getAccessibleClients(array_keys($companyIdsMap), \CCrmOwnerType::Contact);
			foreach ($contacts as $contact)
			{
				$itemId = $companyIdsMap[$contact['ID']];
				$contactInfo = Client\Info::get($contact, $clientType, $contact['TITLE'], false);
				$items[$itemId][$clientType][] = array_merge(...$contactInfo[mb_strtolower($clientType)]);
			}
		}

		if ($this->entityTypeId === \CCrmOwnerType::Contact)
		{
			$companiesIds = [];
			foreach ($items as $item)
			{
				if (!empty($item['COMPANY_ID']))
				{
					$companiesIds[] = $item['COMPANY_ID'];
				}
			}

			$contacts = $this->getAccessibleClients($companiesIds, \CCrmOwnerType::Company);
			$clientType = \CCrmOwnerType::CompanyName;

			foreach ($items as &$item)
			{
				if (empty($item['COMPANY_ID']))
				{
					continue;
				}

				$companyId = $item['COMPANY_ID'];
				if (isset($contacts[$companyId]))
				{
					$company = $contacts[$companyId];
					$company['ID'] = $companyId;

					$companyInfo = Client\Info::get($company, $clientType, $company['TITLE'], false);
					$item[$clientType] = $companyInfo[mb_strtolower($clientType)];
				}
			}
		}

		unset($item);
	}

	private function isMultifieldsCapable(): bool
	{
		$entityTypeId = $this->getEntityTypeId();

		return \CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId)
			&& (Container::getInstance()->getFactory($entityTypeId)?->isMultiFieldsEnabled() ?? false);
	}

	private function appendMultifieldsClient(array &$items): void
	{
		$clientFields = [
			\CCrmOwnerType::Contact => Item::FIELD_NAME_CONTACT_ID,
			\CCrmOwnerType::Company => Item::FIELD_NAME_COMPANY_ID,
		];

		$clients = [];
		foreach ($clientFields as $clientTypeId => $fieldName)
		{
			$ids = array_unique(array_filter(array_map(
				static fn (array $item): int => (int)($item[$fieldName] ?? 0),
				$items,
			)));
			$clients[$clientTypeId] = $this->getAccessibleClients(array_values($ids), $clientTypeId);
		}

		$entityTypeId = $this->getEntityTypeId();
		$ownType = mb_strtolower(\CCrmOwnerType::ResolveName($entityTypeId));
		foreach ($items as &$item)
		{
			$client = $this->getMultifieldsInfo($entityTypeId, $item, $ownType, (string)($item['TITLE'] ?? ''));
			foreach ($clientFields as $clientTypeId => $fieldName)
			{
				$clientData = $clients[$clientTypeId][(int)($item[$fieldName] ?? 0)] ?? null;
				if ($clientData === null)
				{
					continue;
				}

				$clientInfo = $this->getMultifieldsInfo(
					$clientTypeId,
					$clientData,
					\CCrmOwnerType::ResolveName($clientTypeId),
					$clientData['TITLE'],
				);
				foreach ($clientInfo as &$blocks)
				{
					foreach ($blocks as &$block)
					{
						$block['hidden'] = false;
						$block['hiddenInKanbanFields'] = true;
					}
					unset($block);
				}
				unset($blocks);

				$client = array_merge($client, $clientInfo);
			}

			if ($client !== [])
			{
				$item['client'] = $client;
			}
		}
		unset($item);
	}

	private function getMultifieldsInfo(int $ownerTypeId, array $ownerData, string $type, string $title): array
	{
		$multifields = new Multifield\Collection();
		foreach ($ownerData['FM'] ?? [] as $value)
		{
			if ($value->getTypeId() !== Multifield\Type\Web::ID)
			{
				$multifields->add($value);
			}
		}

		// Info gives a block for an empty collection, an owner without communications gives none here
		if ($multifields->isEmpty())
		{
			return [];
		}

		$owner = [
			'entityTypeId' => $ownerTypeId,
			'id' => (int)$ownerData['ID'],
		];
		$info = Client\Info::get(['ID' => $ownerData['ID'], 'FM' => $multifields], $type, $title);
		foreach ($info as &$blocks)
		{
			foreach ($blocks as &$block)
			{
				foreach ($block as &$records)
				{
					if (is_array($records))
					{
						$records = array_map(
							static fn (array $record): array => $record + ['owner' => $owner],
							$records,
						);
					}
				}
				unset($records);
			}
			unset($block);
		}
		unset($blocks);

		return $info;
	}

	protected function getAccessibleClients(array $ids, int $entityTypeId): array
	{
		if (empty($ids))
		{
			return [];
		}

		$isCompany = $entityTypeId === \CCrmOwnerType::Company;
		$parameters = [
			'filter' => [
				'@ID' => $ids,
			],
		];

		if ($isCompany)
		{
			$parameters['select'] = [
				'ID',
				'TITLE',
			];
		}

		$clients = Container::getInstance()
			->getFactory($entityTypeId)
			?->getItemsFilteredByPermissions($parameters)
			?? []
		;
		$multifieldsByClient = $this->getContactMultifields(
			array_map(static fn (Item $client): int => $client->getId(), $clients),
			$entityTypeId,
		);

		$categoryIdsByClient = [];
		foreach ($clients as $client)
		{
			$categoryIdsByClient[$client->getId()] = $client->isCategoriesSupported() ? $client->getCategoryId() : null;
		}

		// The categories of the clients are asked for at once, not one by one as the loop below meets them.
		$unavailableFieldFilter = $this->getUnavailableFieldFilter();
		$unavailableFieldFilter->preloadMultifields($entityTypeId, array_values($categoryIdsByClient));

		$accessibleEntities = [];
		foreach ($clients as $client)
		{
			$clientId = $client->getId();
			$accessibleEntities[$clientId] = [
				'ID' => $clientId,
				'TITLE' => $isCompany ? $client->getTitle() : $client->getFormattedName(),
				'FM' => $unavailableFieldFilter->filterMultifields(
					$entityTypeId,
					$multifieldsByClient[$clientId] ?? new Multifield\Collection(),
					$categoryIdsByClient[$clientId],
				),
			];
		}

		return $accessibleEntities;
	}

	/**
	 * @return array<int, Multifield\Collection>
	 */
	private function getContactMultifields(array $contactIds, int $ownerTypeId = \CCrmOwnerType::Contact): array
	{
		if ($contactIds === [])
		{
			return [];
		}

		$multifieldsByContact = [];
		$phoneValues = [];
		$rows = FieldMultiTable::getList([
			'select' => ['ID', 'ELEMENT_ID', 'TYPE_ID', 'VALUE_TYPE', 'VALUE'],
			'filter' => [
				'=ENTITY_ID' => \CCrmOwnerType::ResolveName($ownerTypeId),
				'@ELEMENT_ID' => $contactIds,
			],
			'order' => ['ID' => 'ASC'],
		]);
		while ($row = $rows->fetch())
		{
			$contactId = (int)$row['ELEMENT_ID'];
			$multifieldsByContact[$contactId] ??= new Multifield\Collection();
			$value = Multifield\Assembler::valueByDatabaseRow($row);
			$multifieldsByContact[$contactId]->add($value);

			if ($value->getTypeId() === \CCrmFieldMulti::PHONE)
			{
				$phoneValues[$value->getId()] = $value;
			}
		}

		foreach (\CCrmFieldMulti::GetPhoneCountryList(array_keys($phoneValues)) as $fieldId => $countryCode)
		{
			if (isset($phoneValues[$fieldId]))
			{
				$phoneValues[$fieldId]->setValueExtra(
					(new Multifield\ValueExtra())->setCountryCode($countryCode),
				);
			}
		}

		return $multifieldsByContact;
	}

	public function prepareFilterPresets(Entity $entity, array $presets, ?string $defaultPresetName): array
	{
		$preparedPresets = parent::prepareFilterPresets($entity, $presets, $defaultPresetName);
		$availableFields = array_keys(array_merge($entity->getBaseFields(), $entity->getUserFields()));

		$this->markUnsupportedPresetsAsDisabled($preparedPresets, $presets, $availableFields);

		return $preparedPresets;
	}

	private function markUnsupportedPresetsAsDisabled(
		array &$preparedPresets,
		array $presets,
		array $availableFields
	): void
	{
		$preparedPresetIds = array_column($preparedPresets, 'id');

		foreach ($presets as $presetId => $preset)
		{
			if (empty($preset['fields']))
			{
				continue;
			}

			$fieldNames = $this->getPresetFilterFieldNames($preset['fields']);
			$unsupportedFieldIds = array_diff($fieldNames, $availableFields);
			if (empty($unsupportedFieldIds))
			{
				continue;
			}

			$foundKey = array_search($presetId, $preparedPresetIds, true);
			if (!$foundKey)
			{
				continue;
			}

			$preparedPresets[$foundKey]['disabled'] = true;
			$preparedPresets[$foundKey]['unsupportedFields'] = $this->getUnsupportedFields($unsupportedFieldIds);
		}
	}

	private function getPresetFilterFieldNames(array $presetFields): array
	{
		$fieldNames = [];
		// @phpstan-ignore method.notFound (every crm data provider of a list declares it, the factory types the base)
		$this->getProvider()->prepareListFilter($fieldNames, $presetFields);
		// @phpstan-ignore method.notFound (every crm data provider of a list declares it, the factory types the base)
		$this->getUfProvider()->prepareListFilter($fieldNames, $this->getFilterFieldsArray(), $presetFields);

		return array_map(
			static fn($fieldName): string => \CSqlUtil::GetFilterOperation($fieldName)['FIELD'],
			array_keys($fieldNames),
		);
	}

	private function getUnsupportedFields(array $fieldIds): array
	{
		$filterSettings = $this->getProvider()->getSettings();
		// @phpstan-ignore argument.type (the provider keeps the EntitySettings of getFilterSettings() it was built from)
		$filter = \Bitrix\Crm\Filter\Factory::createEntityFilter($filterSettings);

		$result = [];
		foreach ($fieldIds as $fieldId)
		{
			$field = $filter->getField($fieldId);
			if ($field)
			{
				$result[] = [
					'id' => $fieldId,
					'name' => $field->getName(),
				];
			}
		}

		return $result;
	}

	/**
	 * Only a pipeline {@see prepareCategoryFilter} narrows the rows to; otherwise the rows may come from any.
	 * Contacts and companies are an exception: their filter provider always narrows the rows to the category
	 * of its settings, so a list of them never mixes categories.
	 */
	protected function getCategoryIdOfTheSelection(): ?int
	{
		$categoryId = $this->getFilterParams()['CATEGORY_ID'] ?? null;
		if ($categoryId === null || !$this->getFactory($this->getEntityTypeId())->isCategoriesSupported())
		{
			return $this->getCategoryIdOfTheProvider();
		}

		return $this->initCategory((int)$categoryId)?->getId() ?? $this->getCategoryIdOfTheProvider();
	}

	private function getCategoryIdOfTheProvider(): ?int
	{
		$settings = $this->getProvider()->getSettings();
		if ($settings instanceof ContactSettings || $settings instanceof CompanySettings)
		{
			// the settings are built out of the name of the list, and the name carries whatever category the
			// device named - one nobody has among them; such a list is cut by the rules of every category
			$categoryId = (int)$settings->getCategoryId();
			$isKnown = $categoryId === 0 || $this->getFactory($this->getEntityTypeId())->getCategory($categoryId);

			return $isKnown ? $categoryId : null;
		}

		return null;
	}

	protected function initCategory(?int $categoryId = null): ?Category
	{
		$factory = $this->getFactory($this->getEntityTypeId());
		if ($categoryId <= 0)
		{
			return ($factory->isCategoriesEnabled() ? null : $factory->createDefaultCategoryIfNotExist());
		}

		$category = $factory->getCategory($categoryId);

		return ($category ?? null);
	}
}
