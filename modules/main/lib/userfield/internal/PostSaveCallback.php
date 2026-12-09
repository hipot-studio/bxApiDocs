<?php

namespace Bitrix\Main\UserField\Internal;

use Bitrix\Main\ORM\Objectify\EntityObject;

/** @internal */
final class PostSaveCallback
{
	private const PERSISTED_VALUES_KEY = 'main.userfield.persisted_values';

	public static function stagePersistedValue(EntityObject $object, string $fieldName, mixed $value): void
	{
		$values = $object->customData->get(self::PERSISTED_VALUES_KEY);
		$values = is_array($values) ? $values : [];
		$values[$fieldName] = $value;
		$object->customData->set(self::PERSISTED_VALUES_KEY, $values);
	}

	public static function takePersistedValues(EntityObject $object): array
	{
		$values = $object->customData->get(self::PERSISTED_VALUES_KEY);
		unset($object->customData[self::PERSISTED_VALUES_KEY]);

		return is_array($values) ? $values : [];
	}

	public static function clearPersistedValues(EntityObject $object): void
	{
		unset($object->customData[self::PERSISTED_VALUES_KEY]);
	}

	public static function hasTransformer(array $userField, bool $isUpdate): bool
	{
		$className = $userField['USER_TYPE']['CLASS_NAME'] ?? null;

		return is_callable([$className, $isUpdate ? 'onAfterUpdate' : 'onAfterAdd']);
	}

	public static function convert(
		array $userField,
		mixed $value,
		int $valueId,
		bool $isUpdate,
		int|false $userId = false,
		?EntityObject $object = null,
	): mixed
	{
		$userField['VALUE_ID'] = $valueId;
		$className = $userField['USER_TYPE']['CLASS_NAME'];
		$method = $isUpdate ? 'onAfterUpdate' : 'onAfterAdd';

		return $className::$method(
			$userField, $value, $userId, $object,
		);
	}
}
