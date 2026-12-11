<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Relation;

final readonly class ParentFieldValue
{
	/**
	 * @param string $value the formatted value; markup only when $isHtml is true
	 * @param bool $isHtml the value was rendered by Display as HTML and is safe to output as is
	 */
	public function __construct(
		public string $value,
		public bool $isHtml,
	)
	{
	}
}
