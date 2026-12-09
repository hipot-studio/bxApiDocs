<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete;

final readonly class CatalogApplicationDeleteDecision
{
	public function __construct(
		public CatalogApplicationDeleteGroup $group,
		public bool $removeCard,
		public ?bool $keysRevoked = null,
		public ?string $vibecodeCode = null,
	)
	{
	}
}
