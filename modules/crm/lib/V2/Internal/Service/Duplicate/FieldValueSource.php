<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Item;
use Bitrix\Crm\Model\LastCommunicationTable;
use Bitrix\Crm\Service\Factory;
use Bitrix\Main\ORM\Fields\Field;
use Bitrix\Main\ORM\Fields\Relations\Relation;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

/** Resolves scalar columns without joining unrelated multiple fields together. */
final class FieldValueSource
{
	/** @return array{string, Field, bool}|null */
	public function resolve(Factory $factory, string $fieldId): ?array
	{
		$dataClass = $factory->getDataClass();
		$entity = $dataClass::getEntity();
		$source = $factory->getEntityFieldNameByMap($fieldId);
		if (in_array($fieldId, LastCommunicationTable::getCodeList(), true))
		{
			$reference = 'DUPLICATE_' . $fieldId;
			if (!$entity->hasField($reference))
			{
				$entity->addField(new Reference(
					$reference,
					LastCommunicationTable::class,
					Join::on('this.ID', 'ref.ENTITY_ID')
						->where('ref.ENTITY_TYPE_ID', $factory->getEntityTypeId())
						->where('ref.TYPE', substr($fieldId, strlen(LastCommunicationTable::FIELD_PREFIX))),
				));
			}

			return [
				$reference . '.LAST_COMMUNICATION_TIME',
				LastCommunicationTable::getEntity()->getField('LAST_COMMUNICATION_TIME'),
				true,
			];
		}
		if ($fieldId === Item::FIELD_NAME_CONTACT_IDS || $fieldId === Item::FIELD_NAME_CONTACTS)
		{
			$source = Item::FIELD_NAME_CONTACT_BINDINGS;
		}
		if (!$entity->hasField($source))
		{
			return null;
		}
		$field = $entity->getField($source);
		if ($field instanceof Relation)
		{
			$column = match ($fieldId) {
				Item::FIELD_NAME_OBSERVERS => 'USER_ID',
				Item::FIELD_NAME_CONTACT_IDS, Item::FIELD_NAME_CONTACTS => 'CONTACT_ID',
				default => str_starts_with($fieldId, 'UTM_') ? 'VALUE' : 'ID',
			};
			return [$source . '.' . $column, $field->getRefEntity()->getField($column), true];
		}

		return [$source, $field, false];
	}
}
