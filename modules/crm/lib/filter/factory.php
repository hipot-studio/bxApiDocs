<?php

namespace Bitrix\Crm\Filter;

use Bitrix\Crm;
use Bitrix\Crm\Component\EntityList;
use Bitrix\Crm\Component\EntityList\GridId;
use Bitrix\Crm\Filter\FieldsTransform\UserBasedField;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Tracking;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Filter\DataProvider;

class Factory
{
	public function getSettings(int $entityTypeId, string $filterId, ?array $parameters = []): EntitySettings
	{
		$parameters = (array)$parameters;
		$parameters['ID'] = $filterId;

		if ($entityTypeId === \CCrmOwnerType::Lead)
		{
			return new LeadSettings($parameters);
		}
		if ($entityTypeId === \CCrmOwnerType::Deal)
		{
			return new DealSettings($parameters);
		}
		if ($entityTypeId === \CCrmOwnerType::Contact)
		{
			return new ContactSettings($parameters);
		}
		if ($entityTypeId === \CCrmOwnerType::Company)
		{
			return new CompanySettings($parameters);
		}
		if ($entityTypeId === \CCrmOwnerType::Quote)
		{
			return new QuoteSettings($parameters);
		}
		if ($entityTypeId === \CCrmOwnerType::Invoice)
		{
			return new InvoiceSettings($parameters);
		}
		if ($entityTypeId === \CCrmOwnerType::Order)
		{
			return new OrderSettings($parameters);
		}
		if ($entityTypeId === \CCrmOwnerType::Activity)
		{
			return new ActivitySettings($parameters);
		}
		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId))
		{
			$type = $parameters['type'] ?? null;
			if (!$type)
			{
				$type = Crm\Service\Container::getInstance()->getTypeByEntityTypeId($entityTypeId);
			}
			if ($type)
			{
				return new ItemSettings($parameters, $type);
			}
		}

		$entityTypeName = \CCrmOwnerType::ResolveName($entityTypeId);
		throw $this->getNotSupportedException($entityTypeName);
	}

	public function getDataProvider(Main\Filter\EntitySettings $settings): \Bitrix\Main\Filter\DataProvider
	{
		if ($settings instanceof LeadSettings)
		{
			return new LeadDataProvider($settings);
		}
		if ($settings instanceof DealSettings)
		{
			return new DealDataProvider($settings);
		}
		if ($settings instanceof ContactSettings)
		{
			return new ContactDataProvider($settings);
		}
		if ($settings instanceof CompanySettings)
		{
			return new CompanyDataProvider($settings);
		}
		if ($settings instanceof QuoteSettings)
		{
			return new QuoteDataProvider($settings);
		}
		if ($settings instanceof InvoiceSettings)
		{
			return new InvoiceDataProvider($settings);
		}
		if ($settings instanceof OrderSettings)
		{
			return new OrderDataProvider($settings);
		}
		if ($settings instanceof ActivitySettings)
		{
			return new ActivityDataProvider($settings);
		}
		if ($settings instanceof TimelineSettings)
		{
			return new TimelineDataProvider($settings);
		}
		if ($settings instanceof ItemSettings)
		{
			$factory = Crm\Service\Container::getInstance()->getFactory($settings->getType()->getEntityTypeId());
			if ($factory)
			{
				return new ItemDataProvider($settings, $factory);
			}
		}

		throw $this->getNotSupportedException($settings->getEntityTypeName());
	}

	public function getUserFieldDataProvider(Main\Filter\EntitySettings $settings): DataProvider
	{
		if ($settings instanceof ItemSettings)
		{
			return new ItemUfDataProvider($settings);
		}

		return new UserFieldDataProvider($settings);
	}

	public function getRequisiteDataProvider(EntitySettings $settings): RequisiteDataProvider
	{
		return new RequisiteDataProvider($settings);
	}

	public function getSupportedClientDataProviders(EntitySettings $settings): array
	{
		if (!$settings->isClientFilterSupported())
		{
			return [];
		}

		return $this->getClientDataProviders($settings, $settings->isClientCompanyFilterSupported());
	}

	public function getClientDataProviders(EntitySettings $settings, bool $withCompany = true): array
	{
		$dataProviders = [];
		foreach ($this->getClientEntityTypeIds($withCompany) as $clientEntityTypeId)
		{
			$dataProviders[] = new ClientDataProvider($clientEntityTypeId, $settings);
			$dataProviders[] = new ClientUserFieldDataProvider($clientEntityTypeId, $settings);
		}

		return $dataProviders;
	}

	private function getClientEntityTypeIds(bool $withCompany): array
	{
		$clientEntityTypeIds = [];
		$clientEntityTypeIds[] =
			$withCompany
				? \Bitrix\Crm\Component\EntityList\ClientDataProvider::getPriorityEntityTypeId()
				: \CCrmOwnerType::Contact
		;

		if ($withCompany)
		{
			$firstClientEntityId = reset($clientEntityTypeIds);
			$clientEntityTypeIds[] =
				($firstClientEntityId === \CCrmOwnerType::Contact)
					? \CCrmOwnerType::Company
					: \CCrmOwnerType::Contact
			;
		}

		return $clientEntityTypeIds;
	}

	public function getFilter(EntitySettings $settings, ?array $parameters = []): ?Filter
	{
		$filterId = $settings->getID();
		$parameters = (array)$parameters;
		$factory = Container::getInstance()->getFactory($settings->getEntityTypeID());
		$provider = $this->getDataProvider($settings);
		if (!$provider)
		{
			throw $this->getNotSupportedException($settings->getEntityTypeName());
		}

		$additionalProviders = HeaderSections::getInstance()->additionalProviders($settings, $this);

		$parameters['filterFieldsCallback'] = null;
		$parameters['modifyFieldsCallback'] = null;

		if (
			$settings instanceof ISettingsSupportsCategory
			&& $factory
			&& ($categoryId = $settings->getCategoryId())
			&& ($category = $factory->getCategory($categoryId))
		)
		{
			$parameters['filterFieldsCallback'] = function ($code) use ($factory, $category)
			{
				// filter out tracking fields for categories that do not support tracking
				if (
					in_array($code, Tracking\UI\Filter::getFields(), true)
					&& !$category->isTrackingEnabled()
				)
				{
					return false;
				}

				// filter out category-specific disabled fields
				return !in_array(
					$factory->getCommonFieldNameByMap($code),
					$category->getDisabledFieldNames(),
					true
				);
			};

			$categoryUISettings = $category->getUISettings();
			$defaultFilterFields = isset($categoryUISettings['grid']['defaultFields'])
				? $categoryUISettings['filter']['defaultFields']
				: [];

			if ($defaultFilterFields)
			{
				$parameters['modifyFieldsCallback'] = function (Main\Filter\Field $field) use ($defaultFilterFields)
				{
					$field->markAsDefault(
						in_array($field->getId(), $defaultFilterFields, true)
					);

					return $field;
				};
			}
		}

		return $this->createFilter($filterId, $provider, $additionalProviders, $parameters);
	}

	public function createFilter(
		$ID,
		DataProvider $entityDataProvider,
		array $extraDataProviders = null,
		array $params = null
	): Filter
	{
		$params = (array)$params;
		$params['filterFieldsCallback'] = $this->composeFilterFieldsCallback(
			$entityDataProvider,
			$params['filterFieldsCallback'] ?? null,
		);

		return new Filter($ID, $entityDataProvider, (array)$extraDataProviders, $params);
	}

	/**
	 * The composition of a filter is cut by two independent rules, and they are joined here rather than
	 * in {@see self::getFilter()}: the list of items and the kanban of a dynamic type build their filter
	 * by calling this method straight away, so a rule living one level above would never reach them.
	 *
	 * The rules stay independent on purpose. The old one - the fields switched off in a pipeline - needs
	 * a pipeline and is built by the caller; the new one - the system fields closed to the reader
	 * (API-08) - holds whether a pipeline is known or not, so dropping the category must not drop it.
	 *
	 * A filter that offers the fields of the clients loses the closed system fields of each client and, with
	 * the binding to a client closed, the whole client - from the source the columns of the client read
	 * ({@see \Bitrix\Crm\Component\EntityList\ClientDataProvider::closedClientFieldsOf()}). Only such a filter
	 * is asked: elsewhere the prefix of a client may start a field of the record itself (the name of the
	 * company of a lead).
	 *
	 * The closed names are read once per filter and never inside the callback: the callback runs on
	 * every field, and a read in there would turn one read of the storage into one per field (rule 6 of
	 * the decision).
	 */
	private function composeFilterFieldsCallback(
		DataProvider $entityDataProvider,
		?callable $categoryRule
	): ?callable
	{
		$unavailableNames = array_fill_keys($this->getUnavailableSystemFieldNames($entityDataProvider), true);

		$closedClientPrefixes = [];
		$settings = $entityDataProvider->getSettings();
		if ($settings instanceof EntitySettings && $settings->isClientFilterSupported())
		{
			[$closedClientIds, $closedClientPrefixes] = EntityList\ClientDataProvider::closedClientFieldsOf(
				$unavailableNames,
				Container::getInstance()->getContext()->getUserId(),
			);
			$unavailableNames += $closedClientIds;
		}

		if ($unavailableNames === [] && $closedClientPrefixes === [])
		{
			return $categoryRule;
		}

		return static function ($code) use ($unavailableNames, $closedClientPrefixes, $categoryRule): bool
		{
			if (isset($unavailableNames[$code]))
			{
				return false;
			}

			foreach ($closedClientPrefixes as $prefix)
			{
				if (str_starts_with((string)$code, $prefix))
				{
					return false;
				}
			}

			return $categoryRule === null || (bool)$categoryRule($code);
		};
	}

	/**
	 * The system fields closed to the current user, spelled the way the fields of a filter are (API-08).
	 *
	 * The dictionary is the one of the old surfaces of CRM: the filter is the surface that speaks it,
	 * and the selector of the fields of a tile of a kanban is built out of these very fields. A settings
	 * object that names no pipeline - and the view "all items", which answers a negative one - asks for
	 * the union of the restrictions of every pipeline: resolving a name in a filter happens before any
	 * row is read, so there is no single pipeline to apply.
	 *
	 * @return list<string>
	 */
	private function getUnavailableSystemFieldNames(DataProvider $entityDataProvider): array
	{
		$settings = $entityDataProvider->getSettings();
		if (!($settings instanceof EntitySettings))
		{
			return [];
		}

		$entityTypeId = (int)$settings->getEntityTypeID();
		if (!EntityType::isValid($entityTypeId))
		{
			return [];
		}

		$categoryId = $settings instanceof ISettingsSupportsCategory ? $settings->getCategoryId() : null;

		return ServiceLocator::getInstance()->get(SurfaceAvailability::class)->unavailableNames(
			EntityType::fromId($entityTypeId),
			($categoryId === null || $categoryId < 0) ? null : [$categoryId],
			Container::getInstance()->getContext()->getUserId(),
			NameDictionary::Legacy,
		);
	}

	protected function getNotSupportedException($entityTypeName): Main\NotSupportedException
	{
		return new Main\NotSupportedException(
			"Entity type: '{$entityTypeName}' is not supported in current context."
		);
	}

	/**
	 * Create Filter by specified entity type ID.
	 * @param EntitySettings $settings Entity Filter settings.
	 * @return Filter
	 * @throws Main\NotSupportedException
	 */
	public static function createEntityFilter(EntitySettings $settings)
	{
		return Crm\Service\Container::getInstance()->getFilterFactory()->getFilter($settings);
	}

	public static function createEntitySettings($entityTypeID, $filterID, array $parameters = [])
	{
		return Crm\Service\Container::getInstance()->getFilterFactory()->getSettings($entityTypeID, $filterID, $parameters);
	}

	/**
	 * Convert $parameters in suitable for EntitySettings format
	 * @param int $entityTypeId
	 * @param array $parameters
	 * @return array
	 */
	public static function convertSettingsParams(int $entityTypeId, array $parameters): array
	{
		if ($entityTypeId === \CCrmOwnerType::Deal)
		{
			if (!isset($parameters['flags']))
			{
				$parameters['flags'] = DealSettings::FLAG_NONE | DealSettings::FLAG_ENABLE_CLIENT_FIELDS;
			}
			if (isset($parameters['IS_RECURRING']))
			{
				if ($parameters['IS_RECURRING'] === 'Y')
				{
					$parameters['flags'] |= DealSettings::FLAG_RECURRING;
				}
				unset($parameters['IS_RECURRING']);
			}
		}

		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId))
		{
			$factory = Crm\Service\Container::getInstance()->getFactory($entityTypeId);
			if ($factory?->isRecurringSupported())
			{
				if (!isset($parameters['flags']))
				{
					$parameters['flags'] = Main\Filter\EntitySettings::FLAG_NONE;
				}
				if (isset($parameters['IS_RECURRING']))
				{
					if ($parameters['IS_RECURRING'] === 'Y')
					{
						$parameters['flags'] |= ItemSettings::FLAG_RECURRING;
					}
					unset($parameters['IS_RECURRING']);
				}
			}
		}


		if (isset($parameters['CATEGORY_ID']))
		{
			$parameters['categoryID'] = $parameters['CATEGORY_ID'];
			unset($parameters['CATEGORY_ID']);
		}

		return $parameters;
	}

	/**
	 * Get Settings object with correct parameters according to $gridId
	 * @param int $entityTypeId
	 * @param string $gridId
	 * @return EntitySettings
	 * @throws Main\NotSupportedException
	 */
	public static function getSettingsByGridId(int $entityTypeId, string $gridId): EntitySettings
	{
		$parameters = self::extractSettingsParamsFromGridId($entityTypeId, $gridId);
		$parameters = self::convertSettingsParams($entityTypeId, $parameters);

		return Crm\Service\Container::getInstance()->getFilterFactory()->getSettings($entityTypeId, $gridId, $parameters);
	}

	protected static function extractSettingsParamsFromGridId(int $entityTypeId, string $gridId): array
	{
		$parameters = [];

		if ($entityTypeId === \CCrmOwnerType::Deal && str_starts_with($gridId, 'CRM_DEAL_RECUR'))
		{
			$parameters['IS_RECURRING'] = 'Y';
		}

		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId))
		{
			$factory = Crm\Service\Container::getInstance()->getFactory($entityTypeId);
			if ($factory?->isRecurringSupported() && str_ends_with($gridId, '_recurring'))
			{
				$parameters['IS_RECURRING'] = 'Y';
			}
		}

		if (
			$entityTypeId === \CCrmOwnerType::Company
			&& str_starts_with($gridId, GridId::DEFAULT_GRID_ID_PREFIX . GridId::DEFAULT_GRID_MY_COMPANY_SUFFIX)
		)
		{
			$parameters['MYCOMPANY_MODE'] = true;
		}

		$factory = Crm\Service\Container::getInstance()->getFactory($entityTypeId);
		if ($factory && $factory->isCategoriesSupported())
		{
			if (in_array($entityTypeId, [\CCrmOwnerType::Contact, \CCrmOwnerType::Company]))
				// category = 0 should be used by default in contacts and companies only
			{
				$parameters['CATEGORY_ID'] = 0;
			}
			// Deal, Contacts, Companies format:
			if (preg_match('/_C_(\d+)$/', $gridId, $matches))
			{
				$parameters['CATEGORY_ID'] = (int)$matches[1];
			}
			// Smart processes format:
			if (preg_match('/^crm-type-item-list-(\d+)-(\d+)$/', $gridId, $matches))
			{
				$parameters['CATEGORY_ID'] = (int)$matches[2];
			}
		}

		return $parameters;
	}

	/**
	 * Returns ORM-compatible filter value for specified user
	 */
	public function getFilterValue(int $entityTypeId, Filter $filter, ?int $userId = null): array
	{
		$settings = $filter->getEntityDataProvider()?->getSettings();
		if (!($settings instanceof EntitySettings))
		{
			return $filter->getValue();
		}

		$preset = $this->getPresetBySettings($settings, $userId) ;
		if (!$preset)
		{
			return $filter->getValue();
		}

		$preset->setDefaultValues($filter->getDefaultFieldIDs());

		$options = new UiFilterOptions($filter->getID(), $preset->getDefaultPresets());

		$values = $filter->getValue(
			$options->getFilter() + $options->getFilterLogic($filter->getFieldArrays())
		);

		$values = UserBasedField::breakDepartmentsToUsers($values, $filter->getFields());
		\Bitrix\Crm\Filter\FieldsTransform\UserBasedField::applyTransformWrapper($values);
		\Bitrix\Crm\Filter\FieldsTransform\DateTimeField::applyTimezoneOffset($entityTypeId, $values);

		if (\CCrmOwnerType::IsDefined($entityTypeId) && $filter->getEntityDataProvider() instanceof EntityDataProvider)
		{
			$extras = [];

			\CCrmEntityHelper::applyFilterDataProviderSubQueryFilter(
				$values,
				$filter->getEntityDataProvider(),
				$entityTypeId,
				$extras
			);
		}

		return $values;
	}

	private function getPresetBySettings(EntitySettings $settings, ?int $userId = null): ?Crm\Filter\Preset\Base
	{
		$preset = $this->getPreset($settings->getEntityTypeID());
		if (!$preset)
		{
			return null;
		}

		if ($userId !== null)
		{
			$preset->setUserId($userId);
			$preset->setUserName(Container::getInstance()->getUserBroker()->getName($userId));
		}

		if ($settings instanceof ISettingsSupportsCategory)
		{
			$preset->setCategoryId($settings->getCategoryId());
		}

		if (\CCrmOwnerType::isUseFactoryBasedApproach($settings->getEntityTypeID()))
		{
			$factory = Container::getInstance()->getFactory($settings->getEntityTypeID());
			if ($factory)
			{
				$preset->setStagesEnabled($factory->isStagesEnabled());
			}
		}

		return $preset;
	}

	private function getPreset(int $entityTypeId): ?Crm\Filter\Preset\Base
	{
		if ($entityTypeId === \CCrmOwnerType::Lead)
		{
			return new Crm\Filter\Preset\Lead();
		}
		elseif ($entityTypeId === \CCrmOwnerType::Deal)
		{
			return new Crm\Filter\Preset\Deal();
		}
		elseif ($entityTypeId === \CCrmOwnerType::Contact)
		{
			return new Crm\Filter\Preset\Contact();
		}
		elseif ($entityTypeId === \CCrmOwnerType::Company)
		{
			return new Crm\Filter\Preset\Company();
		}
		elseif ($entityTypeId === \CCrmOwnerType::Activity)
		{
			return new Crm\Filter\Preset\Activity();
		}
		elseif ($entityTypeId === \CCrmOwnerType::Quote)
		{
			return new Crm\Filter\Preset\Quote();
		}
		elseif ($entityTypeId === \CCrmOwnerType::SmartInvoice)
		{
			return new Crm\Filter\Preset\SmartInvoice();
		}
		elseif (\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return new Crm\Filter\Preset\Dynamic();
		}
		else
		{
			return null;
		}
	}
}
