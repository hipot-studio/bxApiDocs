<?php

namespace Bitrix\UI\DataGrid;

/**
 * A field of the page filter a click on a cell value narrows the list by, and the shape
 * the value takes there.
 */
final class FieldFilter
{
	/**
	 * @param string $field the id of the field in the page filter
	 * @param string|null $prefix put before the id of an entity value, such as the type code of a multi-type selector
	 */
	public function __construct(
		public readonly string $field,
		public readonly FilterFormat $format,
		public readonly ?string $prefix = null,
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'field' => $this->field,
			'format' => $this->format->value,
		];

		if ($this->prefix !== null && $this->prefix !== '')
		{
			$result['prefix'] = $this->prefix;
		}

		return $result;
	}
}
