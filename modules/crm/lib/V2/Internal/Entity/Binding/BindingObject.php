<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Binding;

final class BindingObject
{
	public function __construct(
		public ?int $id = null,
		public int $sourceTypeId = 0,
		public string $title = '',
		public string $code = '',
		public bool $multiple = false,
		public bool $required = false,
		public ?int $parentId = null,
		public int $sort = 0,
		public ?string $parentCode = null,
	)
	{
	}
}
