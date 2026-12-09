<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto;

use Bitrix\Catalog\StoreProductTable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\OrmEntity;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Read-only by contract: stock rows are produced by the inventory domain, and no field is writable.
 */
#[OrmEntity(StoreProductTable::class)]
class StoreProductDto extends Dto
{
	#[Filterable, Sortable]
	public ?int $id;

	#[Filterable, Sortable]
	public ?int $productId;

	#[Filterable, Sortable]
	public ?int $storeId;

	#[Filterable, Sortable]
	public ?float $amount;

	#[Filterable, Sortable]
	public ?float $quantityReserved;
}
