<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\Event;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

final class SendCatalogItemEventCommand extends AbstractCommand
{
	public function __construct(
		public readonly string $issuer,
		public readonly int $catalogItemId,
		public readonly string $idempotencyKey,
		public readonly string $data,
	)
	{
	}

	protected function execute(): Result
	{
		return (new SendCatalogItemEventCommandHandler())($this);
	}
}
