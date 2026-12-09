<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Repository\Catalog;

use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\CatalogUserTable;

class ReactionRepository
{
	public function setSelected(int $catalogItemId, int $userId, bool $selected): void
	{
		if (!$selected)
		{
			$this->clearReaction($catalogItemId, $userId);

			return;
		}

		$result = CatalogUserTable::addMerge([
			'USER_ID' => $userId,
			'CATALOG_ITEM_ID' => $catalogItemId,
			'IS_REACTED' => true,
		]);
		if (!$result->isSuccess())
		{
			throw new PersistenceException(implode('; ', $result->getErrorMessages()));
		}
	}

	/** @return array<int, array{reactionCount: int, isReacted: bool}> */
	public function getStates(array $catalogItemIds, int $userId): array
	{
		$states = [];
		foreach (array_chunk(array_values(array_unique(array_map('intval', $catalogItemIds))), 200) as $ids)
		{
			foreach ($ids as $id)
			{
				$states[$id] = ['reactionCount' => 0, 'isReacted' => false];
			}
			$rows = CatalogUserTable::query()
				->setSelect([
					'CATALOG_ITEM_ID',
					'REACTION_COUNT',
					'IS_REACTED_BY_USER',
				])
				->registerRuntimeField(new ExpressionField('REACTION_COUNT', 'COUNT(*)'))
				->registerRuntimeField(new ExpressionField('IS_REACTED_BY_USER',
					'MAX(CASE WHEN %s = ' . $userId . ' THEN 1 ELSE 0 END)', ['USER_ID']))
				->whereIn('CATALOG_ITEM_ID', $ids)
				->where('IS_REACTED', true)
				->setGroup(['CATALOG_ITEM_ID'])
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$states[(int)$row['CATALOG_ITEM_ID']] = [
					'reactionCount' => (int)$row['REACTION_COUNT'],
					'isReacted' => (bool)$row['IS_REACTED_BY_USER'],
				];
			}
		}

		return $states;
	}

	private function clearReaction(int $catalogItemId, int $userId): void
	{
		$tableName = CatalogUserTable::getTableName();
		$where = Query::buildFilterSql(CatalogUserTable::getEntity(), [
			'=CATALOG_ITEM_ID' => $catalogItemId,
			'=USER_ID' => $userId,
			'=IS_REACTED' => true,
		]);
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		[$update, $binds] = $helper->prepareUpdate($tableName, ['IS_REACTED' => 'N']);
		$connection->queryExecute('UPDATE ' . $helper->quote($tableName) . " SET {$update} WHERE {$where}", $binds);
		CatalogUserTable::cleanCache();
	}
}
