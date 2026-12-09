<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Repository\Catalog;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\UserTable;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\LastOpenedTable;

final class LastOpenedRepository
{
	private const USAGE_WINDOW_SECONDS = 30 * 86400;

	public function recordOpen(int $userId, int $catalogItemId): void
	{
		$result = LastOpenedTable::addMerge([
			'USER_ID' => $userId,
			'CATALOG_ITEM_ID' => $catalogItemId,
			'OPENED_AT' => new DateTime(),
		]);
		if (!$result->isSuccess())
		{
			throw new PersistenceException(implode('; ', $result->getErrorMessages()));
		}
	}

	/**
	 * Usage of the given items for flat pages; shelves read the same figure from their own query.
	 *
	 * @param int[] $catalogItemIds
	 * @return array<int, int> usage count by item ID
	 */
	public function getUsage(array $catalogItemIds, DateTime $now): array
	{
		$itemIds = array_values(array_unique(array_map('intval', $catalogItemIds)));
		$result = array_fill_keys($itemIds, 0);
		foreach (array_chunk($itemIds, 1000) as $chunk)
		{
			$rows = $this->usageOpensQuery($now)
				->setSelect(['CATALOG_ITEM_ID', $this->usageCountField('USAGE_COUNT')])
				->whereIn('CATALOG_ITEM_ID', $chunk)
				->setGroup(['CATALOG_ITEM_ID'])
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$result[(int)$row['CATALOG_ITEM_ID']] = (int)$row['USAGE_COUNT'];
			}
		}

		return $result;
	}

	/**
	 * Openings that count as usage: by active users within the usage window.
	 * Usage is the number of distinct users among them, see {@see self::usageCountField()}.
	 */
	public function usageOpensQuery(DateTime $now): Query
	{
		return LastOpenedTable::query()
			->registerRuntimeField(new Reference(
				'OPENED_BY',
				UserTable::class,
				['=this.USER_ID' => 'ref.ID'],
				['join_type' => Join::TYPE_INNER],
			))
			->where('OPENED_AT', '>=', DateTime::createFromTimestamp($now->getTimestamp() - self::USAGE_WINDOW_SECONDS))
			->where('OPENED_BY.ACTIVE', 'Y')
		;
	}

	public function usageCountField(string $name): ExpressionField
	{
		return new ExpressionField($name, 'COUNT(DISTINCT %s)', ['USER_ID'], ['data_type' => 'integer']);
	}

	public function deleteAllForCatalogItem(int $catalogItemId): void
	{
		LastOpenedTable::deleteByFilter(['=CATALOG_ITEM_ID' => $catalogItemId]);
	}

}
