<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main;
use Bitrix\Rest\Public\Command\Integration\Component\IntegrationComponent;

class DeleteIntegrationComponentsCommand extends Main\Command\AbstractCommand
{
	/**
	 * @param IntegrationComponent[] $components
	 */
	public function __construct(
		public readonly int $integrationId,
		public readonly array $components,
		public readonly ?int $userId = null,
	)
	{
		foreach ($components as $component)
		{
			if (!$component instanceof IntegrationComponent)
			{
				throw new Main\ArgumentTypeException('components', IntegrationComponent::class);
			}
		}
	}

	protected function execute(): IntegrationResult
	{
		return (new DeleteIntegrationComponentsCommandHandler())($this);
	}
}
