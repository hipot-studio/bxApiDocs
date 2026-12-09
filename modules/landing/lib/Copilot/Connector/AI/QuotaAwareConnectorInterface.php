<?php

declare(strict_types=1);

namespace Bitrix\Landing\Copilot\Connector\AI;

interface QuotaAwareConnectorInterface
{
	public function usesExternalQuota(): bool;
}
