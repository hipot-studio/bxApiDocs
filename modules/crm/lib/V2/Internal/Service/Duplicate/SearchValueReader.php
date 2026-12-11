<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Item;
use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Model\FieldContentTypeTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;

class SearchValueReader
{
	public const MAX_VALUE_LENGTH = 1000;
	private const BATCH_VALUE_LIMIT = 1024;
	private const BATCH_BYTE_LIMIT = 2097152;

	public function __construct(public readonly int $pageSize = 64)
	{
		if ($pageSize < 1 || $pageSize > 64)
		{
			throw new \InvalidArgumentException('Duplicate value page must contain between 1 and 64 values');
		}
	}

	/** @return string[] Values are bounded before being transferred or deserialized. */
	public function readPage(int $entityTypeId, int $entityId, string $fieldId, int $offset): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		$field = $factory?->getFieldsCollection()->getField($fieldId);
		if ($field === null)
		{
			return [];
		}
		$connection = Application::getConnection();
		if ($field->isMultiple())
		{
			[$table, $column, $owner, $filter] = $this->multipleStorage($entityTypeId, $fieldId);
			$text = $this->textExpression($column);
			$order = $connection->getType() === 'pgsql' ? $text . ' COLLATE "C"' : 'BINARY ' . $column;
			$sql = "SELECT {$column} AS VALUE FROM {$table} WHERE {$owner} = {$entityId}{$filter}"
				. ' AND CHAR_LENGTH(' . $text . ') <= ' . self::MAX_VALUE_LENGTH
				. " ORDER BY {$order} LIMIT {$this->pageSize} OFFSET " . max(0, $offset);
		}
		else
		{
			if ($offset > 0)
			{
				return [];
			}
			$value = $this->readScalarPage($entityTypeId, [$entityId], [$fieldId])[$entityId][$fieldId] ?? null;

			return $value === null ? [] : [(string)$value];
		}

		$values = [];
		$result = $connection->query($sql);
		while ($row = $result->fetch())
		{
			if ($row['VALUE'] !== null)
			{
				$values[] = (string)$row['VALUE'];
			}
		}

		return $values;
	}

	/** @return array<int, array<string, string[]|null>> Null marks a field requiring durable paging. */
	public function readBatch(int $entityTypeId, array $entityIds, array $fieldIds): array
	{
		if ($entityIds === [])
		{
			return [];
		}
		if (count($entityIds) > 64)
		{
			throw new \InvalidArgumentException('Duplicate value batch cannot exceed 64 records');
		}
		$factory = Container::getInstance()->getFactory($entityTypeId);
		$values = [];
		$scalarFields = [];
		$remainingValues = self::BATCH_VALUE_LIMIT;
		$remainingBytes = self::BATCH_BYTE_LIMIT;
		$connection = Application::getConnection();
		foreach (array_unique($fieldIds) as $fieldId)
		{
			$field = $factory->getFieldsCollection()->getField($fieldId);
			if (!$field?->isMultiple())
			{
				$scalarFields[] = $fieldId;

				continue;
			}
			foreach ($entityIds as $id)
			{
				$values[$id][$fieldId] = [];
			}
			[$table, $column, $owner, $filter] = $this->multipleStorage($entityTypeId, $fieldId);
			$ids = implode(',', array_map('intval', $entityIds));
			$text = $this->textExpression($column);
			$eligible = "{$owner} IN ({$ids}){$filter} AND CHAR_LENGTH({$text}) <= " . self::MAX_VALUE_LENGTH;
			// The count guard and payload share one SQL snapshot, including concurrent field growth.
			$sql = "SELECT s.OWNER_ID, s.CNT, budget.BYTES AS PAYLOAD_BYTES, budget.CNT AS PAYLOAD_COUNT, "
				. "v.{$column} AS VALUE FROM "
				. "(SELECT {$owner} AS OWNER_ID, COUNT(*) AS CNT FROM {$table} WHERE {$eligible}"
				. " GROUP BY {$owner}) s CROSS JOIN (SELECT COUNT(*) AS CNT, "
				. "COALESCE(SUM(OCTET_LENGTH({$text})), 0) AS BYTES FROM {$table} WHERE {$eligible}) budget"
				. " LEFT JOIN {$table} v ON v.{$owner} = s.OWNER_ID"
				. " AND budget.BYTES <= {$remainingBytes} AND budget.CNT <= {$remainingValues}"
				. " AND s.CNT <= {$this->pageSize} AND " . str_replace(
					[$owner, $column], ['v.' . $owner, 'v.' . $column], $eligible,
				)
				. ' LIMIT ' . (64 * $this->pageSize + 64);
			$bytesRead = 0;
			$valuesRead = 0;
			$result = $connection->query($sql);
			while ($row = $result->fetch())
			{
				$id = (int)$row['OWNER_ID'];
				if ((int)$row['CNT'] > $this->pageSize
					|| (int)$row['PAYLOAD_BYTES'] > $remainingBytes
					|| (int)$row['PAYLOAD_COUNT'] > $remainingValues
				)
				{
					$values[$id][$fieldId] = null;
				}
				elseif ($row['VALUE'] !== null)
				{
					$value = (string)$row['VALUE'];
					$values[$id][$fieldId][] = $value;
					$bytesRead += strlen($value);
					++$valuesRead;
				}
			}
			$remainingBytes -= $bytesRead;
			$remainingValues -= $valuesRead;
		}
		if ($scalarFields !== [])
		{
			foreach ($this->readScalarPage($entityTypeId, $entityIds, $scalarFields) as $id => $fields)
			{
				foreach ($fields as $fieldId => $value)
				{
					$values[$id][$fieldId] = $value === null ? [] : [$value];
				}
			}
		}

		return $values;
	}

	/** @return array{string, string, string, string} Quoted table, value, owner and field predicate. */
	private function multipleStorage(int $entityTypeId, string $fieldId): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		$class = $factory->getDataClass();
		$userField = $factory->getFieldsCollection()->getField($fieldId)->getUserField();
		$helper = Application::getConnection()->getSqlHelper();
		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId))
		{
			return [
				$helper->quote(TypeTable::getMultipleValueTableName($class::getType(), $userField)),
				$helper->quote('VALUE'), $helper->quote('ID'), '',
			];
		}
		$entity = \Bitrix\Main\ORM\Entity::getInstance($class::getEntity()->getFullName() . 'Utm');

		return [
			$helper->quote($entity->getDBTableName()),
			$helper->quote($entity->getField($fieldId)->getColumnName()),
			$helper->quote('VALUE_ID'), ' AND FIELD_ID = ' . (int)$userField['ID'],
		];
	}

	private function textExpression(string $column): string
	{
		return Application::getConnection()->getType() === 'pgsql'
			? "CAST({$column} AS text)"
			: "CAST({$column} AS CHAR)";
	}

	/** @return array<int, array<string, string|null>> */
	public function readScalarPage(int $entityTypeId, array $entityIds, array $fieldIds): array
	{
		if ($entityIds === [])
		{
			return [];
		}
		if (count($entityIds) > 64)
		{
			throw new \InvalidArgumentException('Duplicate scalar page cannot exceed 64 records');
		}
		$factory = Container::getInstance()->getFactory($entityTypeId);
		$class = $factory->getDataClass();
		$query = $class::query()->setSelect(['ID'])->whereIn('ID', $entityIds)->setLimit(64);
		$aliases = [];
		$formatted = [];
		$connection = Application::getConnection();
		foreach (array_unique($fieldIds) as $index => $fieldId)
		{
			$field = $factory->getFieldsCollection()->getField($fieldId);
			if ($field === null)
			{
				continue;
			}
			if ($factory->getFlexibleContentTypeFields()->hasField($fieldId))
			{
				$formatted[] = $fieldId;

				continue;
			}
			$name = $factory->getEntityFieldNameByMap($fieldId);
			$ormField = $class::getEntity()->getField($name);
			if ($ormField instanceof Reference)
			{
				$name .= '.VALUE';
			}
			$alias = 'DUP_VALUE_' . $index;
			$text = $connection->getType() === 'pgsql' ? 'CAST(%s AS text)' : 'CAST(%s AS CHAR)';
			$query->registerRuntimeField(new ExpressionField(
				$alias,
				'CASE WHEN CHAR_LENGTH(' . $text . ') <= ' . self::MAX_VALUE_LENGTH . ' THEN %s ELSE NULL END',
				[$name, $name],
			));
			$query->addSelect($alias);
			$aliases[$alias] = $fieldId;
		}
		$values = [];
		$existingIds = [];
		foreach ($query->fetchAll() as $row)
		{
			$id = (int)$row['ID'];
			$existingIds[] = $id;
			foreach ($aliases as $alias => $fieldId)
			{
				$values[$id][$fieldId] = $row[$alias] === null ? null : (string)$row[$alias];
			}
		}
		if ($formatted !== [] && $existingIds !== [])
		{
			foreach ($this->readFormattedFields($factory, $existingIds, $formatted) as $id => $fields)
			{
				foreach ($fields as $fieldId => $value)
				{
					$values[$id][$fieldId] = $value;
				}
			}
		}

		return $values;
	}

	/** @return array<int, array<string, string|null>> */
	private function readFormattedFields(Factory $factory, array $entityIds, array $fieldIds): array
	{
		$select = [Item::FIELD_NAME_ID];
		if ($factory->isFieldExists(Item::FIELD_NAME_CATEGORY_ID))
		{
			$select[] = Item::FIELD_NAME_CATEGORY_ID;
		}
		$items = $factory->getItems(['select' => $select, 'filter' => ['@ID' => $entityIds]]);
		$byId = [];
		foreach ($items as $item)
		{
			$byId[$item->getId()] = $item;
		}
		FieldContentTypeTable::loadForMultipleItems($factory->getEntityTypeId(), array_keys($byId));
		$class = $factory->getDataClass();
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$raw = $helper->quote('DUP_FORMATTED_RAW');
		$bytes = $helper->quote('DUP_FORMATTED_BYTES');
		$count = $helper->quote('DUP_FORMATTED_COUNT');
		$remainingBytes = self::BATCH_BYTE_LIMIT;
		$remainingValues = self::BATCH_VALUE_LIMIT;
		$values = [];
		foreach ($fieldIds as $fieldId)
		{
			$name = $factory->getEntityFieldNameByMap($fieldId);
			$query = $class::query()
				->registerRuntimeField(new ExpressionField('DUP_FORMATTED_RAW', '%s', [$name]))
				->setSelect(['ID', 'DUP_FORMATTED_RAW'])
				->whereIn('ID', $entityIds)
				->setLimit(64)
			;
			$source = $query->getQuery();
			$totals = "SELECT COUNT(*) AS {$count}, COALESCE(SUM(OCTET_LENGTH("
				. $helper->castToChar($raw) . ")), 0) AS {$bytes} FROM ({$source}) DUP_FORMATTED_LENGTHS";
			// The aggregate guard and raw projection share a snapshot, including concurrent field growth.
			$sql = 'SELECT V.' . $helper->quote('ID') . ", T.{$bytes}, T.{$count}, CASE WHEN "
				. "T.{$bytes} <= {$remainingBytes} AND T.{$count} <= {$remainingValues} THEN V.{$raw} ELSE NULL END AS "
				. $helper->quote('DUP_FORMATTED_VALUE') . " FROM ({$source}) V CROSS JOIN ({$totals}) T";
			$result = $connection->query($sql);
			$checked = false;
			$overflow = false;
			while ($row = $result->fetch())
			{
				if (!$checked)
				{
					$overflow = (int)$row['DUP_FORMATTED_BYTES'] > $remainingBytes
						|| (int)$row['DUP_FORMATTED_COUNT'] > $remainingValues;
					if (!$overflow)
					{
						$remainingBytes -= (int)$row['DUP_FORMATTED_BYTES'];
						$remainingValues -= (int)$row['DUP_FORMATTED_COUNT'];
					}
					$checked = true;
				}
				$id = (int)$row['ID'];
				$item = $byId[$id] ?? null;
				if ($overflow)
				{
					// Long raw HTML can still yield a short value; retain the single-field fallback.
					$item = $factory->getItem($id, ['ID', $fieldId]);
				}
				elseif ($item !== null)
				{
					$item->set($fieldId, $row['DUP_FORMATTED_VALUE']);
				}
				$value = $item === null ? null : (string)$item->get($fieldId);
				$values[$id][$fieldId] = $value !== null && mb_strlen($value, 'UTF-8') <= self::MAX_VALUE_LENGTH
					? $value
					: null;
				$item?->unset($fieldId);
				unset($item, $value);
			}
		}

		return $values;
	}
}
