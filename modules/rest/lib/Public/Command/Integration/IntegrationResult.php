<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main;

class IntegrationResult extends Main\Result
{
	private ?int $integrationId = null;

	public function setIntegrationId(int $id): self
	{
		$this->integrationId = $id;

		return $this;
	}

	public function getIntegrationId(): ?int
	{
		return $this->integrationId;
	}
}
