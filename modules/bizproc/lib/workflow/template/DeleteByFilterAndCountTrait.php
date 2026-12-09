<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Workflow\Template;

use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

/**
 * Conditional delete over the raw table: the rows are dropped only while the filter still matches, and the count
 * tells a delete that happened from a delete that had nothing to take.
 *
 * The counterpart of {@see UpdateByFilterTrait} for the delete side. Unlike
 * {@see \Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait} it answers with the number of the deleted rows.
 * Neither the ORM cache of the entity is cleaned nor events are sent: the caller owns both.
 */
trait DeleteByFilterAndCountTrait
{
	/**
	 * An empty filter deletes nothing and does not reach the database.
	 *
	 * @return int number of rows actually deleted
	 */
	public static function deleteByFilterAndCount(array|ConditionTree $filter): int
	{
		// the builder gives no WHERE part at all for an empty filter
		if ($filter instanceof ConditionTree ? !$filter->hasConditions() : empty($filter))
		{
			return 0;
		}

		$entity = static::getEntity();
		$where = (string)Query::buildFilterSql($entity, $filter);

		if (trim($where) === '')
		{
			return 0;
		}

		$connection = $entity->getConnection();
		$helper = $connection->getSqlHelper();

		// the WHERE is glued as a string: a SqlExpression template would parse the "?" of the escaped values
		$connection->queryExecute('DELETE FROM ' . $helper->quote(static::getTableName()) . ' WHERE ' . $where);

		return $connection->getAffectedRowsCount();
	}
}
