<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main;

class DeleteIntegrationCommand extends Main\Command\AbstractCommand
{
	public function __construct(
		public readonly int $integrationId,
		public readonly ?int $userId = null,
	)
	{
	}

	protected function execute(): IntegrationResult
	{
		return (new DeleteIntegrationCommandHandler())($this);
	}
}
