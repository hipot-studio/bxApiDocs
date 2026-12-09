<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Helper;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;

/**
 * The one place of `FOR UPDATE` in bizproc: the ORM has no locking read, so the SELECT of an ORM query gets the
 * lock suffix here and nowhere else.
 *
 * The query is kept to one table: no references, expressions, aggregates, DISTINCT, GROUP BY or LIMIT, because
 * PostgreSQL refuses most of them together with `FOR UPDATE`. Outside a transaction the lock is released at once.
 */
final class RowLockHelper
{
	/**
	 * Selects the rows matching the filter and locks them until the end of the current transaction.
	 *
	 * @param class-string<DataManager> $dataClass
	 * @param array|ConditionTree $filter a non-empty filter: locking the whole table is never intended
	 * @param list<string> $select names of scalar fields of the map
	 * @return list<array<string, mixed>> raw rows keyed by the names of the fields
	 * @throws ArgumentException
	 */
	public static function lockRows(string $dataClass, array|ConditionTree $filter, array $select): array
	{
		if (!is_subclass_of($dataClass, DataManager::class))
		{
			throw new ArgumentException('Data class must be a subclass of DataManager.', 'dataClass');
		}

		if (self::isEmptyFilter($filter))
		{
			throw new ArgumentException('Locking by empty filter is not allowed.', 'filter');
		}

		$entity = $dataClass::getEntity();
		self::assertScalarSelect($entity, $select);

		$query = $dataClass::query()->setSelect($select);
		if ($filter instanceof ConditionTree)
		{
			$query->where($filter);
		}
		else
		{
			$query->setFilter($filter);
		}

		return $entity->getConnection()->query($query->getQuery() . ' FOR UPDATE')->fetchAll();
	}

	private static function isEmptyFilter(array|ConditionTree $filter): bool
	{
		if ($filter instanceof ConditionTree)
		{
			return !$filter->hasConditions();
		}

		unset($filter['LOGIC']);

		return empty($filter);
	}

	/**
	 * @throws ArgumentException
	 */
	private static function assertScalarSelect(Entity $entity, array $select): void
	{
		if (empty($select))
		{
			throw new ArgumentException('Select must not be empty.', 'select');
		}

		foreach ($select as $key => $fieldName)
		{
			$isScalar =
				is_int($key)
				&& is_string($fieldName)
				&& $entity->hasField($fieldName)
				&& $entity->getField($fieldName) instanceof ScalarField
			;
			if (!$isScalar)
			{
				throw new ArgumentException('Select must hold only names of scalar fields of the entity.', 'select');
			}
		}
	}
}
