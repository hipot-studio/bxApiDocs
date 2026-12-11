<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tax;

use Bitrix\Catalog\Model\Vat;
use Bitrix\Catalog\VatTable;
use Bitrix\Main\Result;

class VatGridBatchRepository
{
	public function countUpTo(int $maxId): int
	{
		return $maxId > 0 ? VatTable::getCount(['<=ID' => $maxId]) : 0;
	}

	public function getMaxId(): int
	{
		$row = VatTable::getList([
			'select' => ['ID'],
			'order' => ['ID' => 'DESC'],
			'limit' => 1,
		])->fetch();

		return (int)($row['ID'] ?? 0);
	}

	public function getIdsAfter(int $lastId, int $maxId, int $limit): array
	{
		if ($maxId <= $lastId || $limit <= 0)
		{
			return [];
		}

		$rows = VatTable::getList([
			'select' => ['ID'],
			'filter' => [
				'>ID' => $lastId,
				'<=ID' => $maxId,
			],
			'order' => ['ID' => 'ASC'],
			'limit' => $limit,
		]);
		$ids = [];
		while ($row = $rows->fetch())
		{
			$ids[] = (int)$row['ID'];
		}

		return $ids;
	}

	public function delete(int $id): Result
	{
		$result = Vat::delete($id);
		if ($result->isSuccess())
		{
			VatGridCache::clear();
		}

		return $result;
	}

	public function update(int $id, array $fields): Result
	{
		return (new VatGridMutationService())->updateSelectedRow($id, $fields);
	}
}
