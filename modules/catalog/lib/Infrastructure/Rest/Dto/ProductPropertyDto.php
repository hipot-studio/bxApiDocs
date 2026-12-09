<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto;

use Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping\ProductPropertyMapper;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Product property of a catalog iblock for catalog.product.property.*.
 *
 * Writes go through CIBlockProperty, userTypeSettings lives in the serialized column and controlId
 * is computed, so mapping stays in ProductPropertyMapper instead of the ORM path.
 */
#[MappedBy(ProductPropertyMapper::class)]
class ProductPropertyDto extends Dto
{
	#[Filterable, Sortable]
	public ?int $id;

	#[Filterable, Sortable]
	public ?DateTime $timestampX;

	/** Immutable after creation: Engine allowed update to move a property to another iblock. */
	#[Required(['add'])]
	#[Editable(['add'])]
	#[Filterable, Sortable]
	public ?int $iblockId;

	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $name;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?bool $active;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?int $sort;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $code;

	#[Editable(['add', 'update'])]
	public ?string $defaultValue;

	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $propertyType;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?string $userType;

	#[Editable(['add', 'update'])]
	public ?array $userTypeSettings;

	#[Editable(['add', 'update'])]
	public ?int $rowCount;

	#[Editable(['add', 'update'])]
	public ?int $colCount;

	#[Editable(['add', 'update'])]
	public ?string $listType;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?bool $multiple;

	#[Editable(['add', 'update'])]
	public ?int $multipleCnt;

	#[Editable(['add', 'update'])]
	#[Filterable, Sortable]
	public ?string $xmlId;

	#[Editable(['add', 'update'])]
	public ?string $fileType;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?int $linkIblockId;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?bool $withDescription;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?bool $searchable;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?bool $filtrable;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?bool $isRequired;

	#[Editable(['add', 'update'])]
	public ?string $hint;

	/** Computed control name used by iblock forms: PROPERTY_<id>. */
	public ?string $controlId;
}
