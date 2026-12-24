<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\SystemException;

/**
 * The portal address is not configured, so a callback URL with the sender token cannot be built.
 */
final class HostNotConfiguredException extends SystemException
{
	public function __construct()
	{
		parent::__construct((string)Loc::getMessage('MESSAGESERVICE_CALLBACK_AUTH_HOST_NOT_CONFIGURED'));
	}
}
