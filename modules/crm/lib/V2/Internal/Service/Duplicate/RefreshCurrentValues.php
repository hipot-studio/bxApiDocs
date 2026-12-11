<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Service\Factory;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;

/** Checks serialized UF payloads before deserializing them into item values. */
final class RefreshCurrentValues
{
	/** @return array<int, array<string, mixed>> */
	public function read(Factory $factory, array $ids, array $fieldIds, RefreshPayloadBudget $budget): array
	{
		$values = [];
		$dataClass = $factory->getDataClass();
		$helper = Application::getConnection()->getSqlHelper();
		foreach ($fieldIds as $fieldId)
		{
			$field = $factory->getFieldsCollection()->getField($fieldId);
			$sourceField = $factory->getEntityFieldNameByMap($fieldId);
			if (!$dataClass::getEntity()->hasField($sourceField))
			{
				throw new ResultRefreshLimitExceededException();
			}
			$length = 'OCTET_LENGTH(' . $helper->castToChar('%s') . ')';
			// A filter on a multiple UF may become EXISTS in ORM. Filter the value rows outside it.
			$query = $dataClass::query()
				->registerRuntimeField(new ExpressionField('VALUE_BYTES', $length, [$sourceField]))
				->registerRuntimeField(new ExpressionField(
					'VALUE_LENGTH', 'CHAR_LENGTH(' . $helper->castToChar('%s') . ')', [$sourceField],
				))
				->setSelect(['ID', 'VALUE_BYTES', 'VALUE_LENGTH'])
				->whereIn('ID', $ids)
			;
			$source = '(' . $query->getQuery() . ') REFRESH_VALUES';
			$lengthColumn = $helper->quote('VALUE_LENGTH');
			$bytesColumn = $helper->quote('VALUE_BYTES');
			$predicate = " WHERE {$bytesColumn} IS NOT NULL";
			if (!$field->isMultiple())
			{
				$predicate .= " AND {$lengthColumn} <= 1000";
			}
			$connection = Application::getConnection();
			$totals = 'SELECT COUNT(*) AS ' . $helper->quote('PAYLOAD_COUNT')
				. ', SUM(' . $bytesColumn . ') AS ' . $helper->quote('PAYLOAD_BYTES')
				. ' FROM ' . $source . $predicate;
			$summary = $connection->query($totals)->fetch();
			$budget->check((int)$summary['PAYLOAD_COUNT'], (int)$summary['PAYLOAD_BYTES']);

			// Apply the same-statement total guard before MySQL 5.6 can materialize payload columns.
			$guard = '(SELECT CASE WHEN ' . $helper->quote('PAYLOAD_BYTES') . ' <= ' . $budget->remainingBytes()
				. ' AND ' . $helper->quote('PAYLOAD_COUNT') . ' <= ' . $budget->remainingValues()
				. ' THEN 1 ELSE 0 END FROM (' . $totals . ') REFRESH_TOTALS)';
			$valueGuard = $guard . ' = 1';
			$valueFields = [$sourceField];
			if (!$field->isMultiple())
			{
				$valueGuard .= ' AND CHAR_LENGTH(' . $helper->castToChar('%s') . ') <= 1000';
				$valueFields[] = $sourceField;
			}
			$valueGuard .= ' AND ' . $length . ' <= ' . $budget->remainingBytes();
			$valueFields[] = $sourceField;
			$query = $dataClass::query()
				->registerRuntimeField(new ExpressionField('VALUE_BYTES', $length, [$sourceField]))
				->registerRuntimeField(new ExpressionField(
					'VALUE_LENGTH', 'CHAR_LENGTH(' . $helper->castToChar('%s') . ')', [$sourceField],
				))
				->registerRuntimeField(new ExpressionField(
					'BOUNDED_VALUE',
					'CASE WHEN ' . $valueGuard . ' THEN %s ELSE NULL END',
					$valueFields,
				))
				->setSelect(['ID', 'VALUE_BYTES', 'VALUE_LENGTH', 'BOUNDED_VALUE'])
				->whereIn('ID', $ids)
			;
			$rawColumn = $helper->quote('BOUNDED_VALUE');
			$totalBytes = 'T.' . $helper->quote('PAYLOAD_BYTES');
			$totalCount = 'T.' . $helper->quote('PAYLOAD_COUNT');
			$rows = $connection->query(
				'SELECT V.' . $helper->quote('ID') . ', V.' . $bytesColumn
				. ', ' . $totalBytes . ', ' . $totalCount
				. ', V.' . $rawColumn . ' AS ' . $helper->quote('RAW_VALUE')
				. ' FROM (' . $query->getQuery() . ') V CROSS JOIN (' . $totals . ') T'
				. $predicate . ' LIMIT ' . ($budget->remainingValues() + 1),
			);
			$checked = false;
			while ($row = $rows->fetch())
			{
				if (!$checked)
				{
					$budget->check((int)$row['PAYLOAD_COUNT'], (int)$row['PAYLOAD_BYTES']);
					$checked = true;
				}
				$id = (int)$row['ID'];
				if ($field->isMultiple())
				{
					$raw = (string)$row['RAW_VALUE'];
					if ($raw === '' || $raw === 'N;')
					{
						continue;
					}
					if (!preg_match('/^a:([0-9]+):\{/', $raw, $matches))
					{
						throw new ResultRefreshLimitExceededException();
					}
					$budget->consume((int)$matches[1], strlen($raw));
					$elements = unserialize($raw, ['allowed_classes' => false, 'max_depth' => 2]);
					if (!is_array($elements))
					{
						throw new ResultRefreshLimitExceededException();
					}
					foreach ($elements as $element)
					{
						if (is_scalar($element) && mb_strlen((string)$element, 'UTF-8') <= 1000)
						{
							$values[$id][$fieldId][] = $element;
						}
					}
				}
				else
				{
					$budget->consume(1, (int)$row['VALUE_BYTES']);
					$values[$id][$fieldId] = $row['RAW_VALUE'];
				}
			}
		}

		return $values;
	}
}
