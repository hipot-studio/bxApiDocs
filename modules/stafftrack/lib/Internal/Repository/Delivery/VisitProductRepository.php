<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Model\Delivery\VisitProductTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable;

/**
 * Products of the visits: product rows of the deal with the snapshot taken when the visit got them. A change of the
 * row in the deal does not change the snapshot.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes.
 *
 * @phpstan-type VisitProduct array{
 *     productRowId: int,
 *     productId: int,
 *     name: string,
 *     measure: ?string,
 *     quantity: float,
 * }
 */
class VisitProductRepository
{
	/**
	 * Replaces all the products of the visit with the given ones.
	 *
	 * @param list<VisitProduct> $products
	 * @throws PersistenceException
	 */
	public function replace(int $visitId, array $products): void
	{
		$this->connection()->queryExecute(
			'DELETE FROM ' . VisitProductTable::getTableName() . ' WHERE VISIT_ID = ' . $visitId,
		);

		foreach ($products as $product)
		{
			$result = VisitProductTable::add([
				'VISIT_ID' => $visitId,
				'PRODUCT_ROW_ID' => $product['productRowId'],
				'PRODUCT_ID' => $product['productId'],
				'PRODUCT_NAME' => $product['name'],
				'MEASURE_NAME' => $product['measure'],
				'QUANTITY' => $product['quantity'],
			]);

			if (!$result->isSuccess())
			{
				throw new PersistenceException(
					'Cannot add the product row ' . $product['productRowId'] . ' to the visit ' . $visitId
					. ': ' . implode('; ', $result->getErrorMessages()),
					errors: $result->getErrors(),
				);
			}
		}
	}

	/**
	 * @param list<int> $visitIds
	 * @return array<int, list<VisitProduct>> visit identifier => products by identifier
	 */
	public function listByVisits(array $visitIds): array
	{
		$visitIds = array_values(array_unique(array_map('intval', $visitIds)));
		if ($visitIds === [])
		{
			return [];
		}

		$rows = VisitProductTable::query()
			->setSelect(['VISIT_ID', 'PRODUCT_ROW_ID', 'PRODUCT_ID', 'PRODUCT_NAME', 'MEASURE_NAME', 'QUANTITY'])
			->whereIn('VISIT_ID', $visitIds)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		$byVisits = [];
		foreach ($rows as $row)
		{
			$byVisits[(int)$row['VISIT_ID']][] = [
				'productRowId' => (int)$row['PRODUCT_ROW_ID'],
				'productId' => (int)$row['PRODUCT_ID'],
				'name' => (string)$row['PRODUCT_NAME'],
				'measure' => $row['MEASURE_NAME'] === null ? null : (string)$row['MEASURE_NAME'],
				'quantity' => (float)$row['QUANTITY'],
			];
		}

		return $byVisits;
	}

	/**
	 * The active visits of the deal by its product rows.
	 *
	 * @return array<int, list<array{visitId: int, date: Date}>> product row identifier => visits by identifier
	 */
	public function listByDeal(int $dealId): array
	{
		$rows = VisitProductTable::query()
			->registerRuntimeField(
				new Reference(
					'VISIT',
					VisitTable::class,
					Join::on('this.VISIT_ID', 'ref.ID'),
					['join_type' => Join::TYPE_INNER],
				),
			)
			->setSelect(['PRODUCT_ROW_ID', 'VISIT_ID', 'VISIT_DATE' => 'VISIT.VISIT_DATE'])
			->where('VISIT.DEAL_ID', $dealId)
			->where('VISIT.STATE', VisitRepository::STATE_ACTIVE)
			->setOrder(['VISIT_ID' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;

		$byRows = [];
		foreach ($rows as $row)
		{
			$byRows[(int)$row['PRODUCT_ROW_ID']][] = [
				'visitId' => (int)$row['VISIT_ID'],
				'date' => $row['VISIT_DATE'],
			];
		}

		return $byRows;
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
