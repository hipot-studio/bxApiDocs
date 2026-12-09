<?php

namespace Bitrix\Main\UserField\Internal;

use Bitrix\Main;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\ORM\Objectify\EntityObject;

/**
 * @deprecated
 */
abstract class PrototypeItemDataManager extends ORM\Data\DataManager
{
	protected static $temporaryStorage;
	protected static $isCheckUserFields = true;

	/**
	 * This method disabled check that required user fields are not empty for the next saving (no matter, add or update).
	 * This check will be disabled only once.
	 * You should invoke this method before every saving.
	 */
	public static function disableUserFieldsCheck(): void
	{
		static::$isCheckUserFields = false;
	}

	public static function getType(): ?array
	{
		return Registry::getInstance()->getTypeByEntity(static::getEntity());
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
		];
	}

	protected static function getTemporaryStorage(): TemporaryStorage
	{
		if(!static::$temporaryStorage)
		{
			static::$temporaryStorage = new TemporaryStorage();
		}

		return static::$temporaryStorage;
	}

	public static function checkFields(ORM\Data\Result $result, $primary, array $data)
	{
		// check for unknown fields
		foreach ($data as $k => $v)
		{
			if (!(static::getEntity()->hasField($k) && static::getEntity()->getField($k) instanceof ScalarField))
			{
				throw new Main\SystemException(sprintf(
					'Field `%s` not found in entity when trying to query %s row.',
					$k, static::getEntity()->getName()
				));
			}
		}

		parent::checkFields($result, $primary, $data);
	}

	public static function getItemUserFieldEntityId(): ?string
	{
		return Registry::getInstance()->getUserFieldEntityIdByItemEntity(static::getEntity());
	}

	protected static function getErrorFromException(): ORM\EntityError
	{
		$application = UserFieldHelper::getInstance()->getApplication();

		if(is_object($application) && $application->getException())
		{
			$e = $application->getException();
			$error = new Main\ORM\EntityError($e->getString());
			$application->resetException();
		}
		else
		{
			$error = new Main\ORM\EntityError("Unknown error while checking userfields");
		}

		return $error;
	}

	/**
	 * @param $id
	 * @param array $data
	 * @param array $options
	 * @return Main\ORM\EventResult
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
					true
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

	/**
	 * @param $id
	 * @param array $data
	 * @param array $options
	 * @return Main\ORM\EventResult
	 * @throws Main\Db\SqlQueryException
	 * @throws Main\SystemException
	 */
	protected static function saveMultipleValues($id, array $data, array $options = []): ORM\EventResult
	{
		$id = static::getTemporaryStorage()->getIdByPrimary($id);
		$result = new Main\ORM\EventResult();

		$isUpdate = (isset($options['isUpdate']) && $options['isUpdate']);
		$type = static::getType();
		$userFieldManager = UserFieldHelper::getInstance()->getManager();
		$connection = Main\Application::getConnection();
		[$factory] = UserFieldHelper::getInstance()->parseUserFieldEntityId(static::getItemUserFieldEntityId());
		/** @var TypeFactory $factory */
		$typeDataClass = $factory->getTypeDataClass();

		$fields = $userFieldManager->getUserFields(static::getItemUserFieldEntityId());
		$oldData = static::getTemporaryStorage()->getData($id);
		$oldDataExists = ($oldData !== null);

		$multiValues = [];
		foreach ($fields as $fieldName => $field)
		{
			if (
				isset($data[$fieldName])
				&& is_array($data[$fieldName])
				&& $field['MULTIPLE'] === 'Y'
			)
			{
				$multiValues[$fieldName] = array_filter($data[$fieldName], ['static', 'isNotNull']);
				$multiValues[$fieldName] = array_filter($multiValues[$fieldName], static fn($item) => !is_array($item));
			}
			elseif ($oldDataExists && $field['USER_TYPE']['BASE_TYPE'] === 'file')
			{
				if (
					isset($oldData[$fieldName])
					&& is_numeric($oldData[$fieldName])
					&& array_key_exists($fieldName, $data)
					&& (int)$oldData[$fieldName] !== (int)$data[$fieldName])
				{
					\CFile::Delete($oldData[$fieldName]);
				}
			}
		}

		// save multi values
		foreach ($multiValues as $fieldName => $values)
		{
			$utmTableName = $typeDataClass::getMultipleValueTableName($type, $fields[$fieldName]);

			if($isUpdate)
			{
				// another clutch to delete files if they had not been deleted before
				if($oldDataExists && isset($oldData[$fieldName]) && is_array($oldData[$fieldName]) && $fields[$fieldName]['USER_TYPE']['BASE_TYPE'] === 'file')
				{
					foreach($oldData[$fieldName] as $fileId)
					{
						if(is_numeric($fileId) && !in_array($fileId, $values))
						{
							\CFile::Delete($fileId);
						}
					}
				}
			}

			$storage = new MultipleValueStorage(
				$connection,
				$utmTableName,
				static fn() => ORM\Entity::getInstance($typeDataClass::getUtmEntityClassName(static::getEntity(), $fields[$fieldName])),
				(int)$type['ID'],
				(int)$fields[$fieldName]['ID'],
			);
			$storage->save((int)$id, $values, (bool)$isUpdate);
		}

		return $result;
	}

	public static function onBeforeAdd(Event $event): ORM\EventResult
	{
		return static::modifyValuesBeforeSave($event->getParameter('id'), $event->getParameter('fields'));
	}

	public static function onAfterAdd(Event $event): ORM\EventResult
	{
		return static::saveMultipleValues($event->getParameter('id'), $event->getParameter('fields'));
	}

	public static function onBeforeUpdate(Event $event): ORM\EventResult
	{
		return static::modifyValuesBeforeSave($event->getParameter('id'), $event->getParameter('fields'), [
			'isUpdate' => true,
		]);
	}

	public static function onAfterUpdate(Event $event): ORM\EventResult
	{
		return static::saveMultipleValues($event->getParameter('id'), $event->getParameter('fields'), [
			'isUpdate' => true,
		]);
	}

	protected static function finalizeUserFieldsAfterOwnerSave(
		EntityObject $object,
		array &$fields,
		array &$ufdata,
		int $valueId,
		bool $isUpdate,
	): void
	{
		parent::finalizeUserFieldsAfterOwnerSave($object, $fields, $ufdata, $valueId, $isUpdate);

		$userFieldManager = UserFieldHelper::getInstance()->getManager();
		if ($userFieldManager === null || $valueId < 1)
		{
			return;
		}

		$userFields = $userFieldManager->getUserFields(static::getItemUserFieldEntityId());
		$selected = [];
		foreach ($fields as $fieldName => $value)
		{
			$userField = $userFields[$fieldName] ?? null;
			if ($userField !== null && PostSaveCallback::hasTransformer($userField, $isUpdate))
			{
				$selected[$fieldName] = $value;
			}
		}
		if ($selected === [])
		{
			return;
		}

		$final = static::convertValuesAfterSave($selected, $userFields, $valueId, $isUpdate, $object);
		$final = array_filter(
			$final,
			static fn(mixed $value, string $fieldName): bool => $value !== $fields[$fieldName],
			ARRAY_FILTER_USE_BOTH,
		);
		if ($final === [])
		{
			return;
		}

		$result = static::updateMulti([$valueId], $final, true);
		if (!$result->isSuccess())
		{
			throw new Main\SystemException(implode('; ', $result->getErrorMessages()));
		}

		foreach ($final as $fieldName => $value)
		{
			$fields[$fieldName] = $value;
			$object->sysSetValue($fieldName, $value);
		}
	}

	public static function onBeforeDelete(Event $event): ORM\EventResult
	{
		if ($oldData = static::getByPrimary($event->getParameter('id'))->fetch())
		{
			static::getTemporaryStorage()->saveData($event->getParameter('id'), $oldData);
		}

		return new Main\ORM\EventResult();
	}

	public static function onAfterDelete(Event $event): ORM\EventResult
	{
		$result = new Main\ORM\EventResult();
		$oldData = static::getTemporaryStorage()->getData($event->getParameter('id'));
		if ($oldData === null)
		{
			return $result;
		}

		$id = static::getTemporaryStorage()->getIdByPrimary($event->getParameter('id'));
		$userFieldManager = UserFieldHelper::getInstance()->getManager();
		$type = static::getType();
		$connection = Main\Application::getConnection();
		$helper = $connection->getSqlHelper();
		[$factory] = UserFieldHelper::getInstance()->parseUserFieldEntityId(static::getItemUserFieldEntityId());
		/** @var TypeFactory $factory */
		$typeDataClass = $factory->getTypeDataClass();

		$fields = $userFieldManager->getUserFields(static::getItemUserFieldEntityId());
		foreach ($fields as $name => $field)
		{
			$values = $oldData[$name] ?? [];
			$values = is_array($values) ? array_values($values) : [$values];
			UserFieldHelper::cleanupUserFieldValuesBeforeDelete($field, $values);
		}

		foreach ($oldData as $k => $v)
		{
			$userfield = $fields[$k];

			// remove multi values
			if ($userfield['MULTIPLE'] == 'Y')
			{
				$utmTableName = $typeDataClass::getMultipleValueTableName($type, $userfield);

				try
				{
					$connection->query(sprintf(
						'DELETE FROM %s WHERE %s = %d',
						$helper->quote($utmTableName), $helper->quote('ID'), $id
					));
				}
				catch(Main\DB\SqlQueryException $e)
				{
					$result->addError(new ORM\EntityError($e->getMessage()));
				}
			}

		}

		return $result;
	}

	/**
	 * Convert values of user fields using their callback.
	 *
	 * @param array $data
	 * @param array $userFields
	 * @return array
	 */
	protected static function convertValuesBeforeSave(array $data, array $userFields): array
	{
		foreach ($data as $k => $v)
		{
			if (static::isOwnField($k))
			{
				continue;
			}

			$userField = $userFields[$k];
			$className = $userField['USER_TYPE']['CLASS_NAME'] ?? null;

			if (
				$userField['MULTIPLE'] === 'Y'
				&& is_array($v)
				&& is_callable([$className, 'onBeforeSaveAll'])
			)
			{
				$data[$k] = call_user_func_array(
					[$className, 'onBeforeSaveAll'],
					[$userField, $v],
				);

				continue;
			}

			if ($userField['MULTIPLE'] == 'N')
			{
				$inputValue = [$v];
			}
			else
			{
				$inputValue = $v;
			}

			$tmpValue = [];

			foreach ($inputValue as $singleValue)
			{
				$tmpValue[] = static::convertSingleValueBeforeSave($singleValue, $userField);
			}

			// write value back
			if ($userField['MULTIPLE'] == 'N')
			{
				$data[$k] = $tmpValue[0];
			}
			else
			{
				// remove empty (false) values
				$tmpValue = array_filter($tmpValue, ['static', 'isNotNull']);

				$data[$k] = $tmpValue;
				$multiValues[$k] = $tmpValue;
			}
		}

		return $data;
	}

	protected static function convertValuesAfterSave(
		array $data,
		array $userFields,
		int $valueId,
		bool $isUpdate = false,
		?EntityObject $object = null,
	): array
	{
		$userId = $object?->authContext?->getUserId() ?: false;
		foreach ($data as $fieldName => $value)
		{
			$userField = $userFields[$fieldName] ?? null;
			if ($userField === null || !PostSaveCallback::hasTransformer($userField, $isUpdate))
			{
				continue;
			}

			$data[$fieldName] = PostSaveCallback::convert(
				$userField, $value, $valueId, $isUpdate, $userId, $object,
			);
		}

		return $data;
	}

	/**
	 * Modify value before save.
	 * @param mixed $value Value for converting.
	 * @param array $userField Field array.
	 * @return mixed
	 */
	protected static function convertSingleValueBeforeSave($value, array $userField)
	{
		if (!isset($userField['USER_TYPE']) || !is_array($userField['USER_TYPE']))
		{
			$userField['USER_TYPE'] = array();
		}
		elseif (
			isset($userField['USER_TYPE']['BASE_TYPE'])
			&& $userField['USER_TYPE']['BASE_TYPE'] === 'datetime'
		)
		{
			$useTimezone = isset($userField['SETTINGS']['USE_TIMEZONE']) && $userField['SETTINGS']['USE_TIMEZONE'] === 'Y';

			if ($useTimezone)
			{
				if ($value instanceof Main\Type\DateTime)
				{
					$value = $value::createFromUserTime($value->format(Main\Type\DateTime::getFormat()));
				}
				elseif (is_string($value) && Main\Type\DateTime::isCorrect($value))
				{
					$value = Main\Type\DateTime::createFromUserTime($value);
				}
			}
			else
			{
				if (is_string($value) && Main\Type\DateTime::isCorrect($value))
				{
					$value = new Main\Type\DateTime($value);
				}
				if ($value instanceof Main\Type\DateTime)
				{
					$value->disableUserTime();
				}
			}
		}

		if (
			isset($userField['USER_TYPE']['CLASS_NAME']) &&
			is_callable(array($userField['USER_TYPE']['CLASS_NAME'], 'onbeforesave'))
		)
		{
			$value = call_user_func_array(
				array($userField['USER_TYPE']['CLASS_NAME'], 'onbeforesave'), array($userField, $value)
			);
		}

		if (static::isNotNull($value))
		{
			return $value;
		}
		elseif (
				isset($userField['USER_TYPE']['BASE_TYPE']) &&
				(
					$userField['USER_TYPE']['BASE_TYPE'] == 'int' ||
					$userField['USER_TYPE']['BASE_TYPE'] == 'double'
				)
		)
		{
			return null;
		}
		else
		{
			return false;
		}
	}

	protected static function isNotNull($value): bool
	{
		return !($value === null || $value === false || $value === '');
	}

	public static function isOwnField(string $fieldName): bool
	{
		return array_key_exists($fieldName, static::getOwnFieldNames());
	}

	/**
	 * Returns list of field names that are not user fields.
	 *
	 * @return array
	 */
	public static function getOwnFieldNames(): array
	{
		static $fields;
		if($fields === null)
		{
			$fields = [];

			foreach(static::getMap() as $field)
			{
				$fields[$field->getName()] = $field->getName();
			}
		}

		return $fields;
	}

	public static function getUserFieldValues(int $id, array $userFields): ?array
	{
		$data = static::getList([
			'select' => array_keys($userFields),
			'filter' => [
				'=ID' => $id,
			]
		])->fetch();

		if (is_array($data))
		{
			return $data;
		}

		return null;
	}

	public static function updateUserFieldValues(int $id, array $fields): Main\Result
	{
		return static::update($id, $fields);
	}

	public static function deleteUserFieldValues(int $id): Main\Result
	{
		$fields = [];
		$userFields = UserFieldHelper::getInstance()->getManager()->GetUserFields(static::getItemUserFieldEntityId());
		foreach($userFields as $userField)
		{
			$fields[$userField['FIELD_NAME']] = null;
		}

		return static::update($id, $fields);
	}
}
