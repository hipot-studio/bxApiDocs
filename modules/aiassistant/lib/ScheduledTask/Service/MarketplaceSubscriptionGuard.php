<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\Main\Loader;
use Bitrix\Rest\Marketplace\Client;

/**
 * Pre-run Marketplace subscription check for scheduled tasks.
 * Portals without Marketplace subscription mechanics (Box) are not gated here.
 */
class MarketplaceSubscriptionGuard
{
	public function isSubscriptionActive(): bool
	{
		if (!$this->hasSubscriptionMechanics())
		{
			return true;
		}

		return $this->isSubscriptionAvailable();
	}

	protected function hasSubscriptionMechanics(): bool
	{
		return Loader::includeModule('rest') && Client::isSubscriptionAccess();
	}

	protected function isSubscriptionAvailable(): bool
	{
		return Client::isSubscriptionAvailable();
	}
}
