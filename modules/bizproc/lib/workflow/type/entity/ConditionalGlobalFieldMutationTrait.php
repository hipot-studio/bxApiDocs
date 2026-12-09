<?php

namespace Bitrix\Bizproc\Workflow\Type\Entity;

use Bitrix\Bizproc\Workflow\Template\DeleteByFilterAndCountTrait;
use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Main\ORM\Data\UpdateResult;

trait ConditionalGlobalFieldMutationTrait
{
	use UpdateByFilterTrait;
	use DeleteByFilterAndCountTrait;

	public static function updateByPropertyIfVisibility(
		string $id,
		array $property,
		string $expectedVisibility,
		?int $userId = null,
	): UpdateResult
	{
		$fields = static::prepareFieldsByProperty($property, $userId);
		unset(
			$fields['CREATED_BY'],
			$fields['CREATED_DATE'],
			$fields['PROPERTY_TYPE'],
			$fields['IS_REQUIRED'],
			$fields['IS_MULTIPLE'],
			$fields['VISIBILITY'],
		);

		$result = new UpdateResult();
		$result->setPrimary(['ID' => $id]);
		static::checkFields($result, ['ID' => $id], $fields);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$entity = static::getEntity();
		$fieldsToDb = $fields;
		foreach ($fieldsToDb as $fieldName => $value)
		{
			$field = $entity->getField($fieldName);
			$fieldsToDb[$fieldName] = $field->modifyValueBeforeSave($value, $fields);
		}
		$fieldsToDb = static::replaceFieldName($fieldsToDb);
		if ($fieldsToDb)
		{
			static::updateByFilter(['=ID' => $id, '=VISIBILITY' => $expectedVisibility], $fieldsToDb);
			$result->setAffectedRowsCount($entity->getConnection());
			static::cleanCache();
		}

		return $result;
	}

	public static function deleteIfVisibility(string $id, string $expectedVisibility): bool
	{
		$deleted = static::deleteByFilterAndCount(['=ID' => $id, '=VISIBILITY' => $expectedVisibility]) === 1;
		static::cleanCache();

		return $deleted;
	}
}
