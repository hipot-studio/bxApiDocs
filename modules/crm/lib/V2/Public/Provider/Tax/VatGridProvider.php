<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\Tax;

use Bitrix\Catalog\VatTable;

final class VatGridProvider
{
	public function getCount(): int
	{
		return VatTable::getCount();
	}

	public function getPage(array $order, int $limit, int $offset): array
	{
		$query = VatTable::query()
			->setSelect(['ID', 'NAME', 'RATE', 'ACTIVE', 'SORT', 'EXCLUDE_VAT'])
			->setOrder($order)
			->setLimit($limit)
			->setOffset($offset)
		;

		return $query->exec()->fetchAll();
	}
}
