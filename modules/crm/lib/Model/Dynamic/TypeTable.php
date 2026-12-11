<?php

namespace Bitrix\Crm\Model\Dynamic;

use Bitrix\Crm\Agent\DynamicPersonIndexRebuild;
use Bitrix\Crm\Agent\Duplicate\Search\SearchTypeCleanerAgent;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionAdditionalTypeTable;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\Automation\Trigger\Entity\TriggerTable;
use Bitrix\Crm\Binding\EntityContactTable;
use Bitrix\Crm\Category\PermissionEntityTypeHelper;
use Bitrix\Crm\Conversion\Entity\EntityConversionMapTable;
use Bitrix\Crm\EventRelationsTable;
use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\Field;
use Bitrix\Crm\FieldMultiTable;
use Bitrix\Crm\Integration;
use Bitrix\Crm\Integration\IntranetManager;
use Bitrix\Crm\MessageSender\CustomTemplate\CrmZone;
use Bitrix\Crm\Model\AssignedTable;
use Bitrix\Crm\Model\FieldContentTypeTable;
use Bitrix\Crm\Model\ItemCategoryTable;
use Bitrix\Crm\Model\LastCommunicationTable;
use Bitrix\Crm\Multifield\OwnerEntityIdConverter;
use Bitrix\Crm\MultiValueStoreService;
use Bitrix\Crm\Observer\Entity\ObserverTable;
use Bitrix\Crm\ProductRowTable;
use Bitrix\Crm\Recycling\DynamicController;
use Bitrix\Crm\Relation\EntityRelationTable;
use Bitrix\Crm\Security\AccessAttribute\DynamicBasedAttrTableLifecycle;
use Bitrix\Crm\Security\Role\Utils\RolePermissionLogContext;
use Bitrix\Crm\SequenceService;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory\Dynamic;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Crm\Service\PersonPhotoTransactionLevel;
use Bitrix\Crm\Service\Timeline\Monitor;
use Bitrix\Crm\StatusTable;
use Bitrix\Crm\Timeline\TimelineEntry;
use Bitrix\Crm\V2\Internal\Integration\Rest\V3\SchemaCacheInvalidator;
use Bitrix\Crm\V2\Internal\Service\Ai\FieldFillPolicyService;
use Bitrix\Crm\V2\Internal\Service\Binding;
use Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldSettingsPurger;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentNullException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\EventResult;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\RegExpValidator;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Result as QueryResult;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\Main\SystemException;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserField;

//use Bitrix\Main\UserField\Internal\Type;

/**
 * Class TypeTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Type_Query query()
 * @method static EO_Type_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Type_Result getById($id)
 * @method static EO_Type_Result getList(array $parameters = [])
 * @method static EO_Type_Entity getEntity()
 * @method static \Bitrix\Crm\Model\Dynamic\Type createObject($setDefaultValues = true)
 * @method static \Bitrix\Crm\Model\Dynamic\EO_Type_Collection createCollection()
 * @method static \Bitrix\Crm\Model\Dynamic\Type wakeUpObject($row)
 * @method static \Bitrix\Crm\Model\Dynamic\EO_Type_Collection wakeUpCollection($rows)
 */
class TypeTable extends UserField\Internal\TypeDataManager
{
	protected const MAX_TRIES_GENERATE_NAME = 5;
	protected const NAME_RANDOM_STRING_LENGTH = 10;

	private static bool $skipEvents = false;
	private static array $photoDeleteScopes = [];

	public static function getTableName(): string
	{
		return 'b_crm_dynamic_type';
	}

	public static function getMap(): array
	{
//		todo return back after main module release
//		$fieldsMap = parent::getMap();

		$fieldsMap = [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new StringField('NAME'))
				->configureRequired()
				->configureUnique()
				->configureSize(100)
				->configureFormat('/^[A-Z][A-Za-z0-9]*$/')
				->addValidator(new RegExpValidator(
					'/(?<!Table)$/i'
				)),
			(new StringField('TABLE_NAME'))
				->configureRequired()
				->configureUnique()
				->configureSize(64)
				->configureFormat('/^[a-z0-9_]+$/')
				->addValidator([get_called_class(), 'validateTableExisting']),
		];

		Container::getInstance()->getLocalization()->loadMessages();

		$fieldsMap[] = (new ORM\Fields\StringField('TITLE'))
			->configureTitle(Loc::getMessage('CRM_COMMON_TITLE'))
			->configureRequired();
		$fieldsMap[] = (new ORM\Fields\StringField('CODE'))
			->configureTitle(Loc::getMessage('CRM_COMMON_CODE'))
			->configureSize(255);
		//$fieldsMap[] = (new ORM\Fields\StringField('IMAGE'));
		$fieldsMap[] = (new ORM\Fields\IntegerField('CREATED_BY'))
			->configureTitle(Loc::getMessage('CRM_TYPE_ITEM_FIELD_CREATED_BY'))
			->configureRequired()
			->configureDefaultValue(static function()
			{
				return Container::getInstance()->getContext()->getUserId();
			});
		$fieldsMap[] = (new ORM\Fields\IntegerField('ENTITY_TYPE_ID'))
			->configureTitle(Loc::getMessage('CRM_TYPE_ENTITY_TYPE_ID_TITLE_MSGVER_1'))
			->configureRequired()
			->configureUnique()
			->addValidator([static::class, 'validateEntityTypeId'])
			->configureDefaultValue(static function()
			{
				$nextId = static::getNextAvailableEntityTypeId();
				if(!$nextId)
				{
					throw new InvalidOperationException(Loc::getMessage('CRM_TYPE_ENTITY_TYPE_ID_LIMIT_ERROR_MSGVER_1'));
				}

				return $nextId;
			});
		$fieldsMap[] = (new ORM\Fields\IntegerField('CUSTOM_SECTION_ID'))
			->configureNullable()
			->configureTitle(Loc::getMessage('CRM_TYPE_CUSTOM_SECTION_ID_TITLE'));
		$fieldsMap[] = new Reference(
			'AUTOMATED_SOLUTION',
			AutomatedSolutionTable::class,
			['=this.CUSTOM_SECTION_ID' => 'ref.ID']
		);
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_CATEGORIES_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_CATEGORIES_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_STAGES_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_STAGES_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_BEGIN_CLOSE_DATES_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_BEGIN_CLOSE_DATES_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_CLIENT_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_CLIENT_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_USE_IN_USERFIELD_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_USE_IN_USERFIELD_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_LINK_WITH_PRODUCTS_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_LINK_WITH_PRODUCTS_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_CRM_TRACKING_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_CRM_TRACKING_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_MYCOMPANY_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_MYCOMPANY_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_DOCUMENTS_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_DOCUMENTS_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_SOURCE_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_SOURCE_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_OBSERVERS_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_OBSERVERS_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_RECURRING_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_RECURRING_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_RECYCLEBIN_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_RECYCLEBIN_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_AUTOMATION_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_AUTOMATION_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_BIZ_PROC_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_BIZ_PROC_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_SET_OPEN_PERMISSIONS'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('Y')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_SET_OPEN_PERMISSIONS_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_PAYMENTS_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_PAYMENTS_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_COUNTERS_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_COUNTERS_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_MULTIFIELDS_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_MULTIFIELDS_ENABLED_TITLE'));
		$fieldsMap[] = (new ORM\Fields\DatetimeField('CREATED_TIME'))
			->configureTitle(Loc::getMessage('CRM_COMMON_CREATED_TIME'))
			->configureRequired()
			->configureDefaultValue(static function () {
				return new DateTime();
			});
		$fieldsMap[] = (new ORM\Fields\DatetimeField('UPDATED_TIME'))
			->configureTitle(Loc::getMessage('CRM_COMMON_MODIFY_DATE'))
			->configureRequired()
			->configureDefaultValue(static function () {
				return new DateTime();
			});
		$fieldsMap[] = (new ORM\Fields\IntegerField('UPDATED_BY'))
			->configureTitle(Loc::getMessage('CRM_COMMON_UPDATED_BY'))
			->configureRequired()
			->configureDefaultValue(static function()
			{
				return Container::getInstance()->getContext()->getUserId();
			});
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_INITIALIZED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
		;
		$fieldsMap[] = (new ORM\Fields\IntegerField('DAYS_BEFORE_CLOSE'))
			->configureNullable()
			->configureDefaultValue(null)
			->addValidator([static::class, 'validateDaysBeforeClose'])
		;
		$fieldsMap[] = (new ORM\Fields\TextField('DESCRIPTION'))
			->configureNullable()
			->addValidator(new ORM\Fields\Validators\LengthValidator(null, 1000))
			// Emoji::encode() and Emoji::decode() turn NULL into '', and NULL means "no description" here
			->addSaveDataModifier(static fn(?string $value): ?string => $value === null ? null : Emoji::encode($value))
			->addFetchDataModifier(static fn(?string $value): ?string => $value === null ? null : Emoji::decode($value))
		;
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_START_CATALOG_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_START_CATALOG_ENABLED_TITLE'))
		;
		$fieldsMap[] = (new ORM\Fields\IntegerField('START_CATALOG_FORM_ID'))
			->configureNullable()
			->configureDefaultValue(null)
			->configureTitle(Loc::getMessage('CRM_TYPE_START_CATALOG_FORM_ID_TITLE'))
		;
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_CREATE_BY_FORM_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_CREATE_BY_FORM_ENABLED_TITLE'))
		;
		$fieldsMap[] = (new ORM\Fields\BooleanField('IS_PERSON_ENABLED'))
			->configureStorageValues('N', 'Y')
			->configureDefaultValue('N')
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_TYPE_IS_PERSON_ENABLED_TITLE'))
		;

		return $fieldsMap;
	}

	public static function generateName(string $title = null, int $try = 0): ?string
	{
		if($try > static::MAX_TRIES_GENERATE_NAME)
		{
			return null;
		}
		if(!empty($title))
		{
			$name = \CUtil::translit($title, Loc::getCurrentLang(), static::getParamsForNameTransliteration());
			if (!preg_match('/^[A-Z][A-Za-z0-9]*$/', $name))
			{
				$name = '';
			}
			if($try > 0 || empty($name))
			{
				$name .= Random::getStringByAlphabet(static::NAME_RANDOM_STRING_LENGTH + $try, Random::ALPHABET_ALPHALOWER);
			}
		}
		else
		{
			$name = Random::getStringByAlphabet(static::NAME_RANDOM_STRING_LENGTH + $try, Random::ALPHABET_ALPHALOWER);
		}

		$name = static::prepareName($name);

		$existingType = static::getList([
			'filter' => [
				'=NAME' => $name,
			],
		])->fetch();
		if($existingType)
		{
			$name = static::generateName($title, ($try + 1));
		}

		return $name;
	}

	public static function getNextAvailableEntityTypeId(): ?int
	{
		return SequenceService::getInstance()->nextDynamicTypeId();
	}

	public static function getByEntityTypeId(int $entityTypeId): QueryResult
	{
		return static::getList([
			'filter' => [
				'=ENTITY_TYPE_ID' => $entityTypeId,
				'=IS_INITIALIZED' => true,
			],
		]);
	}

	public static function isCreatingInProgress(int $entityTypeId): bool
	{
		return (bool)static::query()
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->where('IS_INITIALIZED', false)
			->where('CREATED_TIME', '>', (new DateTime())->add('-30sec'))
			->setSelect(['ID'])
			->setLimit(1)
			->fetch()
		;
	}

	private static function getBindingUsageRefusal(&$primary): ?ORM\Data\DeleteResult
	{
		if (static::$skipEvents)
		{
			return null;
		}

		static::normalizePrimary($primary);
		static::validatePrimary($primary);
		$entity = static::getEntity();
		$primaryAsString = ORM\Objectify\EntityObject::sysSerializePrimary($primary, $entity);
		$continueDeleting = false;
		try
		{
			try
			{
				$type = static::query()->setSelect(['ENTITY_TYPE_ID'])
					->where('ID', $primary['ID'])->setCacheTtl(0)->fetch()
				;
			}
			catch (SqlException)
			{
				return (new ORM\Data\DeleteResult())->addError(
					Binding\FailureFactory::create(Binding\ErrorCode::STORAGE_FAILED),
				);
			}
			if ($type)
			{
				$guard = (new Binding\TypeDeletionGuard())->check((int)$type['ENTITY_TYPE_ID']);
				if (!$guard->isSuccess())
				{
					return (new ORM\Data\DeleteResult())->addErrors($guard->getErrors());
				}
			}

			$continueDeleting = true;

			return null;
		}
		finally
		{
			if (!$continueDeleting)
			{
				unset(static::$currentDeletingObjects[$entity->getDataClass()][$primaryAsString]);
			}
		}
	}

	public static function onBeforeAdd(Event $event): ORM\EventResult
	{
		$fields = $event->getParameter('fields');
		$result = new ORM\EventResult();
		$modifiedFields = [];
		$object = $event->getParameter('object');
		$entityTypeId = $fields['ENTITY_TYPE_ID'] ?? 0;
		if ($entityTypeId <= 0 && $object instanceof Type)
		{
			$entityTypeId = $object->getEntityTypeId();
		}
		$personCapabilityError = static::getPersonCapabilityError(
			$fields,
			(int)$entityTypeId,
		);
		if ($personCapabilityError !== null)
		{
			$result->addError($personCapabilityError);

			return $result;
		}

		if(!empty($fields['NAME']))
		{
			$fields['NAME'] = static::prepareName($fields['NAME']);
			$modifiedFields = [
				'NAME' => $fields['NAME'],
				'TABLE_NAME' => static::getItemTableName((string)$fields['ENTITY_TYPE_ID']),
			];
		}
		$modifiedFields['IS_INITIALIZED'] = false;
		$result->modifyFields($modifiedFields);

		$isMultifieldsEnabled = $fields['IS_MULTIFIELDS_ENABLED'] ?? false;
		if (
			!empty($fields['ENTITY_TYPE_ID'])
			&& ($isMultifieldsEnabled === true || $isMultifieldsEnabled === 'Y')
			&& !MultifieldsSchema::getInstance()->isReady((int)$fields['ENTITY_TYPE_ID'])
		)
		{
			$result->addError(static::getEnablingMultifieldsSchemaNotReadyError());

			return $result;
		}

		if (!empty($fields['ENTITY_TYPE_ID']))
		{
			$existedType = static::query()
				->where('ENTITY_TYPE_ID', $fields['ENTITY_TYPE_ID'])
				->where('IS_INITIALIZED', false)
				->setSelect(['*'])
				->fetchObject();
			if ($existedType) // delete previous uncompleted version of this smart process
			{
				$elementsTableName = $existedType->getTableName();
				$connection = Application::getConnection();
				if ($connection->isTableExists($elementsTableName))
				{
					$connection->dropTable($elementsTableName);
				}
				static::$skipEvents = true;
				$existedType->delete();
				static::$skipEvents = false;
			}
		}

		return $result;
	}

	public static function onAfterAdd(Event $event): ORM\EventResult
	{
		$type = $event->getParameter('object');
		Container::getInstance()->getDynamicTypesMap()->invalidateTypesCollectionCache();
		Container::getInstance()->registerType($type->getEntityTypeId(), $type);
		$isMultifieldsEnabled = $event->getParameter('fields')['IS_MULTIFIELDS_ENABLED'] ?? false;
		self::syncMultifieldsFlag(
			(int)$type->getEntityTypeId(),
			$isMultifieldsEnabled === true || $isMultifieldsEnabled === 'Y',
		);
		$entity = static::compileEntity($type->getId());
		$dataClass = $entity->getDataClass();
		$connection = $entity->getConnection();
		$connection->runDdl($dataClass::buildCreateTable());
		$result = new ORM\EventResult();

		if (!$result->getErrors())
		{
			static::createIndexes($type->getId());
			static::createItemIndexTable($type->getId());
			static::createItemFieldsContextTable($type->getId());
			DynamicBasedAttrTableLifecycle::getInstance()
				->createTable(\CCrmOwnerType::ResolveName($type->getEntityTypeId()));

			$type->set('IS_INITIALIZED', true);
			static::$skipEvents = true;
			try
			{
				$initializationResult = static::update($type->getId(), ['IS_INITIALIZED' => true]);
			}
			finally
			{
				static::$skipEvents = false;
			}

			Container::getInstance()->getDynamicTypesMap()->invalidateTypesCollectionCache(); // clear cache again to avoid invalid cached TABLE_NAME field value

			$factory = Container::getInstance()->getFactory($type->getEntityTypeId());
			$factory?->createDefaultCategoryIfNotExist();

			static::clearBindingMenuCache();
			static::clearRestCache();
			if ($initializationResult->isSuccess() && $type->getIsPersonEnabled())
			{
				static::requirePersonIndexSuccess(DynamicPersonIndexRebuild::schedule($type->getEntityTypeId()));
			}
		}

		return $result;
	}

	public static function onAfterDelete(Event $event): ORM\EventResult
	{
		if (static::$skipEvents)
		{
			return new EventResult();
		}
		Container::getInstance()->getDynamicTypesMap()->invalidateTypesCollectionCache();

		$result = new ORM\EventResult();
		$primary = $event->getParameter('primary');
		$typeData = static::getTemporaryStorage()->getData($primary);
		if ($typeData === null)
		{
			return $result;
		}
		static::getTemporaryStorage()->saveData($primary, $typeData);
		$entityTypeId = (int)$typeData['ENTITY_TYPE_ID'];
		$personIndexResult = \CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId)
			? DynamicPersonIndexRebuild::onTypeDeleted($entityTypeId) : new Result();

		static::deleteItemIndexTable($typeData);
		static::deleteItemFieldsContextTable($typeData);

		DynamicBasedAttrTableLifecycle::getInstance()->dropTable(
			 \CCrmOwnerType::ResolveName($typeData['ENTITY_TYPE_ID'] ?? '')
		);

		Option::delete('crm', ['name' => '~last_activity_columns_alter_success_' . $entityTypeId]);
		Option::delete('crm', ['name' => '~is_recurring_column_alter_success_' . $entityTypeId]);
		Option::delete('crm', ['name' => '~multifields_columns_alter_success_' . $entityTypeId]);
		Option::delete('crm', ['name' => '~person_fields_columns_alter_success_' . $entityTypeId]);
		FieldContentTypeTable::deleteByEntityTypeId($entityTypeId);
		EventRelationsTable::deleteByEntityType(\CCrmOwnerType::ResolveName($entityTypeId));
		TimelineEntry::deleteByAssociatedEntityType($entityTypeId);
		ItemCategoryTable::deleteByEntityTypeId($entityTypeId);
		AssignedTable::deleteByEntityTypeId($entityTypeId);
		ObserverTable::deleteByEntityTypeId($entityTypeId);
		EntityConversionMapTable::deleteByEntityTypeId($entityTypeId);
		EntityRelationTable::deleteByEntityTypeId($entityTypeId);
		IntranetManager::deleteCustomPagesByEntityTypeId($entityTypeId);
		AutomatedSolutionAdditionalTypeTable::deleteByTypeId(
			(int)static::getTemporaryStorage()->getIdByPrimary($primary),
		);
		FieldFillPolicyService::getInstance()->clearByEntityTypeId($entityTypeId);
		CrmZone::cleanupTemplatesByEntityType($entityTypeId);
		if (EntityType::isValid($entityTypeId))
		{
			(new SystemFieldSettingsPurger())->purgeEntityType(EntityType::fromId($entityTypeId));
		}
		FieldMultiTable::deleteByEntityIds([
			OwnerEntityIdConverter::toEntityId($entityTypeId),
			OwnerEntityIdConverter::toEntityId(\CCrmOwnerType::getSuspendedDynamicTypeId($entityTypeId)),
		]);

		$scopeKey = static::class . ':' . (int)$typeData['ID'];
		if (isset(self::$photoDeleteScopes[$scopeKey]) && Application::getConnection()->getType() === 'mysql')
		{
			self::$photoDeleteScopes[$scopeKey]['pendingErase'] = true;
		}
		else
		{
			DynamicController::getInstance($entityTypeId)->eraseAll();
		}

		static::deleteEntityAutomation($entityTypeId);

		// get zombie type to get factory
		$type = static::wakeUpObject($typeData);
		// factory was put into cache in onBeforeDelete
		$factory = Container::getInstance()->getFactory($type->getEntityTypeId());
		if ($factory)
		{
			$categories = $factory->getCategories();
			foreach ($categories as $category)
			{
				$stagesEntityId = $factory->getStagesEntityId($category->getId());
				if ($stagesEntityId)
				{
					StatusTable::deleteByEntityId($stagesEntityId);
				}
				$category->delete();
			}

			RecurringTable::deleteByEntityTypeId($factory->getEntityTypeId());
		}

		Container::getInstance()->getRestEventManager()->deleteDynamicItemEventsByEntityTypeId($type->getEntityTypeId());
		Integration\Rest\AppPlacementManager::deleteAllHandlersForType($type->getEntityTypeId());
		static::clearBindingMenuCache();
		static::clearRestCache();
		Monitor::getInstance()->onEntityTypeDelete($type->getEntityTypeId());
		Container::getInstance()->getPullEventsQueue()->onEntityTypeDelete($type->getEntityTypeId());

		$parentResult = parent::onAfterDelete($event);
		foreach($parentResult->getErrors() as $error)
		{
			$result->addError($error);
		}

		$searchCleanupResult = SearchTypeCleanerAgent::processTypeDeletion($entityTypeId);
		foreach ($searchCleanupResult->getErrors() as $error)
		{
			$result->addError(new ORM\EntityError($error->getMessage(), $error->getCode()));
		}

		// @todo purge user fields settings!
		static::requirePersonIndexSuccess($personIndexResult);

		return $result;
	}

	public static function deleteEntityAutomation(int $entityTypeId): void
	{
		if (!Loader::includeModule('bizproc'))
		{
			return;
		}

		$documentType = \CCrmBizProcHelper::ResolveDocumentType($entityTypeId);

		$iterator = \Bitrix\Bizproc\WorkflowTemplateTable::getList([
			'filter' => [
				'=MODULE_ID' => $documentType[0],
				'=ENTITY' => $documentType[1],
				'=DOCUMENT_TYPE' => $documentType[2],
			],
			'select' => ['ID']
		]);

		if ($iterator)
		{
			while ($template = $iterator->fetch())
			{
				\CBPDocument::DeleteWorkflowTemplate($template['ID'], $documentType, $errors);
			}
		}

		TriggerTable::deleteByEntityTypeId($entityTypeId);
	}

	public static function createItemIndexTable($type): Result
	{
		$result = new Result();
		$entity = static::compileItemIndexEntity($type);
		$entity->createDbTable();
		global $DB;
		if (!$DB->TableExists($entity->getDBTableName()))
		{
			$result->addError(new Error('Could not create item index table'));
			return $result;
		}

		if (!$DB->CreateIndex($entity->getDBTableName().'_search', $entity->getDBTableName(), ['SEARCH_CONTENT'], false, true))
		{
			$result->addError(new Error('Could not create item fulltext index'));
		}

		return $result;
	}

	public static function createItemIndexTableInAgent($type): string
	{
		static::createItemIndexTable($type);

		return '';
	}

	public static function deleteItemIndexTable($type): Result
	{
		$result = new Result();
		$entity = static::compileItemIndexEntity($type);
		if ($entity)
		{
			$tableName = $entity->getDBTableName();
			if (Application::getConnection()->isTableExists($tableName))
			{
				Application::getConnection()->dropTable($tableName);
			}
		}

		return $result;
	}

	public static function createItemFieldsContextTable($type): Result
	{
		$result = new Result();

		$entity = static::compileItemFieldsContextEntity($type);
		$tableName = $entity->getDBTableName();

		$connection = Application::getConnection();
		if ($connection->isTableExists($tableName))
		{
			return $result;
		}

		$entity->createDbTable();

		if (!$connection->isTableExists($tableName))
		{
			$result->addError(new Error('Could not create item fields context table'));

			return $result;
		}

		$tableNameInUpperCase = mb_strtoupper($tableName);

		try
		{
			$connection->createIndex($tableName, 'IX_' . $tableNameInUpperCase . '_FIELD_NAME', ['FIELD_NAME']);
		}
		catch(\Exception $e)
		{
			$result->addError(new Error('Could not create item fields context index'));
		}

		return $result;
	}

	public static function deleteItemFieldsContextTable($type): Result
	{
		$result = new Result();

		$entity = static::compileItemFieldsContextEntity($type);
		$tableName = $entity->getDBTableName();
		$connection = Application::getConnection();

		if ($connection->isTableExists($tableName))
		{
			$connection->dropTable($tableName);
		}

		return $result;
	}

	protected static function prepareName(string $name): string
	{
		$name = \CUtil::translit($name, 'en', static::getParamsForNameTransliteration());

		$name = ucfirst($name);

		return $name;
	}

	protected static function getParamsForNameTransliteration(): array
	{
		/** @var ORM\Fields\StringField $nameField */
		$nameField = static::getEntity()->getField('NAME');
		$maxLength = $nameField->getSize();
		return [
			'max_len' => $maxLength,
			'change_case' => false,
			'replace_space' => '',
			'replace_other' => '',
			'delete_repeat_replace' => true,
			'safe_chars' => '',
		];
	}

	public static function onBeforeUpdate(Event $event): ORM\EventResult
	{
		if (static::$skipEvents)
		{
			return new EventResult();
		}
		$result = parent::onBeforeUpdate($event);
		if ($result->getErrors())
		{
			return $result;
		}

		$fields = $event->getParameter('fields');
		if(isset($fields['NAME']) && !empty($fields['NAME']))
		{
			$fields['NAME'] = static::prepareName($fields['NAME']);
			$result->modifyFields([
				'NAME' => $fields['NAME'],
				'TABLE_NAME' => static::getItemTableName((string)$fields['ENTITY_TYPE_ID']),
			]);
		}
		$id = $event->getParameter('id');
		$typeData = static::getTemporaryStorage()->getData($id);
		if ($typeData === null)
		{
			$result->addError(new ORM\EntityError('Type was not found'));

			return $result;
		}
		static::getTemporaryStorage()->saveData($id, $typeData);
		$entityTypeId = (int)$typeData['ENTITY_TYPE_ID'];
		$personCapabilityError = static::getPersonCapabilityError(
			$fields,
			$entityTypeId,
			static::isPersonEnabledValue($typeData['IS_PERSON_ENABLED'] ?? 'N'),
		);
		if ($personCapabilityError !== null)
		{
			$result->addError($personCapabilityError);

			return $result;
		}
		if(isset($fields['ENTITY_TYPE_ID']))
		{
			if($entityTypeId !== (int)$fields['ENTITY_TYPE_ID'])
			{
				$result->addError(static::getFieldIsNotChangeableError('ENTITY_TYPE_ID'));
			}
		}

		$isTrue = static function($value): bool {
			if(!is_bool($value))
			{
				return ($value === 'Y');
			}

			return $value;
		};

		// if trying to disable categories
		if (
			isset($fields['IS_CATEGORIES_ENABLED'])
			&& !$isTrue($fields['IS_CATEGORIES_ENABLED'])
			&& $isTrue($typeData['IS_CATEGORIES_ENABLED'])
		)
		{
			$categoriesCount = ItemCategoryTable::getCount([
				'=ENTITY_TYPE_ID' => $entityTypeId,
			]);
			if ($categoriesCount > 1)
			{
				$result->addError(new ORM\EntityError(Loc::getMessage('CRM_TYPE_TABLE_DISABLING_CATEGORIES_IF_MORE_THAN_ONE')));
			}
		}
		// if trying to disable recyclebin
		if (
			isset($fields['IS_RECYCLEBIN_ENABLED'])
			&& !$isTrue($fields['IS_RECYCLEBIN_ENABLED'])
			&& $isTrue($typeData['IS_RECYCLEBIN_ENABLED'])
		)
		{
			$itemsInRecycleBinCount = DynamicController::getInstance($entityTypeId)->countItemsInRecycleBin();
			if ($itemsInRecycleBinCount > 0)
			{
				$result->addError(new ORM\EntityError(Loc::getMessage('CRM_TYPE_TABLE_DISABLING_RECYCLEBIN_WHILE_NOT_EMPTY')));
			}
		}
		// if trying to enable multifields
		if (
			isset($fields['IS_MULTIFIELDS_ENABLED'])
			&& $isTrue($fields['IS_MULTIFIELDS_ENABLED'])
			&& !$isTrue($typeData['IS_MULTIFIELDS_ENABLED'] ?? false)
			&& !MultifieldsSchema::getInstance()->isReady($entityTypeId)
		)
		{
			$result->addError(static::getEnablingMultifieldsSchemaNotReadyError());
		}

		$result->modifyFields([
			'UPDATED_TIME' => new DateTime(),
			'UPDATED_BY' => Container::getInstance()->getContext()->getUserId(),
		]);

		return $result;
	}

	private static function getEnablingMultifieldsSchemaNotReadyError(): ORM\EntityError
	{
		return new ORM\EntityError(Loc::getMessage('CRM_TYPE_TABLE_ENABLING_MULTIFIELDS_SCHEMA_NOT_READY'));
	}

	protected static function getFieldIsNotChangeableError(string $fieldName): ORM\EntityError
	{
		Container::getInstance()->getLocalization()->loadMessages();

		$title = Loc::getMessage('CRM_TYPE_' . $fieldName . '_TITLE_MSGVER_1') // CRM_TYPE_ENTITY_TYPE_ID_TITLE_MSGVER_1
			?? Loc::getMessage('CRM_TYPE_' . $fieldName . '_TITLE')
			?? $fieldName
		;

		return new ORM\EntityError(Loc::getMessage('CRM_TYPE_TABLE_FIELD_NOT_CHANGEABLE_ERROR', [
			'#FIELD#' => $title,
		]));
	}

	public static function onAfterUpdate(Event $event): EventResult
	{
		if (static::$skipEvents)
		{
			return new EventResult();
		}
		Container::getInstance()->getDynamicTypesMap()->invalidateTypesCollectionCache();

		$id = static::getTemporaryStorage()->getIdByPrimary($event->getParameter('primary'));
		$data = $event->getParameter('fields');
		$oldData = static::getTemporaryStorage()->getData($id);
		if(!$oldData)
		{
			return new EventResult();
		}
		static::getTemporaryStorage()->saveData($id, $oldData);
		$entityTypeId = (int)$oldData['ENTITY_TYPE_ID'];
		$isPersonFlagChanged = array_key_exists('IS_PERSON_ENABLED', $data)
			&& static::isPersonEnabledValue($data['IS_PERSON_ENABLED'])
				!== static::isPersonEnabledValue($oldData['IS_PERSON_ENABLED'] ?? 'N');
		if (array_key_exists('IS_MULTIFIELDS_ENABLED', $data))
		{
			$isMultifieldsEnabled = $data['IS_MULTIFIELDS_ENABLED'];
			self::syncMultifieldsFlag(
				(int)$oldData['ENTITY_TYPE_ID'],
				$isMultifieldsEnabled === true || $isMultifieldsEnabled === 'Y',
			);
		}
		if ($isPersonFlagChanged)
		{
			Container::getInstance()->invalidateTypeRuntimeCache($id, $entityTypeId);
		}

		if (isset($data['TABLE_NAME']) && $data['TABLE_NAME'] !== $oldData['TABLE_NAME'])
		{
			$oldIndexTableName = static::prepareItemIndexTableName($oldData['TABLE_NAME']);
			$newIndexTableName = static::prepareItemIndexTableName($data['TABLE_NAME']);

			Application::getConnection()->renameTable($oldIndexTableName, $newIndexTableName);
		}

		$oldAutomatedSolutionId = (int)($oldData['CUSTOM_SECTION_ID'] ?? 0);
		$newAutomatedSolutionId = (int)($data['CUSTOM_SECTION_ID'] ?? 0);

		// remove all existed permissions when move smart process to another automated solution:
		if (
			array_key_exists('CUSTOM_SECTION_ID', $oldData)
			&& array_key_exists('CUSTOM_SECTION_ID', $data)
			&& $oldAutomatedSolutionId !== $newAutomatedSolutionId
		)
		{
			$entityTypeId = Container::getInstance()->getType($id)?->getEntityTypeId();
			$factory = $entityTypeId ? Container::getInstance()->getFactory($entityTypeId) : null;
			$categories = $factory?->getCategories() ?? [];

			RolePermissionLogContext::getInstance()->set([
				'scenario' => 'change smart process automated solution',
				'entityTypeId' => $entityTypeId,
				'categoryId' => $id,
				'oldAutomatedSolution' => $oldAutomatedSolutionId,
				'newAutomatedSolution' => $newAutomatedSolutionId,
			]);

			foreach ($categories as $category)
			{
				\CCrmRole::EraseEntityPermissons(
					(new PermissionEntityTypeHelper($entityTypeId))->getPermissionEntityTypeForCategory($category->getId())
				);
			}

			RolePermissionLogContext::getInstance()->clear();
		}

		static::clearBindingMenuCache();
		if (array_key_exists('TITLE', $data) && $data['TITLE'] !== $oldData['TITLE'])
		{
			static::clearRestCache();
		}
		else
		{
			static::clearRestCacheIfSchemaAffected($data, $oldData);
		}

		$result = parent::onAfterUpdate($event);
		if ($isPersonFlagChanged)
		{
			static::requirePersonIndexSuccess(DynamicPersonIndexRebuild::schedule((int)$oldData['ENTITY_TYPE_ID']));
		}
		elseif (array_key_exists('IS_PERSON_ENABLED', $data))
		{
			static::requirePersonIndexSuccess(
				DynamicPersonIndexRebuild::resumePendingSchedule((int)$oldData['ENTITY_TYPE_ID']),
			);
		}

		return $result;
	}

	private static function requirePersonIndexSuccess(Result $result): void
	{
		if (!$result->isSuccess())
		{
			throw new InvalidOperationException(implode('; ', $result->getErrorMessages()));
		}
	}

	private static function syncMultifieldsFlag(int $entityTypeId, bool $isEnabled): void
	{
		$serviceLocator = ServiceLocator::getInstance();

		// The object of an event is a clone: the registered Type is synced whoever wrote the row, so its getter,
		// toJson and the multifields capability give the written value; for the saving instance it is sysPostSave.
		$typeIdentifier = Container::getIdentifierByClassName(Type::class, ['entityTypeId', $entityTypeId]);
		if ($serviceLocator->has($typeIdentifier))
		{
			$type = $serviceLocator->get($typeIdentifier);
			$type->sysSetActual('IS_MULTIFIELDS_ENABLED', $isEnabled);
			$type->sysReset('IS_MULTIFIELDS_ENABLED');
		}

		$factoryIdentifier = Container::getIdentifierByClassName(Dynamic::class, [$entityTypeId]);
		if ($serviceLocator->has($factoryIdentifier))
		{
			$serviceLocator->get($factoryIdentifier)->clearFieldsCollectionCache();
		}
	}

	protected static function getItemTableName(string $suffix): string
	{
		if(empty($suffix))
		{
			throw new ArgumentNullException('entityTypeId');
		}
		$suffix = strtolower($suffix);

		return 'b_crm_dynamic_items_'.$suffix;
	}

	/**
	 * @return ORM\Entity|string
	 */
	public static function getObjectClass(): string
	{
		return Type::class;
	}

	public static function compileItemIndexEntity($type): ORM\Entity
	{
		$type = self::checkAndResolveType($type);

		$factory = ServiceLocator::getInstance()->get('crm.type.factory');
		$entityName = $factory->getUserFieldEntityPrefix() . $type['NAME'].'Index';
		$entityTableName = static::prepareItemIndexTableName($type['TABLE_NAME']);
		$dataClass = $factory->getItemIndexPrototypeDataClass();

		return self::buildEntity($entityName, $entityTableName, $dataClass);
	}

	protected static function prepareItemIndexTableName(string $typeTableName): string
	{
		return $typeTableName . '_index';
	}

	public static function compileItemFieldsContextEntity($type): ORM\Entity
	{
		$type = self::checkAndResolveType($type);

		$factory = ServiceLocator::getInstance()->get('crm.type.factory');
		$entityName = $factory->getUserFieldEntityPrefix() . $type['NAME'] . 'FieldsContext';
		$entityTableName = static::prepareItemFieldsContextTableName($type['TABLE_NAME']);
		$dataClass = $factory->getItemFieldsContextPrototypeDataClass();

		return self::buildEntity($entityName, $entityTableName, $dataClass);
	}

	protected static function checkAndResolveType($type): array
	{
		$rawType = $type;
		$type = static::resolveType($type);

		if (empty($type))
		{
			throw new SystemException(
				sprintf('Invalid type description `%s`.', mydump($rawType)),
			);
		}

		return $type;
	}

	protected static function buildEntity(
		string $entityName,
		string $entityTableName,
		string $dataClass,
	): Entity
	{
		$entityClassName = $entityName . 'Table';

		if (class_exists($entityClassName))
		{
			ORM\Entity::destroy($entityClassName);

			return ORM\Entity::getInstance($entityClassName);
		}

		return ORM\Entity::compileEntity($entityName, [], [
			'table_name' => $entityTableName,
			'parent' => $dataClass,
		]);
	}

	protected static function prepareItemFieldsContextTableName(string $typeTableName): string
	{
		return $typeTableName . '_fields_context';
	}

	protected static function createIndexes($type): void
	{
		$rawType = $type;
		$type = static::resolveType($type);
		if(empty($type))
		{
			throw new SystemException(
				sprintf(
					'Invalid type description `%s`.',
					mydump($rawType)
				)
			);
		}

		self::createIndexIfNotExists(
			$type['TABLE_NAME'],
			'ix_crm_type_item_' . (int)$type['ID'] . '_category',
			[\Bitrix\Crm\Item::FIELD_NAME_CATEGORY_ID],
		);
		self::createIndexIfNotExists(
			$type['TABLE_NAME'],
			'ix_crm_type_item_' . (int)$type['ID'] . '_contact',
			[\Bitrix\Crm\Item::FIELD_NAME_CONTACT_ID],
		);
		self::createIndexIfNotExists(
			$type['TABLE_NAME'],
			'ix_crm_type_item_' . (int)$type['ID'] . '_company',
			[\Bitrix\Crm\Item::FIELD_NAME_COMPANY_ID],
		);
		self::createIndexIfNotExists(
			$type['TABLE_NAME'],
			'ix_crm_type_item_' . (int)$type['ID'] . '_last_activity_time',
			[\Bitrix\Crm\Item::FIELD_NAME_LAST_ACTIVITY_TIME],
		);
	}

	private static function createIndexIfNotExists(string $tableName, string $indexName, array $columns): void
	{
		$connection = Application::getConnection();

		if ($connection->getIndexName($tableName, $columns, true) === null)
		{
			$connection->createIndex($tableName, $indexName, $columns);
		}
	}

	public static function delete($primary)
	{
		$refusal = static::getBindingUsageRefusal($primary);
		if ($refusal !== null)
		{
			return $refusal;
		}

		static::normalizePrimary($primary);
		static::validatePrimary($primary);
		$id = (int)$primary['ID'];
		$key = static::class . ':' . $id;
		if (isset(self::$photoDeleteScopes[$key]))
		{
			return (new ORM\Data\DeleteResult())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
		}
		$preflight = static::getByPrimary($id)->fetchObject();
		if (!$preflight || !\CCrmOwnerType::isPossibleDynamicTypeId((int)$preflight->getEntityTypeId()))
		{
			return parent::delete($primary);
		}
		$failure = static fn(): ORM\Data\DeleteResult => (new ORM\Data\DeleteResult())->addError(
			new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'),
		);
		$connection = Application::getConnection();
		$depth = PersonPhotoTransactionLevel::read($connection);
		if ($depth === null || !in_array($connection->getType(), ['mysql', 'pgsql'], true))
		{
			return $failure();
		}
		self::$photoDeleteScopes[$key] = ['entered' => false, 'data' => null, 'pendingErase' => false];
		$owned = $depth === 0;
		$savepoint = 'crm_type_' . bin2hex(random_bytes(12));
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		$parentThrowable = null;
		$parentDelegated = false;
		try
		{
			if ($owned)
			{
				$connection->startTransaction();
			}
			try
			{
				if (!$owned || $connection->getType() === 'mysql')
				{
					$connection->queryExecute('SAVEPOINT ' . $savepoint);
				}
				$query = static::query()->setSelect(['*'])->where('ID', $id);
				$rows = $connection->query($query->getQuery(true) . ' FOR UPDATE');
				$rows->setReplacedAliases($query->getReplacedAliases());
				$type = (new ORM\Query\Result($query, $rows))->fetchObject();
				if (!$type || !\CCrmOwnerType::isPossibleDynamicTypeId((int)$type->getEntityTypeId()))
				{
					$result = $failure();
				}
				else
				{
					self::$photoDeleteScopes[$key]['data'] = $type->collectValues();
					// Native after-delete consumers need the fields after the row has been removed.
					static::setCurrentDeletingObject($type);
					$parentDelegated = true;
					$result = parent::delete($primary);
				}
			}
			catch (\Throwable $throwable)
			{
				if ($parentDelegated)
				{
					$parentThrowable = $throwable;
				}
				$result = $failure();
			}
			$entered = self::$photoDeleteScopes[$key]['entered'];
			$preserve = $entered && $connection->getType() === 'mysql';
			$savepointRolledBack = false;
			if (!$result->isSuccess() && $preserve)
			{
				try
				{
					$connection->queryExecute('ROLLBACK TO SAVEPOINT ' . $savepoint);
					$savepointRolledBack = true;
					$preserve = false;
				}
				catch (\Throwable)
				{
					// MySQL discards savepoints at an implicit DDL commit.
				}
			}
			$rollback = !$result->isSuccess() && !$preserve;
			if ($owned)
			{
				$rollback ? $connection->rollbackTransaction() : $connection->commitTransaction();
			}
			elseif (!$preserve)
			{
				if ($rollback && !$savepointRolledBack)
				{
					$connection->queryExecute('ROLLBACK TO SAVEPOINT ' . $savepoint);
				}
				$connection->queryExecute('RELEASE SAVEPOINT ' . $savepoint);
			}
			if (!$rollback && self::$photoDeleteScopes[$key]['pendingErase'])
			{
				$typeId = (int)self::$photoDeleteScopes[$key]['data']['ENTITY_TYPE_ID'];
				if ($owned)
				{
					DynamicController::getInstance($typeId)->eraseAll();
				}
				else
				{
					\Bitrix\Crm\Agent\Recyclebin\EraseStepper::bind(300, [
						Integration\Recyclebin\Dynamic::getEntityName($typeId),
					]);
				}
			}
		}
		catch (\Throwable)
		{
			// A possibly committed DDL boundary must never be followed by a guessed rollback or reopen.
			if ($parentThrowable !== null)
			{
				throw $parentThrowable;
			}

			return $failure();
		}
		finally
		{
			unset(self::$photoDeleteScopes[$key]);
			$pool->useMasterOnly(false);
		}
		if ($parentThrowable !== null)
		{
			throw $parentThrowable;
		}

		return $result;
	}

	private static function preparePhotoTypeDelete(int $id, array $data): EventResult
	{
		$result = new EventResult();
		$typeId = (int)$data['ENTITY_TYPE_ID'];
		$factory = Container::getInstance()->getFactory($typeId);
		$connection = Application::getConnection();
		$table = $data['TABLE_NAME'];
		if (!$factory instanceof Dynamic || $factory->getDataClass()::getTableName() !== $table
			|| !is_string($table) || !preg_match('/^[a-zA-Z0-9_]+$/D', $table)
			|| !$connection->isTableExists($table))
		{
			$result->addError(new ORM\EntityError('PHOTO_OWNER_CONFLICT'));

			return $result;
		}
		$helper = $connection->getSqlHelper();
		if ($connection->query('SELECT ' . $helper->quote('ID') . ' FROM ' . $helper->quote($table)
			. ' LIMIT 1 FOR UPDATE')->fetch())
		{
			$result->addError(new ORM\EntityError(Loc::getMessage('CRM_TYPE_TABLE_DELETE_ERROR_ITEMS')));

			return $result;
		}
		$service = ServiceLocator::getInstance()->has(PersonPhotoService::class)
			? ServiceLocator::getInstance()->get(PersonPhotoService::class) : new PersonPhotoService();
		$controller = DynamicController::getInstance($typeId);
		$after = 0;
		do
		{
			$page = $controller->getPhotoReferenceSnapshots(100, $after);
			if (!$page->isSuccess())
			{
				$result->setErrors($page->getErrors());

				return $result;
			}
			$values = $page->getData();
			foreach ($values['snapshots'] as $snapshot)
			{
				$snapshot['reason'] = 'type_delete';
				$saved = $service->enqueueCleanupSnapshot($snapshot);
				if (!$saved->isSuccess())
				{
					$result->setErrors($saved->getErrors());

					return $result;
				}
			}
			if (!$values['complete'] && $values['nextBinId'] <= $after)
			{
				$result->addError(new ORM\EntityError('PHOTO_OWNER_CONFLICT'));

				return $result;
			}
			$after = $values['nextBinId'];
		}
		while (!$values['complete']);
		$value = \Bitrix\Main\Web\Json::encode([1, 'type', $typeId, $id, $table, 1]);
		if (strlen($value) > 255)
		{
			$result->addError(new ORM\EntityError('PHOTO_STORAGE_FAILED'));

			return $result;
		}
		$store = MultiValueStoreService::getInstance();
		$store->add(PersonPhotoService::CLEANUP_KEY, $value);
		$persisted = $connection->query(
			'SELECT VALUE FROM b_crm_multi_value_store WHERE TYPE_KEY = '
			. $helper->convertToDbString(PersonPhotoService::CLEANUP_KEY) . ' AND VALUE = '
			. $helper->convertToDbString($value) . ' LIMIT 1',
		)->fetch();
		if (!$persisted || $persisted['VALUE'] !== $value)
		{
			$result->addError(new ORM\EntityError('PHOTO_STORAGE_FAILED'));
		}

		return $result;
	}

	public static function onBeforeDelete(Event $event): EventResult
	{
		if (static::$skipEvents)
		{
			return new EventResult();
		}
		$result = new EventResult();

		$id = $event->getParameter('id');
		if(is_array($id))
		{
			$id = $id['ID'];
		}
		$id = (int)$id;
		$key = static::class . ':' . $id;
		if (isset(self::$photoDeleteScopes[$key]))
		{
			$data = self::$photoDeleteScopes[$key]['data'];
			if (!is_array($data))
			{
				$result->addError(new ORM\EntityError('PHOTO_OWNER_CONFLICT'));

				return $result;
			}
			try
			{
				$result = static::preparePhotoTypeDelete($id, $data);
				if ($result->getErrors())
				{
					return $result;
				}
				$closed = static::update($id, ['IS_INITIALIZED' => false]);
				if (!$closed->isSuccess())
				{
					$result->setErrors($closed->getErrors());

					return $result;
				}
				$query = static::query()->setSelect(['IS_INITIALIZED'])->where('ID', $id);
				$rows = Application::getConnection()->query($query->getQuery(true) . ' FOR UPDATE');
				$rows->setReplacedAliases($query->getReplacedAliases());
				$verified = $rows->fetch();
				if (!$verified || $verified['IS_INITIALIZED'] !== 'N')
				{
					$result->addError(new ORM\EntityError('PHOTO_OWNER_CONFLICT'));

					return $result;
				}
			}
			catch (\Throwable)
			{
				$result->addError(new ORM\EntityError('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));

				return $result;
			}
			self::$photoDeleteScopes[$key]['entered'] = true;
			try
			{
				return parent::onBeforeDelete($event);
			}
			finally
			{
				static::getTemporaryStorage()->saveData($id, $data);
			}
		}

		$container = Container::getInstance();
		$type = $container->getType($id);
		if($type)
		{
			$factory = $container->getFactory($type->getEntityTypeId());
			if($factory && $factory->getItemsCount() > 0)
			{
				$result->addError(new ORM\EntityError(Loc::getMessage('CRM_TYPE_TABLE_DELETE_ERROR_ITEMS')));
				return $result;
			}
		}

		$result = parent::onBeforeDelete($event);
		if (empty($result->getErrors()))
		{
			$oldData = static::getTemporaryStorage()->getData($id);
			static::update($id, ['IS_INITIALIZED' => false]); // hide smart-process before delete to avoid race conditions in TypesCollectionCache
			if ($oldData !== null)
			{
				static::getTemporaryStorage()->saveData($id, $oldData);
			}
		}

		return $result;
	}

	public static function compileEntity($type): Entity
	{
		$entity = parent::compileEntity($type);

		Container::getInstance()->getLocalization()->loadMessages();

		// disable checking required fields here as it can be disabled
		foreach ($entity->getFields() as $field)
		{
			if (!$entity->getDataClass()::isOwnField($field->getName()) && $field instanceof ORM\Fields\ScalarField)
			{
				$field->configureRequired(false);
			}
		}

		$type = static::resolveType($type);
		$factory = Container::getInstance()->getFactory((int) $type['ENTITY_TYPE_ID']);
		if ($factory)
		{
			$assignedByIdField = static::compileAssignedByIdField($entity->getDataClass(), $factory->isMultipleAssignedEnabled());
			$entity->addField($assignedByIdField);
			if($factory->isStagesSupported())
			{
				$entity->addField(new ORM\Fields\Relations\Reference(
					'STAGE',
					StatusTable::class,
					Join::on('this.STAGE_ID', 'ref.STATUS_ID')
				));
			}

			static::addReferencesToEntity($entity, $factory);

			if ($factory instanceof Dynamic)
			{
				foreach ($factory->getAdditionalTableFields() as $field)
				{
					if ($field instanceof ORM\Fields\Field)
					{
						$entity->addField($field);
					}
				}
			}
		}

		$fieldRepository = ServiceLocator::getInstance()->get('crm.model.fieldRepository');
		$entityTypeId = (int)$type['ENTITY_TYPE_ID'];
		if (self::wereLastActivityColumnsAddedSuccessfullyOnModuleUpdate($entityTypeId))
		{
			$entity->addField($fieldRepository->getLastActivityBy());
			$entity->addField($fieldRepository->getLastActivityTime());
		}

		/** @var ORM\Fields\Relations\Reference $communication */
		foreach ($fieldRepository->getLastCommunications($entityTypeId) as $communication)
		{
			$entity->addField($communication);
		}

		return $entity;
	}

	protected static function compileAssignedByIdField(string $dataClass, bool $isMultipleAssignedEnabled): ORM\Fields\ScalarField
	{
		if ($isMultipleAssignedEnabled)
		{
			$assignedByIdField = (new ORM\Fields\ArrayField('ASSIGNED_BY_ID'))
				->configureUnserializeCallback([$dataClass, 'unserializeAssignedById'])
			;
		}
		else
		{
			$assignedByIdField = (new ORM\Fields\TextField('ASSIGNED_BY_ID'));
		}
		$assignedByIdField
			->configureRequired()
			->configureTitle(Loc::getMessage('CRM_TYPE_ITEM_FIELD_ASSIGNED_BY_ID'));

		return $assignedByIdField;
	}

	protected static function addReferencesToEntity(Entity $localEntity, \Bitrix\Crm\Service\Factory $factory): void
	{
		$localFieldName = $factory->getEntityName();

		// If compileEntity was called previously, the field below had been added to the AssignedTable entity already
		if (!AssignedTable::getEntity()->hasField($localFieldName))
		{
			AssignedTable::getEntity()->addField(new ORM\Fields\Relations\Reference(
				$localFieldName,
				$localEntity,
				Join::on('this.ENTITY_ID', 'ref.ID')
					->where('this.ENTITY_TYPE_ID', new SqlExpression('?i', $factory->getEntityTypeId()))
			));
		}
		$oneToManyAssigned =
			(new ORM\Fields\Relations\OneToMany('ASSIGNED', AssignedTable::class, $localFieldName))
				->configureCascadeDeletePolicy(ORM\Fields\Relations\CascadePolicy::FOLLOW)
		;
		// $localEntity is rebuilt on every compileEntity call, we have to add the reference field anyway
		$localEntity->addField($oneToManyAssigned);

		// Similar to the code above
		if (!EntityContactTable::getEntity()->hasField($localFieldName))
		{
			EntityContactTable::getEntity()->addField((new ORM\Fields\Relations\Reference(
				$localFieldName,
				$localEntity,
				Join::on('this.ENTITY_ID', 'ref.ID')
					->where('this.ENTITY_TYPE_ID', new SqlExpression('?i', $factory->getEntityTypeId()))
			)));
		}
		Container::getInstance()->getLocalization()->loadMessages();
		$oneToManyBindings = (new ORM\Fields\Relations\OneToMany('CONTACT_BINDINGS', EntityContactTable::class, $localFieldName))
			->configureTitle(Loc::getMessage('CRM_COMMON_CONTACTS'))
			->configureCascadeDeletePolicy(ORM\Fields\Relations\CascadePolicy::FOLLOW);
		$localEntity->addField($oneToManyBindings);

		// Similar to the code above
		if (!ProductRowTable::getEntity()->hasField($localFieldName))
		{
			ProductRowTable::getEntity()->addField((new ORM\Fields\Relations\Reference(
				$localFieldName,
				$localEntity,
				Join::on('this.OWNER_ID', 'ref.ID')
					->where('this.OWNER_TYPE', new SqlExpression('?s', $factory->getEntityAbbreviation()))
			)));
		}
		$oneToManyProducts = (new ORM\Fields\Relations\OneToMany(\Bitrix\Crm\Item::FIELD_NAME_PRODUCTS, ProductRowTable::class, $localFieldName))
			// products will be deleted in onAfterDelete, if it's needed
			->configureCascadeDeletePolicy(ORM\Fields\Relations\CascadePolicy::NO_ACTION)
			->configureTitle(Loc::getMessage('CRM_COMMON_PRODUCTS'));
		$localEntity->addField($oneToManyProducts);

		if (!ObserverTable::getEntity()->hasField($localFieldName))
		{
			ObserverTable::getEntity()->addField((new ORM\Fields\Relations\Reference(
				$localFieldName,
				$localEntity,
				Join::on('this.ENTITY_ID', 'ref.ID')
					->where('this.ENTITY_TYPE_ID', new SqlExpression('?i', $factory->getEntityTypeId()))
			)));
		}
		$oneToManyObservers = (new ORM\Fields\Relations\OneToMany(\Bitrix\Crm\Item::FIELD_NAME_OBSERVERS, ObserverTable::class, $localFieldName))
			->configureCascadeDeletePolicy(ORM\Fields\Relations\CascadePolicy::FOLLOW)
			->configureTitle(Loc::getMessage('CRM_TYPE_ITEM_FIELD_OBSERVERS'));
		$localEntity->addField($oneToManyObservers);

		if (!LastCommunicationTable::getEntity()->hasField($localFieldName))
		{
			LastCommunicationTable::getEntity()->addField((new ORM\Fields\Relations\Reference(
				$localFieldName,
				$localEntity,
				Join::on('this.ENTITY_ID', 'ref.ID')
					->where('this.ENTITY_TYPE_ID', new SqlExpression('?i', $factory->getEntityTypeId()))
			)));
		}
	}

	protected static function clearBindingMenuCache(): void
	{
		Integration\Intranet\BindingMenu::clearCache();
	}

	protected static function clearRestCache(): void
	{
		SchemaCacheInvalidator::invalidate();
	}

	/**
	 * Dropping the REST schema clears the cache of every module, so a save of a type row pays for it
	 * only when it changed something the schema is built from.
	 */
	protected static function clearRestCacheIfSchemaAffected(array $newFields, array $oldFields): void
	{
		SchemaCacheInvalidator::invalidateIfSchemaAffected($newFields, $oldFields);
	}

	public static function getFieldsInfo(): array
	{
		Container::getInstance()->getLocalization()->loadMessages();

		return [
			'ID' => [
				'TYPE' => Field::TYPE_INTEGER,
				'ATTRIBUTES' => [\CCrmFieldInfoAttr::ReadOnly],
			],
			'TITLE' => [
				'TYPE' => Field::TYPE_STRING,
				'ATTRIBUTES' => [\CCrmFieldInfoAttr::Required],
				'TITLE' => Loc::getMessage('CRM_COMMON_TITLE'),
			],
			'CODE' => [
				'TYPE' => Field::TYPE_STRING,
				'TITLE' => Loc::getMessage('CRM_COMMON_CODE'),
			],
			'CREATED_BY' => [
				'TYPE' => Field::TYPE_USER,
				'ATTRIBUTES' => [\CCrmFieldInfoAttr::ReadOnly],
				'TITLE' => Loc::getMessage('CRM_TYPE_ITEM_FIELD_CREATED_BY'),
			],
			'ENTITY_TYPE_ID' => [
				'TYPE' => Field::TYPE_INTEGER,
				'ATTRIBUTES' => [\CCrmFieldInfoAttr::Required, \CCrmFieldInfoAttr::Unique, \CCrmFieldInfoAttr::Immutable],
				'TITLE' => Loc::getMessage('CRM_TYPE_ENTITY_TYPE_ID_TITLE_MSGVER_1'),
			],
			'CUSTOM_SECTION_ID' => [
				'TYPE' => Field::TYPE_INTEGER,
				'ATTRIBUTES' => [\CCrmFieldInfoAttr::Immutable],
				'TITLE' => Loc::getMessage('CRM_TYPE_CUSTOM_SECTION_ID_TITLE'),
			],
			'ADDITIONAL_CUSTOM_SECTION_IDS' => [
				'TYPE' => Field::TYPE_INTEGER,
				'ATTRIBUTES' => [\CCrmFieldInfoAttr::Multiple],
				'TITLE' => Loc::getMessage('CRM_TYPE_ADDITIONAL_CUSTOM_SECTION_IDS_TITLE'),
			],
			'DAYS_BEFORE_CLOSE' => [
				'TYPE' => Field::TYPE_INTEGER,
				'TITLE' => Loc::getMessage('CRM_TYPE_DAYS_BEFORE_CLOSE_TITLE'),
			],
			'IS_CATEGORIES_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_CATEGORIES_ENABLED_TITLE'),
			],
			'IS_STAGES_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_STAGES_ENABLED_TITLE'),
			],
			'IS_BEGIN_CLOSE_DATES_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_BEGIN_CLOSE_DATES_ENABLED_TITLE'),
			],
			'IS_CLIENT_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_CLIENT_ENABLED_TITLE'),
			],
			'IS_USE_IN_USERFIELD_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_USE_IN_USERFIELD_ENABLED_TITLE'),
			],
			'IS_LINK_WITH_PRODUCTS_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_LINK_WITH_PRODUCTS_ENABLED_TITLE'),
			],
//			'IS_CRM_TRACKING_ENABLED' => [
//				'TYPE' => Field::TYPE_BOOLEAN,
//				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_CRM_TRACKING_ENABLED_TITLE'),
//			],
			'IS_MYCOMPANY_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_MYCOMPANY_ENABLED_TITLE'),
			],
			'IS_DOCUMENTS_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_DOCUMENTS_ENABLED_TITLE'),
			],
			'IS_SOURCE_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_SOURCE_ENABLED_TITLE'),
			],
			'IS_OBSERVERS_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_OBSERVERS_ENABLED_TITLE'),
			],
			'IS_RECURRING_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_RECURRING_ENABLED_TITLE'),
			],
			'IS_RECYCLEBIN_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_RECYCLEBIN_ENABLED_TITLE'),
			],
			'IS_AUTOMATION_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_AUTOMATION_ENABLED_TITLE'),
			],
			'IS_BIZ_PROC_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_BIZ_PROC_ENABLED_TITLE'),
			],
			'IS_SET_OPEN_PERMISSIONS' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_SET_OPEN_PERMISSIONS_TITLE'),
			],
			'IS_START_CATALOG_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_START_CATALOG_ENABLED_TITLE'),
			],
			'START_CATALOG_FORM_ID' => [
				'TYPE' => Field::TYPE_INTEGER,
				'TITLE' => Loc::getMessage('CRM_TYPE_START_CATALOG_FORM_ID_TITLE'),
			],
			'IS_CREATE_BY_FORM_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_CREATE_BY_FORM_ENABLED_TITLE'),
			],
			'IS_PERSON_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_PERSON_ENABLED_TITLE'),
			],
			'IS_MULTIFIELDS_ENABLED' => [
				'TYPE' => Field::TYPE_BOOLEAN,
				'TITLE' => Loc::getMessage('CRM_TYPE_TYPE_IS_MULTIFIELDS_ENABLED_TITLE'),
			],
			'CREATED_TIME' => [
				'TYPE' => Field::TYPE_DATETIME,
				'TITLE' => Loc::getMessage('CRM_COMMON_CREATED_TIME'),
			],
			'UPDATED_TIME' => [
				'TYPE' => Field::TYPE_DATETIME,
				'TITLE' => Loc::getMessage('CRM_COMMON_MODIFY_DATE'),
			],
			'UPDATED_BY' => [
				'TYPE' => Field::TYPE_USER,
				'ATTRIBUTES' => [\CCrmFieldInfoAttr::ReadOnly],
				'TITLE' => Loc::getMessage('CRM_COMMON_UPDATED_BY'),
			],
		];
	}

	private static function getPersonCapabilityError(
		array $fields,
		int $entityTypeId,
		bool $wasPersonEnabled = false,
	): ?ORM\EntityError
	{
		if (
			!array_key_exists('IS_PERSON_ENABLED', $fields)
			|| !static::isPersonEnabledValue($fields['IS_PERSON_ENABLED'])
		)
		{
			return null;
		}

		$isFeatureEnabled = SmartProcessPerson::isEnabled();
		$isSchemaReady = MultifieldsSchema::getInstance()->isPersonReady($entityTypeId);
		if (
			(!$isFeatureEnabled && $wasPersonEnabled)
			|| ($isFeatureEnabled
				&& \CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId)
				&& $isSchemaReady)
		)
		{
			return null;
		}

		Container::getInstance()->getLocalization()->loadMessages();

		return new ORM\EntityError(Loc::getMessage('CRM_TYPE_TABLE_PERSON_CAPABILITY_NOT_AVAILABLE'));
	}

	private static function isPersonEnabledValue(mixed $value): bool
	{
		return $value === true || $value === 'Y';
	}

	public static function validateEntityTypeId($value, $primary, array $row, \Bitrix\Main\ORM\Fields\Field $field)
	{
		$value = (int)$value;
		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($value))
		{
			return true;
		}

		return 'EntityTypeId should be more or equal than 128 and less than 192';
	}

	public static function validateDaysBeforeClose(mixed $value): true|string
	{
		if (
			(
				is_numeric($value)
				&& (int)$value >= Field\CloseDate::MIN_DAYS_BEFORE_CLOSE
				&& (int)$value <= Field\CloseDate::MAX_DAYS_BEFORE_CLOSE
			)
			|| $value === null
		)
		{
			return true;
		}

		return Loc::getMessage(
			'CRM_TYPE_TABLE_FIELD_DAYS_BEFORE_CLOSE_VALIDATION_ERROR',
			[
				'#MIN_DAYS_BEFORE_CLOSE#' => Field\CloseDate::MIN_DAYS_BEFORE_CLOSE,
				'#MAX_DAYS_BEFORE_CLOSE#' => Field\CloseDate::MAX_DAYS_BEFORE_CLOSE,
			],
		);
	}

	private static function wereLastActivityColumnsAddedSuccessfullyOnModuleUpdate(int $entityTypeId): bool
	{
		$value = Option::get('crm', '~last_activity_columns_alter_success_' . $entityTypeId, 'Y');

		return ($value === 'Y');
	}
}
