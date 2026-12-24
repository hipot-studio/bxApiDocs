<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Repository;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

final class ConditionalUpdater
{
	/**
	 * @param class-string<DataManager> $dataManager
	 */
	public function update(string $dataManager, ConditionTree $filter, array $fields): bool
	{
		if ($fields === [])
		{
			return false;
		}

		$entity = $dataManager::getEntity();
		$connection = $entity->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = $entity->getDBTableName();
		[$updateSql, $binds] = $sqlHelper->prepareUpdate($tableName, $fields);
		$filterSql = Query::buildFilterSql($entity, $filter);

		$connection->queryExecute(
			'UPDATE ' . $sqlHelper->quote($tableName) . ' SET ' . $updateSql . ' WHERE ' . $filterSql,
			$binds,
		);
		$dataManager::cleanCache();

		return $connection->getAffectedRowsCount() === 1;
	}
}
