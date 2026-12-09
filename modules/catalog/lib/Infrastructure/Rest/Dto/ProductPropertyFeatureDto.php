<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto;

use Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping\ProductPropertyFeatureMapper;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Feature of a product property for catalog.product.property.feature.*.
 *
 * A row is addressed by its own id: the triple (propertyId, moduleId, featureId) is unique in
 * storage and fixed at creation, so `update` changes the state flag only.
 */
#[MappedBy(ProductPropertyFeatureMapper::class)]
class ProductPropertyFeatureDto extends Dto
{
	#[Filterable, Sortable]
	public ?int $id;

	#[Required(['add'])]
	#[Editable(['add'])]
	#[Filterable, Sortable]
	public ?int $propertyId;

	#[Required(['add'])]
	#[Editable(['add'])]
	#[Filterable, Sortable]
	public ?string $moduleId;

	#[Required(['add'])]
	#[Editable(['add'])]
	#[Filterable, Sortable]
	public ?string $featureId;

	/** Engine stored and returned Y/N asymmetrically; here the flag is boolean both ways. */
	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?bool $isEnabled;
}
