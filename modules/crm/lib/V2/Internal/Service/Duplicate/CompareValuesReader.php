<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Factory;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;

/** Bounds transport and deserialization before handing values to display formatters. */
final class CompareValuesReader
{
	/** @return array<int, array<string, mixed>> */
	public function read(
		Factory $factory,
		array $ids,
		Field\Collection $fields,
		array $hiddenByEntity,
		ComparePayloadBudget $budget,
	): array
	{
		$values = [];
		foreach ($ids as $id)
		{
			$values[$id] = ['ID' => $id];
		}
		$dataClass = $factory->getDataClass();
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		foreach ($fields as $fieldId => $field)
		{
			// These fields are absent from Item::getData(), which is the comparison's raw contract.
			if (in_array($field->getType(), [Field::TYPE_CRM_MULTIFIELD, Field::TYPE_CRM_PRODUCT_ROW], true))
			{
				continue;
			}
			$visibleIds = array_values(array_filter($ids, static fn(int $id): bool => !in_array(
				$fieldId, $hiddenByEntity[$id] ?? [], true,
			)));
			if ($visibleIds === [])
			{
				continue;
			}
			$source = (new FieldValueSource())->resolve($factory, $fieldId);
			if ($source === null)
			{
				throw new CompareLimitExceededException();
			}
			[$path, $ormField, $isRelation] = $source;
			if (
				$isRelation
				&& $fieldId !== Item::FIELD_NAME_OBSERVERS
				&& !str_starts_with($fieldId, 'UTM_')
				&& !str_starts_with($fieldId, 'LAST_COMMUNICATION_')
			)
			{
				continue;
			}
			$length = 'OCTET_LENGTH(' . $helper->castToChar('%s') . ')';
			$query = $dataClass::query()
				->registerRuntimeField(new ExpressionField('VALUE_BYTES', $length, [$path]))
				->setSelect(['ID', 'VALUE_BYTES'])
				->whereIn('ID', $visibleIds)
			;
			$bytes = $helper->quote('VALUE_BYTES');
			$totals = 'SELECT COUNT(*) AS ' . $helper->quote('PAYLOAD_COUNT')
				. ', COALESCE(SUM(' . $bytes . '), 0) AS ' . $helper->quote('PAYLOAD_BYTES')
				. ' FROM (' . $query->getQuery() . ') COMPARE_LENGTHS';
			$summary = $connection->query($totals)->fetch();
			$budget->check((int)$summary['PAYLOAD_COUNT'], (int)$summary['PAYLOAD_BYTES']);
			$guard = '(SELECT CASE WHEN ' . $helper->quote('PAYLOAD_BYTES') . ' <= ' . $budget->remainingBytes()
				. ' AND ' . $helper->quote('PAYLOAD_COUNT') . ' <= ' . $budget->remainingValues()
				. ' THEN 1 ELSE 0 END FROM (' . $totals . ') COMPARE_TOTALS)';
			$query = $dataClass::query()
				->registerRuntimeField(new ExpressionField('VALUE_BYTES', $length, [$path]))
				->setSelect(['ID', 'VALUE_BYTES'])
				->whereIn('ID', $visibleIds)
			;
			$query->registerRuntimeField(new ExpressionField(
				'BOUNDED_VALUE',
				'CASE WHEN ' . $guard . ' = 1 AND ' . $length . ' <= ' . $budget->remainingBytes()
					. ' THEN %s ELSE NULL END',
				[$path, $path],
			))->addSelect('BOUNDED_VALUE');
			$rows = $connection->query(
				'SELECT V.*, T.' . $helper->quote('PAYLOAD_BYTES') . ', T.' . $helper->quote('PAYLOAD_COUNT')
				. ' FROM (' . $query->getQuery() . ') V CROSS JOIN (' . $totals . ') T'
				. ' LIMIT ' . ($budget->remainingValues() + 1),
			);
			$checked = false;
			while ($row = $rows->fetch())
			{
				if (!$checked)
				{
					$budget->check((int)$row['PAYLOAD_COUNT'], (int)$row['PAYLOAD_BYTES']);
					$checked = true;
				}
				$raw = $row['BOUNDED_VALUE'];
				$count = 1;
				if ($field->isUserField() && $field->isMultiple() && $raw !== null && $raw !== '')
				{
					$count = (new SerializedValueCounter())->count($raw, $budget->remainingValues());
				}
				$budget->consume($count, (int)$row['VALUE_BYTES']);
				if ($isRelation && $raw === null)
				{
					continue;
				}
				$value = $raw;
				foreach ($ormField->getFetchDataModifiers() as $modifier)
				{
					$value = $modifier($value, $query, $row, $fieldId);
				}
				$value = $ormField->cast($value);
				$id = (int)$row['ID'];
				if ($fieldId === Item::FIELD_NAME_OBSERVERS)
				{
					if ($value !== null)
					{
						$values[$id][$fieldId][] = (int)$value;
					}
				}
				else
				{
					$values[$id][$fieldId] = $value;
				}
			}
		}

		return $values;
	}
}
