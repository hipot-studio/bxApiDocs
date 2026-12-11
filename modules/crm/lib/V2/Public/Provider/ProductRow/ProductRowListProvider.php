<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\ProductRow;

use Bitrix\Crm\V2\Internal\Access\ProductRow\ProductRowListAccess;
use Bitrix\Crm\V2\Internal\Service\ProductRow\Read\ProductRowListReader;
use Bitrix\Crm\V2\Public\Provider\ProductRow\Param\ProductRowListFilter;
use Bitrix\Crm\V2\Public\Provider\ProductRow\Param\ProductRowListSort;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Provider\Params\PagerInterface;

final class ProductRowListProvider
{
	private ?ProductRowListReader $reader = null;

	public function __construct(private readonly int $userId)
	{
	}

	public function getList(
		?ProductRowListFilter $filter = null,
		?ProductRowListSort $sort = null,
		?PagerInterface $pager = null,
	): ProductRowListResult
	{
		if (!(new ProductRowListAccess())->canRead($this->userId))
		{
			return ProductRowListResult::accessDenied();
		}

		$limit = $pager?->getLimit() ?? 50;
		$offset = $pager?->getOffset() ?? 0;
		if ($limit <= 0 || $offset < 0)
		{
			throw new ArgumentException('Invalid product row pagination.', 'pager');
		}
		$this->reader ??= new ProductRowListReader();

		return new ProductRowListResult($this->reader->findAll(
			$filter ?? new ProductRowListFilter(),
			$sort ?? new ProductRowListSort(),
			new Pager(min($limit, 1000), $offset),
		));
	}
}
