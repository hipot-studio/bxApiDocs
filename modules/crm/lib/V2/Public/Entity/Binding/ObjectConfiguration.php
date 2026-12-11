<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Entity\Binding;

use Bitrix\Crm\V2\Public\OwnerType;

final readonly class ObjectConfiguration
{
	/**
	 * Creates an object in a complete configuration snapshot.
	 *
	 * @param int|null $id
	 * @param OwnerType $source
	 * @param string $title
	 * @param string $code
	 * @param bool $multiple
	 * @param bool $required
	 * @param string|null $parentCode
	 */
	public function __construct(
		public ?int $id,
		public OwnerType $source,
		public string $title,
		public string $code,
		public bool $multiple,
		public bool $required,
		public ?string $parentCode,
	)
	{
	}
}
