<?php

namespace Bitrix\Rest\V3\Structure\Filtering\Attribute;

use Bitrix\Rest\V3\Attribute\AbstractAttribute;

#[\Attribute]
class FilterRequired extends AbstractAttribute
{
	/**
	 * @param list<string> $fields
	 * @param bool $acceptsIn a field is also named by "in" and anywhere the condition restricts the whole result
	 */
	public function __construct(public readonly array $fields, public readonly bool $acceptsIn = false)
	{
	}
}