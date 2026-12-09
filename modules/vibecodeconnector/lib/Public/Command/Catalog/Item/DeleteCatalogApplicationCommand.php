<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item;

use Bitrix\Main;
use Bitrix\Main\Validation\Rule;

final class DeleteCatalogApplicationCommand extends Main\Command\AbstractCommand
{
	public function __construct(
		#[Rule\PositiveNumber]
		public readonly int $userId,
		public readonly bool $isAdmin,
		#[Rule\PositiveNumber]
		public readonly int $catalogItemId,
	)
	{
	}

	protected function execute(): Main\Result
	{
		return (new DeleteCatalogApplicationCommandHandler())($this);
	}
}
