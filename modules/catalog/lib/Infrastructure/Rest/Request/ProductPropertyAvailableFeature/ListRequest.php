<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Request\ProductPropertyAvailableFeature;

use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Rest\V3\Interaction\Request\ListRequest as BaseListRequest;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;

/**
 * The reference book is always read for a single property, so `propertyId` is required.
 *
 * The requirement is checked by the controller, not by #[FilterRequired]: the attribute reads the
 * filter through FilterStructure::getSimpleFilterConditions(), which indexes an array by the left
 * operand and so fails with an illegal offset on a filter whose left operand is an expression -
 * a shape the transport itself accepts.
 */
class ListRequest extends BaseListRequest
{
	#[NotEmpty]
	public ?FilterStructure $filter = null;
}
