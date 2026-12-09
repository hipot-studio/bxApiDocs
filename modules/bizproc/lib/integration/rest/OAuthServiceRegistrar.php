<?php

namespace Bitrix\Bizproc\Integration\Rest;

use Bitrix\Main\Loader;
use Bitrix\Main\SystemException;
use Bitrix\Rest;

final class OAuthServiceRegistrar
{
	public static function ensureRegistered(): bool
	{
		if (!Loader::includeModule('rest') || !Rest\Engine\Access::isAvailable())
		{
			return false;
		}

		if (!Rest\OAuthService::getEngine()->isRegistered())
		{
			try
			{
				Rest\OAuthService::register();
			}
			catch (SystemException)
			{
				return false;
			}
		}

		return Rest\OAuthService::getEngine()->isRegistered();
	}
}
