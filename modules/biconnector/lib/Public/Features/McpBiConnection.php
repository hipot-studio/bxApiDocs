<?php

namespace Bitrix\BIConnector\Public\Features;

use Bitrix\BIConnector\Configuration;
use Bitrix\Main\Config\Feature\AbstractFlag;

final class McpBiConnection extends AbstractFlag
{
	public function getRequirements(): array
	{
		return [static fn(): bool => Configuration\Feature::isAiAvailable()];
	}

	public function enabledByDefault(): bool
	{
		return Configuration\Feature::checkFeatureOption(Configuration\Feature::MCP_BI_CONNECTION);
	}
}
