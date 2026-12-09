<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto;

use Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping\ProductPropertyEnumMapper;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * List value of a product property for catalog.product.property.enum.*.
 *
 * Writes go through PropertyEnumerationTable, whose primary is the ID + PROPERTY_ID pair, so
 * mapping stays in ProductPropertyEnumMapper instead of the ORM path.
 */
#[MappedBy(ProductPropertyEnumMapper::class)]
class ProductPropertyEnumDto extends Dto
{
	#[Filterable, Sortable]
	public ?int $id;

	/** Immutable after creation: Engine silently ignored an attempt to move a value. */
	#[Required(['add'])]
	#[Editable(['add'])]
	#[Filterable, Sortable]
	public ?int $propertyId;

	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $value;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?bool $def;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?int $sort;

	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $xmlId;
}
