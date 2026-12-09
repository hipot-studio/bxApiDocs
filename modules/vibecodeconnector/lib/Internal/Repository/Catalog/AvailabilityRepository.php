<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Repository\Catalog;

use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\CatalogItemTable;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\CatalogUserTable;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\HiddenTable;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\LastOpenedTable;

final class AvailabilityRepository
{
	/** @param int[] $userIds */
	public function recordAvailability(int $itemId, array $userIds, DateTime $occurredAt): void
	{
		$pairs = [];
		foreach (array_values(array_unique(array_map('intval', $userIds))) as $userId)
		{
			$pairs[] = [$itemId, $userId];
		}
		$this->mergeFirstAvailable($pairs, $occurredAt);
	}

	/** @param int[] $itemIds */
	public function recordUserAvailability(int $userId, array $itemIds, DateTime $occurredAt): void
	{
		$pairs = [];
		foreach (array_values(array_unique(array_map('intval', $itemIds))) as $itemId)
		{
			$pairs[] = [$itemId, $userId];
		}
		$this->mergeFirstAvailable($pairs, $occurredAt);
	}

	/**
	 * Keeps the first recorded date, so replays and backfills never move it.
	 *
	 * @param array<int, array{0: int, 1: int}> $pairs
	 */
	private function mergeFirstAvailable(array $pairs, DateTime $occurredAt): void
	{
		if ($pairs === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$tableName = CatalogUserTable::getTableName();
		$current = $helper->quote($tableName) . '.' . $helper->quote('FIRST_AVAILABLE_AT');
		$date = $helper->convertToDbDateTime($occurredAt);
		$firstRecorded = new SqlExpression("CASE WHEN {$current} IS NULL THEN {$date} ELSE {$current} END");
		foreach (array_chunk($pairs, 200) as $chunk)
		{
			$rows = array_map(
				static fn(array $pair): array => [
					'USER_ID' => $pair[1],
					'CATALOG_ITEM_ID' => $pair[0],
					'FIRST_AVAILABLE_AT' => $occurredAt,
				],
				$chunk,
			);
			$connection->queryExecute($helper->prepareMergeValues(
				$tableName,
				['USER_ID', 'CATALOG_ITEM_ID'],
				$rows,
				['FIRST_AVAILABLE_AT' => $firstRecorded],
			));
		}
		CatalogUserTable::cleanCache();
	}

	public function newItemsQuery(int $userId, DateTime $now): Query
	{
		$since = DateTime::createFromTimestamp($now->getTimestamp() - 30 * 86400);
		$hidden = HiddenTable::query()->setSelect(['CATALOG_ITEM_ID'])->where('USER_ID', $userId);
		$query = CatalogUserTable::query()
			->setSelect(['CATALOG_ITEM_ID'])
			->registerRuntimeField(new Reference('ITEM', CatalogItemTable::class,
				Join::on('this.CATALOG_ITEM_ID', 'ref.ID'), ['join_type' => 'INNER']))
			->where('USER_ID', $userId)
			->where('FIRST_AVAILABLE_AT', '>=', $since)
			->where('FIRST_AVAILABLE_AT', '<=', $now)
			->where('ITEM.TYPE', 'application')
			->whereNot('ITEM.OWNER_ID', $userId)
			->whereNull('ITEM.DEACTIVATED_AT')
			->whereNotIn('CATALOG_ITEM_ID', $hidden)
		;

		return $query->where($this->aliveCondition($query, 'CATALOG_ITEM_ID', 'ITEM.CREATED_AT', $now));
	}

	/**
	 * An item is alive when anyone opened it within 90 days or it was created within them:
	 * an item is never opened before it is created, so a recent creation covers its own openings.
	 */
	public function aliveCondition(
		Query $query,
		string $itemIdColumn,
		string $createdAtField,
		DateTime $now,
	): ConditionTree
	{
		$aliveSince = DateTime::createFromTimestamp($now->getTimestamp() - 90 * 86400);
		// Correlated EXISTS keeps item-scoped probes; ORM subqueries cannot reference the outer item.
		$helper = Application::getConnection()->getSqlHelper();
		$opened = $helper->quote('OPENED');
		$recentlyOpened = new SqlExpression('SELECT 1 FROM ' . $helper->quote(LastOpenedTable::getTableName())
			. ' ' . $opened . ' WHERE ' . $opened . '.' . $helper->quote('CATALOG_ITEM_ID')
			. ' = ' . $helper->quote($query->getInitAlias()) . '.' . $helper->quote($itemIdColumn)
			. ' AND ' . $opened . '.' . $helper->quote('OPENED_AT')
			. ' > ' . $helper->convertToDbDateTime($aliveSince));

		return Query::filter()
			->logic('or')
			->whereExists($recentlyOpened)
			->where($createdAtField, '>', $aliveSince)
		;
	}
}
