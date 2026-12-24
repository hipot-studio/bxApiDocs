<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Entity;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Factory;

/**
 * Appending to a multiple field of an item instead of overwriting it.
 *
 * A caller that does not know the whole value of a field must not build it: an item of the CRM list
 * carries only the primary client of each type (\Bitrix\CrmMobile\Kanban\Kanban::prepareAdditionalFields),
 * so a union built there would silently unbind the contacts the user has never seen. Such a caller
 * sends what it wants to add and names the field; the current value is taken here, from the item of
 * the very same request, right before the update operation.
 *
 * A multiple field is appended to. A single field is only filled: the sent value is saved while the field
 * is empty and dropped from the save while it holds a value, as the caller may not see the bound one.
 * A named field that cannot be appended to — unknown, disabled or holding something other than a list —
 * is dropped from the save as well. So a wrong name costs a field that has not been saved, never a field
 * that has been overwritten.
 */
final class MultipleFieldAppender
{
	/**
	 * @param array $data fields of the save as the caller has sent them
	 * @param array $fieldNames names of the fields of `$data` to add to instead of overwriting
	 * @return array
	 */
	public static function append(Factory $factory, Item $entity, array $data, array $fieldNames): array
	{
		// a nested name comes only from a forged request and names no field
		$fieldNames = array_filter(
			$fieldNames,
			static fn (mixed $name): bool => is_scalar($name) || $name instanceof \Stringable,
		);
		$fieldNames = array_unique(array_map('strval', $fieldNames));

		foreach ($fieldNames as $fieldName)
		{
			if (!array_key_exists($fieldName, $data))
			{
				continue;
			}

			$field = $factory->getFieldsCollection()->getField($fieldName);
			if (!$field || $entity->isFieldDisabled($fieldName) || !$entity->hasField($fieldName))
			{
				unset($data[$fieldName]);

				continue;
			}

			$currentValue = $entity->get($fieldName);
			if (!$field->isMultiple())
			{
				if (!in_array($currentValue, [null, 0, '', []], true))
				{
					unset($data[$fieldName]);
				}

				continue;
			}

			// a field with no value of its own has nothing to lose: what the caller sends is the whole value
			$currentValue ??= [];
			if (!is_array($currentValue))
			{
				unset($data[$fieldName]);

				continue;
			}

			// a nested value is not an element of the field, and it breaks the deduplication
			$sentValue = array_filter((array)$data[$fieldName], 'is_scalar');
			$data[$fieldName] = array_values(array_unique(array_merge($currentValue, $sentValue)));
		}

		return $data;
	}
}
