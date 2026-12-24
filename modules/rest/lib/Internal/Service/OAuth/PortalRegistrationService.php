<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\OAuth;

use Bitrix\Rest\OAuthService;

class PortalRegistrationService
{
	public function ensureRegistered(): void
	{
		if (OAuthService::getEngine()->isRegistered())
		{
			return;
		}

		OAuthService::register();
		OAuthService::getEngine()
			->getClient()
			->getApplicationList()
		;
	}
}
