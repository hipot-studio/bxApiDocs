<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main;
use Bitrix\Rest\Public\Command\Integration\Component\IntegrationComponent;

class CreateIntegrationCommand extends Main\Command\AbstractCommand
{
	/**
	 * @param IntegrationComponent[] $components
	 */
	public function __construct(
		public readonly string $elementCode,
		public readonly array $components,
		public readonly ?string $title = null,
		public readonly ?array $scope = null,
		public readonly ?array $query = null,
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
		return (new CreateIntegrationCommandHandler())($this);
	}
}
