<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Request\ProductPropertySection;

use Bitrix\Main\Validation\Rule\Min;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * The row is addressed by the pair (propertyId, sectionId).
 *
 * The stock GetRequest is not extended on purpose: its `id` is required and has nothing to point
 * at, because the table has no own identifier: its primary key is composite.
 */
class GetRequest extends Request
{
	#[PositiveNumber]
	public int $propertyId;

	/** Section 0 holds the settings of the whole iblock, the only level Engine could address. */
	#[Min(0)]
	public int $sectionId = 0;

	public ?SelectStructure $select = null;
}
