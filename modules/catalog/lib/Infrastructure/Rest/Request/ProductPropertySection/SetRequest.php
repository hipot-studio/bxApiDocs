<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Request\ProductPropertySection;

use Bitrix\Main\Validation\Rule\Min;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\FieldsStructure;

/**
 * Upsert of the settings addressed by the pair (propertyId, sectionId).
 *
 * The address is carried by the request itself, not by `fields`: the same pair is used to read the
 * written row back.
 */
class SetRequest extends Request
{
	#[PositiveNumber]
	public int $propertyId;

	/** Section 0 holds the settings of the whole iblock, the only level Engine could address. */
	#[Min(0)]
	public int $sectionId = 0;

	public FieldsStructure $fields;
}
