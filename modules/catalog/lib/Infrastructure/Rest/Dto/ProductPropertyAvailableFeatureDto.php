<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto;

use Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping\ProductPropertyAvailableFeatureMapper;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Feature that may be assigned to a product property, for
 * catalog.product.property.feature.available.list.
 *
 * A reference book built by the iblock domain from the property description, not a stored entity:
 * it carries neither the row id nor the current state, so it is read-only and has no ORM columns.
 */
#[MappedBy(ProductPropertyAvailableFeatureMapper::class)]
class ProductPropertyAvailableFeatureDto extends Dto
{
	/**
	 * The property the book is built for: addressing only, never mapped, so it stays uninitialized
	 * and out of the response. The transport validates a filter field against this Dto, so the
	 * required `filter.propertyId` has to be declared here.
	 */
	#[Filterable]
	public ?int $propertyId;

	public ?string $moduleId;

	public ?string $featureId;

	public ?string $featureName;
}
