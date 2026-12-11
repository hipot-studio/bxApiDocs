<?php

namespace Bitrix\Crm\Model\Dynamic;

use Bitrix\Crm\CompanyTable;
use Bitrix\Crm\ContactTable;
use Bitrix\Crm\FieldContext\Repository;
use Bitrix\Crm\Item;
use Bitrix\Crm\Item\Contact;
use Bitrix\Crm\Item\SmartB2eDocument;
use Bitrix\Crm\Item\SmartDocument;
use Bitrix\Crm\Item\SmartInvoice;
use Bitrix\Crm\Model\AssignedTable;
use Bitrix\Crm\Model\Field\DefaultValue\CloseDateConfigurator;
use Bitrix\Crm\ProductRowTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Main;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\Fields\DecimalField;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\UserField\Internal\UserFieldHelper;

abstract class PrototypeItem extends Main\UserField\Internal\PrototypeItemDataManager
{
	public const DEFAULT_SORT = 1000;

	protected static $isCheckUserFields = true;

	/**
	 * Returns entity map definition.
	 *
	 * @return ORM\Fields\Field[]
	 */
	public static function getMap(): array
	{
		Container::getInstance()->getLocalization()->loadMessages();

		$fieldRepository = Main\DI\ServiceLocator::getInstance()->get('crm.model.fieldRepository');

		$currencyIdField = $fieldRepository->getCurrencyId();
		$accountCurrencyIdField = $fieldRepository->getAccountCurrencyId();

		return [
			$fieldRepository->getId(),

			(new StringField('XML_ID'))
				->configureTitle(Loc::getMessage('CRM_TYPE_ITEM_FIELD_XML_ID'))
				->configureDefaultValue('')
			,

			$fieldRepository->getTitle(),

			$fieldRepository->getCreatedBy(),

			$fieldRepository->getUpdatedBy()
				->configureRequired(false)
			,

			$fieldRepository->getMovedBy(),

			$fieldRepository->getCreatedTime(),

			$fieldRepository->getUpdatedTime()
				->configureRequired(false)
			,

			$fieldRepository->getMovedTime(),

			$fieldRepository->getCategoryId()
				// when getMap is called, we yet to know entityTypeId. postpone it to later moment
				->configureDefaultValue([static::class, 'getDefaultCategoryId'])
			,

			$fieldRepository->getOpened()
				->configureDefaultValue(false)
			,

			$fieldRepository->getStageId()
				// when getMap is called, we yet to know entityTypeId. postpone it to later moment
				->configureDefaultValue([static::class, 'getDefaultStageId'])
			,

			(new StringField('PREVIOUS_STAGE_ID'))
				->configureTitle(Loc::getMessage('CRM_TYPE_ITEM_FIELD_PREVIOUS_STAGE_ID'))
				->configureDefaultValue('')
			,

			$fieldRepository->getBeginDate(),

			$fieldRepository->getCloseDate()
				// when getMap is called, we yet to know entityTypeId. postpone it to later moment
				->configureDefaultValue([static::class, 'getDefaultCloseDate'])
			,

			$fieldRepository->getCompanyId()
				->configureDefaultValue(0)
			,

			(new Reference('COMPANY', CompanyTable::class, Join::on('this.COMPANY_ID', 'ref.ID'))),

			$fieldRepository->getContactId()
				->configureDefaultValue(0)
			,

			(new Reference('CONTACT', ContactTable::class, Join::on('this.CONTACT_ID', 'ref.ID'))),

			// common fields are float because of backward compatibility
			// these fields are decimal to define appropriate column type on DDL generation
			$fieldRepository->withMoneyFieldNumberFormatFetchModifier(
				(new DecimalField('OPPORTUNITY'))
					->configurePrecision(26)
					->configureScale(8)
					->configureDefaultValue($fieldRepository->getOpportunity()->getDefaultValue())
					->configureTitle($fieldRepository->getOpportunity()->getTitle()),
				$currencyIdField
			),

			$fieldRepository->getIsManualOpportunity()
				->configureRequired(false)
			,

			$fieldRepository->withMoneyFieldNumberFormatFetchModifier(
				(new DecimalField('TAX_VALUE'))
					->configurePrecision(26)
					->configureScale(8)
					->configureDefaultValue($fieldRepository->getTaxValue()->getDefaultValue())
					->configureTitle($fieldRepository->getTaxValue()->getTitle()),
				$currencyIdField
			),

			$currencyIdField,

			$fieldRepository->withMoneyFieldNumberFormatFetchModifier(
				(new DecimalField('OPPORTUNITY_ACCOUNT'))
					->configurePrecision(26)
					->configureScale(8)
					->configureDefaultValue($fieldRepository->getOpportunityAccount()->getDefaultValue())
					->configureTitle($fieldRepository->getOpportunityAccount()->getTitle()),
				$accountCurrencyIdField
			),

			$fieldRepository->withMoneyFieldNumberFormatFetchModifier(
				(new DecimalField('TAX_VALUE_ACCOUNT'))
					->configurePrecision(26)
					->configureScale(8)
					->configureDefaultValue($fieldRepository->getTaxValueAccount()->getDefaultValue())
					->configureTitle($fieldRepository->getTaxValueAccount()->getTitle()),
				$accountCurrencyIdField
			),

			$accountCurrencyIdField,

			$fieldRepository->getMyCompanyId(),

			(new Reference('MYCOMPANY', CompanyTable::class, Join::on('this.MYCOMPANY_ID', 'ref.ID'))),

			$fieldRepository->getSourceId(),

			$fieldRepository->getSourceDescription()
				->configureDefaultValue('')
			,

			$fieldRepository->getWebformId()
				->configureDefaultValue(0)
			,

			// $fieldRepository->getLastActivityBy(),
			//
			// $fieldRepository->getLastActivityTime(),
		];
	}

	public static function buildCreateTable(): Main\DB\Ddl\Builder\CreateTableBuilder
	{
		$entity = static::getEntity();
		$tableName = $entity->getDBTableName();
		if (preg_match('/^[a-zA-Z0-9_]+$/D', $tableName) !== 1)
		{
			throw new Main\ArgumentException('Invalid table name', 'tableName');
		}

		$connection = $entity->getConnection();
		$builder = new Main\DB\Ddl\Builder\CreateTableBuilder(
			$tableName,
			static fn(): bool => $connection->isTableExists($tableName),
		);
		$builder->addId();
		$columns = $builder->addColumn();
		$columns->varchar('XML_ID', 255)->notNull();
		$columns->varchar('TITLE', 255)->notNull();
		$columns->int('CREATED_BY')->notNull();
		$columns->int('UPDATED_BY')->notNull();
		$columns->int('MOVED_BY')->notNull();
		$columns->datetime('CREATED_TIME')->notNull();
		$columns->datetime('UPDATED_TIME')->notNull();
		$columns->datetime('MOVED_TIME')->notNull();
		$columns->int('CATEGORY_ID')->notNull();
		$columns->char('OPENED', 1)->notNull();
		$columns->varchar('STAGE_ID', 255)->notNull();
		$columns->varchar('PREVIOUS_STAGE_ID', 255)->notNull();
		$columns->date('BEGINDATE')->notNull();
		$columns->date('CLOSEDATE')->notNull();
		$columns->int('COMPANY_ID')->notNull();
		$columns->int('CONTACT_ID')->notNull();
		$columns->decimal('OPPORTUNITY',  26, 8)->notNull();
		$columns->char('IS_MANUAL_OPPORTUNITY', 1)->notNull();
		$columns->decimal('TAX_VALUE',  26, 8)->notNull();
		$columns->varchar('CURRENCY_ID', 255)->notNull();
		$columns->decimal('OPPORTUNITY_ACCOUNT',  26, 8)->notNull();
		$columns->decimal('TAX_VALUE_ACCOUNT',  26, 8)->notNull();
		$columns->varchar('ACCOUNT_CURRENCY_ID', 255)->notNull();
		$columns->int('MYCOMPANY_ID')->notNull();
		$columns->varchar('SOURCE_ID', 255)->notNull();
		$columns->text('SOURCE_DESCRIPTION')->notNull();
		$columns->int('WEBFORM_ID')->notNull();

		$factory = static::getFactory();
		$entityTypeId = $factory->getEntityTypeId();
		if ($factory->isMultipleAssignedEnabled())
		{
			$columns->varchar('ASSIGNED_BY_ID', 255)->notNull();
		}
		else
		{
			$columns->text('ASSIGNED_BY_ID')->notNull();
		}

		if ($entityTypeId === \CCrmOwnerType::SmartInvoice)
		{
			if ($entity->hasField('COMMENTS'))
			{
				$columns->text('COMMENTS')->notNull();
			}
			if ($entity->hasField('ACCOUNT_NUMBER'))
			{
				$columns->varchar('ACCOUNT_NUMBER', 255)->notNull();
			}
			if ($entity->hasField('LOCATION_ID'))
			{
				$columns->varchar('LOCATION_ID', 255)->notNull();
			}
		}
		$columns->char('IS_RECURRING', 1)->notNull();
		if (
			($entityTypeId === \CCrmOwnerType::SmartDocument
				|| $entityTypeId === \CCrmOwnerType::SmartB2eDocument)
			&& $entity->hasField('NUMBER')
		)
		{
			$columns->varchar('NUMBER', 255)->notNull();
		}
		$columns->int('LAST_ACTIVITY_BY')->notNull();
		$columns->datetime('LAST_ACTIVITY_TIME')->notNull();
		// SQL DEFAULT is a deliberate exception here: the schema of a new table must match the schema after ALTER.
		$columns->char('HAS_PHONE', 1)->notNull()->default('N');
		$columns->char('HAS_EMAIL', 1)->notNull()->default('N');
		$columns->char('HAS_IMOL', 1)->notNull()->default('N');
		$columns->varchar('LAST_NAME', 50);
		$columns->varchar('NAME', 50);
		$columns->varchar('SECOND_NAME', 50);
		$columns->varchar('HONORIFIC', 128);
		$columns->date('BIRTHDATE');
		$columns->int('PHOTO');
		$columns->int('BIRTHDAY_SORT')->notNull()->default('1024');

		return $builder;
	}

	public static function getFactory(): ?\Bitrix\Crm\Service\Factory
	{
		return Container::getInstance()->getFactory(static::getEntityTypeId());
	}

	protected static function getEntityTypeId(): int
	{
		return (int)static::getType()['ENTITY_TYPE_ID'];
	}

	public static function getList(array $parameters = []): ORM\Query\Result
	{
		return parent::getList(static::prepareGetListParameters($parameters));
	}

	public static function getCount($filter = [], array $cache = []): int
	{
		$parameters = [
			'select' => [new ExpressionField('CNT', 'COUNT(1)')],
			'filter' => $filter,
		];
		/** @var array $result */
		$result = static::getList($parameters)->fetch();

		return (int)$result['CNT'];
	}

	public static function prepareGetListParameters(array $parameters = []): array
	{
		if (empty($parameters['filter']) || !is_array($parameters['filter']))
		{
			return $parameters;
		}

		$parameters['filter'] = static::unsetSearchContentPairs(
			$parameters['filter'],
			!static::isSimilarKeyPresentInArray($parameters['filter'], 'FULL_TEXT.SEARCH_CONTENT')
		);

		if (static::isSimilarKeyPresentInArray($parameters['filter'], 'FULL_TEXT.'))
		{
			$parameters['runtime'] = $parameters['runtime'] ?? [];
			$parameters['runtime'][] = static::getFullTextReferenceField();
		}

		$runtime = [];
		if (static::castFilterFieldAsDecimal($parameters['filter'], $runtime, 'COMPANY.REVENUE'))
		{
			$parameters['runtime'] = $parameters['runtime'] ?? [];
			array_push($parameters['runtime'], ...array_values($runtime));
		}

		$parameters['filter'] = PrototypeItemFilter::replaceParameters($parameters['filter'], static::getEntityTypeId());

		return $parameters;
	}

	protected static function unsetSearchContentPairs(array $filter, bool $isReplaceWithFullyQualifiedReference): array
	{
		foreach ($filter as $index => $value)
		{
			$isSearchContent = (mb_strpos($index, 'SEARCH_CONTENT') !== false);
			$isFullyQualified = (mb_strpos($index, 'FULL_TEXT.SEARCH_CONTENT') !== false);
			if ($isSearchContent && !$isFullyQualified)
			{
				unset($filter[$index]);

				if ($isReplaceWithFullyQualifiedReference)
				{
					/** @var string $replacedIndex */
					$replacedIndex = str_replace('SEARCH_CONTENT', 'FULL_TEXT.SEARCH_CONTENT', $index);
					if (mb_strpos($replacedIndex, 'FULL_TEXT.SEARCH_CONTENT') === 0)
					{
						$replacedIndex = '*' . $replacedIndex;
					}
					$filter[$replacedIndex] = $value;
				}
			}

			if (is_array($value))
			{
				if (isset($replacedIndex) && isset($filter[$replacedIndex]))
				{
					$filter[$replacedIndex] = static::unsetSearchContentPairs($value, $isReplaceWithFullyQualifiedReference);
				}
				elseif (isset($filter[$index]))
				{
					$filter[$index] = static::unsetSearchContentPairs($value, $isReplaceWithFullyQualifiedReference);
				}
			}

			// isset($replacedIndex) should return true only for a variable that was set on a current iteration
			unset($replacedIndex);
		}

		return $filter;
	}

	protected static function isSimilarKeyPresentInArray(array $filter, string $keyToFind): bool
	{
		foreach ($filter as $key => $value)
		{
			if (mb_strpos($key, $keyToFind) !== false)
			{
				return true;
			}

			if (is_array($value))
			{
				$isFoundInSubFilter = static::isSimilarKeyPresentInArray($value, $keyToFind);
				if ($isFoundInSubFilter)
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @return string|PrototypeItemIndex
	 * @throws Main\ObjectNotFoundException
	 */
	public static function getFullTextDataClass(): string
	{
		$typeData = static::getType();

		return \Bitrix\Main\DI\ServiceLocator::getInstance()->get('crm.type.factory')->getItemIndexDataClass($typeData);
	}

	public static function getFullTextReferenceField(): Reference
	{
		return new Reference(
			'FULL_TEXT',
			static::getFullTextDataClass()::getEntity(),
			[
				'=this.ID' => 'ref.ITEM_ID',
			],
			[
				'join_type' => Join::TYPE_INNER,
			]
		);
	}

	protected static function castFilterFieldAsDecimal(array &$filter, array &$runtime, string $keyToFind): bool
	{
		$hasChanges = false;
		foreach ($filter as $key => $value)
		{
			if (is_numeric($key) && is_array($value))
			{
				if (static::castFilterFieldAsDecimal($value, $runtime, $keyToFind))
				{
					$filter[$key] = $value;
					$hasChanges = true;
				}
			}
			elseif (str_contains($key, $keyToFind))
			{
				$fieldInfo = \CSqlUtil::GetFilterOperation($key);
				if (in_array($fieldInfo['OPERATION'] ?? '', ['<', '<=', '>', '>=', 'IN', '='], true))
				{
					$fieldId = $fieldInfo['FIELD'] ?? '';
					$fieldIdStart = mb_strpos($key, $fieldId);
					$operation = '';
					if ($fieldIdStart > 0)
					{
						$operation = mb_substr($key, 0, $fieldIdStart);
					}

					$runtimeFieldId = str_replace('.', '__', $fieldId); // '__' to get rid of collisions
					if (!isset($runtime[$runtimeFieldId]))
					{
						$runtime[$runtimeFieldId] = static::getCastAsDecimalField($fieldId, $runtimeFieldId);
					}
					unset($filter[$key]);
					$filter[$operation . $runtimeFieldId] = $value;
					$hasChanges = true;
				}
			}
		}

		return $hasChanges;
	}

	protected static function getCastAsDecimalField(string $key, string $runtimeKey): ExpressionField
	{
		return new ExpressionField(
			$runtimeKey,
			"CAST(%s AS DECIMAL(18,2))",
			[$key],
			['data_type' => 'float'],
		);
	}

	public static function getFieldsContextDataClass(): string
	{
		$typeData = static::getType();

		return \Bitrix\Main\DI\ServiceLocator::getInstance()
			->get('crm.type.factory')
			->getItemFieldsContextDataClass($typeData)
		;
	}

	public static function onAfterUpdate(Event $event): ORM\EventResult
	{
		$result = parent::onAfterUpdate($event);
		if ($result->getErrors())
		{
			return $result;
		}

		/** @var ORM\Objectify\EntityObject|null $item */
		$item = $event->getParameter('object');
		if (!$item)
		{
			return $result;
		}

		ProductRowTable::handleOwnerUpdate($item, $result);

		return $result;
	}

	public static function onAfterDelete(ORM\Event $event): ORM\EventResult
	{
		$result = parent::onAfterDelete($event);

		if (!$result->getErrors())
		{
			$id = static::getTemporaryStorage()->getIdByPrimary($event->getParameter('primary'));

			static::getFullTextDataClass()::delete($id);

			if (Repository::hasFieldsContextTables())
			{
				static::getFieldsContextDataClass()::deleteByItemId($id);
			}
		}

		return $result;
	}

	public static function getDefaultCategoryId(): ?int
	{
		$fieldRepository = Main\DI\ServiceLocator::getInstance()->get('crm.model.fieldRepository');

		$resolver = $fieldRepository->getDefaultCategoryIdResolver(static::getEntityTypeId());

		return $resolver();
	}

	public static function getDefaultCloseDate(): Main\Type\Date
	{
		return
			ServiceLocator::getInstance()
				->get(CloseDateConfigurator::class)
				?->getDefaultValue(static::getEntityTypeId())
		;
	}

	public static function getDefaultStageId(): ?string
	{
		$fieldRepository = ServiceLocator::getInstance()->get('crm.model.fieldRepository');

		$resolver = $fieldRepository->getDefaultStageIdResolver(static::getEntityTypeId());

		return $resolver();
	}

	protected static function convertValuesBeforeSave(array $data, array $userFields): array
	{
		$data = parent::convertValuesBeforeSave($data, $userFields);

		if (isset($data['ASSIGNED_BY_ID']))
		{
			$data['ASSIGNED_BY_ID'] = static::normalizeAssignedById(
				$data['ASSIGNED_BY_ID'],
				static::getFactory()->isMultipleAssignedEnabled()
			);
		}

		return $data;
	}

	protected static function saveMultipleValues($id, array $data, array $options = []): ORM\EventResult
	{
		if (isset($data['ASSIGNED_BY_ID']))
		{
			$id = (int)static::getTemporaryStorage()->getIdByPrimary($id);
			$isMultipleAssignedEnabled = static::getFactory()->isMultipleAssignedEnabled();
			$data['ASSIGNED_BY_ID'] = static::normalizeAssignedById(
				$data['ASSIGNED_BY_ID'],
				$isMultipleAssignedEnabled
			);
			if(!$isMultipleAssignedEnabled)
			{
				$data['ASSIGNED_BY_ID'] = [$data['ASSIGNED_BY_ID']];
			}

			$entityTypeId = (int)static::getType()['ENTITY_TYPE_ID'];
			AssignedTable::deleteByItem($entityTypeId, $id);
			foreach($data['ASSIGNED_BY_ID'] as $assignedId)
			{
				AssignedTable::add([
					'ENTITY_TYPE_ID' => $entityTypeId,
					'ENTITY_ID' => $id,
					'ASSIGNED_BY' => $assignedId,
				]);
			}
		}

		return parent::saveMultipleValues($id, $data, $options);
	}

	protected static function normalizeAssignedById($value, bool $isMultipleAssignedEnabled)
	{
		$isArray = is_array($value);
		if($isMultipleAssignedEnabled && !$isArray)
		{
			$value = [$value];
		}
		elseif(!$isMultipleAssignedEnabled && $isArray)
		{
			$value = (int) reset($value);
		}

		return $value;
	}

	public static function unserializeAssignedById($value): array
	{
		$isJson = (mb_strpos($value, '[') === 0);
		if(!$isJson)
		{
			return [$value];
		}

		return Main\Web\Json::decode($value);
	}

	public static function getOwnFieldNames(): array
	{
		$names = parent::getOwnFieldNames();

		$names[Item::FIELD_NAME_ASSIGNED] = Item::FIELD_NAME_ASSIGNED;
		$names[Item::FIELD_NAME_LAST_ACTIVITY_TIME] = Item::FIELD_NAME_LAST_ACTIVITY_TIME;
		$names[Item::FIELD_NAME_LAST_ACTIVITY_BY] = Item::FIELD_NAME_LAST_ACTIVITY_BY;
		$names[Item::FIELD_NAME_COMMENTS] = Item::FIELD_NAME_COMMENTS;
		$names[Item::FIELD_NAME_LOCATION_ID] = Item::FIELD_NAME_LOCATION_ID;
		$names[Item::FIELD_NAME_IS_RECURRING] = Item::FIELD_NAME_IS_RECURRING;
		$names[Item::FIELD_NAME_HAS_PHONE] = Item::FIELD_NAME_HAS_PHONE;
		$names[Item::FIELD_NAME_HAS_EMAIL] = Item::FIELD_NAME_HAS_EMAIL;
		$names[Item::FIELD_NAME_HAS_IMOL] = Item::FIELD_NAME_HAS_IMOL;
		$names[Item::FIELD_NAME_LAST_NAME] = Item::FIELD_NAME_LAST_NAME;
		$names[Item::FIELD_NAME_NAME] = Item::FIELD_NAME_NAME;
		$names[Item::FIELD_NAME_SECOND_NAME] = Item::FIELD_NAME_SECOND_NAME;
		$names[Item::FIELD_NAME_HONORIFIC] = Item::FIELD_NAME_HONORIFIC;
		$names[Item::FIELD_NAME_BIRTHDATE] = Item::FIELD_NAME_BIRTHDATE;
		$names[Contact::FIELD_NAME_PHOTO] = Contact::FIELD_NAME_PHOTO;
		$names[Item::FIELD_NAME_BIRTHDAY_SORT] = Item::FIELD_NAME_BIRTHDAY_SORT;
		$names[SmartInvoice::FIELD_NAME_ACCOUNT_NUMBER] = SmartInvoice::FIELD_NAME_ACCOUNT_NUMBER;
		$names[SmartDocument::FIELD_NAME_NUMBER] = SmartDocument::FIELD_NAME_NUMBER;
		$names[SmartB2eDocument::FIELD_NAME_NUMBER] = SmartB2eDocument::FIELD_NAME_NUMBER;

		return $names;
	}

	public static function onBeforeAdd(Event $event): ORM\EventResult
	{
		$result = parent::onBeforeAdd($event);

		/** @var Item $item */
		$item = $event->getParameter('object');
		$factory = static::getFactory();
		if ($factory && empty($item->getStageId()))
		{
			$categoryId = $item->getCategoryId();
			if (!$categoryId)
			{
				$categoryId = $factory->createDefaultCategoryIfNotExist()->getId();
			}
			$stage = $factory->getStages($categoryId)->getAll()[0];
			$result->modifyFields(array_merge($result->getModified(), [
				'STAGE_ID' => $stage->getStatusId(),
			]));
		}

		return $result;
	}

	public static function disableUserFieldsCheck(): void
	{
		static::$isCheckUserFields = false;
	}

	/**
	 * @inheritDoc
	 */
	protected static function modifyValuesBeforeSave($id, array $data, array $options = []): ORM\EventResult
	{
		$userFieldManager = UserFieldHelper::getInstance()->getManager();
		$isUpdate = (isset($options['isUpdate']) && $options['isUpdate'] === true);

		$result = new Main\ORM\EventResult();
		if (!$userFieldManager)
		{
			static::$isCheckUserFields = true;
			return $result;
		}

		if($isUpdate)
		{
			$oldData = static::getByPrimary($id)->fetch();
			if ($oldData === false)
			{
				$result->addError(new Main\ORM\EntityError('Item was not found'));
				static::$isCheckUserFields = true;

				return $result;
			}
			static::getTemporaryStorage()->saveData($id, $oldData);
			if (
				static::$isCheckUserFields
				&& !$userFieldManager->checkFieldsWithOldData(
					static::getItemUserFieldEntityId(),
					$oldData,
					$data
				)
			)
			{
				$result->addError(static::getErrorFromException());
			}

			$fields = $userFieldManager->getUserFieldsWithReadyData(
				static::getItemUserFieldEntityId(),
				$oldData,
				LANGUAGE_ID,
				false,
				'ID'
			);
		}
		else
		{
			$fields = $userFieldManager->getUserFields(static::getItemUserFieldEntityId());

			if(
				static::$isCheckUserFields
				&& !$userFieldManager->checkFields(
					static::getItemUserFieldEntityId(),
					null,
					$data,
					false,
					false
				)
			)
			{
				$result->addError(static::getErrorFromException());
			}
		}

		if(!$result->getErrors())
		{
			$data = static::convertValuesBeforeSave($data, $fields);
			$result->modifyFields($data);
		}

		static::$isCheckUserFields = true;

		return $result;
	}
}
