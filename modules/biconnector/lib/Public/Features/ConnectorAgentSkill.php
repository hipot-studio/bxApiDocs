<?php

namespace Bitrix\BIConnector\Public\Features;

use Bitrix\BIConnector\Configuration;
use Bitrix\Main\Config\Feature\AbstractFlag;

final class ConnectorAgentSkill extends AbstractFlag
{
	public function getRequirements(): array
	{
		return [static fn(): bool => Configuration\Feature::isAiAvailable()];
	}
}
