<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchExclusionTable;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

class ExclusionRepository
{
	private const LOOKUP_BATCH_SIZE = 500;

	public function getEntityIdsQuery(int $typeId, ?int $maxExclusionId = null): Query
	{
		$query = SearchExclusionTable::query()
			->setSelect(['ENTITY_ID'])
			->where('ENTITY_TYPE_ID', $typeId)
		;
		if ($maxExclusionId !== null)
		{
			$query->where('ID', '<=', $maxExclusionId);
		}

		return $query;
	}

	public function getMaxId(int $typeId): int
	{
		$row = SearchExclusionTable::query()
			->registerRuntimeField(new ExpressionField('MAX_ID', 'MAX(%s)', ['ID']))
			->setSelect(['MAX_ID'])
			->where('ENTITY_TYPE_ID', $typeId)
			->fetch()
		;

		return (int)($row['MAX_ID'] ?? 0);
	}

	public function remove(int $typeId, int $entityId, ?int $maxExclusionId = null): void
	{
		$filter = ['=ENTITY_TYPE_ID' => $typeId, '=ENTITY_ID' => $entityId];
		if ($maxExclusionId !== null)
		{
			$filter['<=ID'] = $maxExclusionId;
		}

		SearchExclusionTable::deleteByFilter($filter);
	}

	/** @param int[] $entityIds */
	public function removeMany(int $typeId, array $entityIds, int $maxExclusionId): void
	{
		if ($entityIds === [])
		{
			return;
		}

		SearchExclusionTable::deleteByFilter([
			'=ENTITY_TYPE_ID' => $typeId,
			'@ENTITY_ID' => array_values(array_unique($entityIds)),
			'<=ID' => $maxExclusionId,
		]);
	}

	public function contains(int $typeId, int $entityId): bool
	{
		return is_array(SearchExclusionTable::query()
			->setSelect(['ID'])
			->where('ENTITY_TYPE_ID', $typeId)
			->where('ENTITY_ID', $entityId)
			->setLimit(1)
			->fetch());
	}

	/** @param int[] $entityIds
	 * @return array<int, true> Excluded entity IDs keyed by ID.
	 */
	public function findExcluded(int $typeId, array $entityIds): array
	{
		$uniqueIds = [];
		foreach ($entityIds as $entityId)
		{
			$uniqueIds[(int)$entityId] = true;
		}
		if ($uniqueIds === [])
		{
			return [];
		}

		$excluded = [];
		foreach (array_chunk(array_keys($uniqueIds), self::LOOKUP_BATCH_SIZE) as $idBatch)
		{
			$rows = SearchExclusionTable::query()
				->setSelect(['ENTITY_ID'])
				->where('ENTITY_TYPE_ID', $typeId)
				->whereIn('ENTITY_ID', $idBatch)
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$excluded[(int)$row['ENTITY_ID']] = true;
			}
		}

		return $excluded;
	}

	public function addIfAbsent(int $authorId, int $typeId, int $entityId): void
	{
		$result = SearchExclusionTable::addInsertIgnore([
			'USER_ID' => $authorId,
			'ENTITY_TYPE_ID' => $typeId,
			'ENTITY_ID' => $entityId,
			'CREATED_AT' => new DateTime(),
		]);
		if (!$result->isSuccess())
		{
			throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
		}
	}
}
