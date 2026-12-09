<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto;

use Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping\ProductPropertySectionMapper;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Smart filter settings of a product property for catalog.product.property.section.*.
 *
 * The row has no own id: it is addressed by the pair (propertyId, sectionId), where section 0
 * carries the settings of the whole iblock. Both are part of the address and are therefore not
 * editable; `iblockId` is always taken from the property, so it is read-only as well.
 */
#[MappedBy(ProductPropertySectionMapper::class)]
class ProductPropertySectionDto extends Dto
{
	#[Filterable, Sortable]
	public ?int $propertyId;

	#[Filterable, Sortable]
	public ?int $sectionId;

	#[Filterable, Sortable]
	public ?int $iblockId;

	/** Engine returned true/null on reads and true/false on writes; here the flag is boolean both ways. */
	#[Editable(['set'])]
	#[Filterable]
	public ?bool $smartFilter;

	#[Editable(['set'])]
	#[Filterable]
	public ?string $displayType;

	#[Editable(['set'])]
	#[Filterable]
	public ?bool $displayExpanded;

	#[Editable(['set'])]
	public ?string $filterHint;
}
