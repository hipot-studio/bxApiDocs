<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker\External;

final class GoogleProxyOAuth extends \CSocServGoogleProxyOAuth
{
	public function AuthorizeUser($socservUserFields, $bSave = false)
	{
		foreach (GetModuleEvents('socialservices', 'OnBeforeSocServUserAuthorize', true) as $event)
		{
			$errorCode = SOCSERV_AUTHORISATION_ERROR;
			if (ExecuteModuleEventEx($event, [$this, &$socservUserFields, &$errorCode]) === false)
			{
				return $errorCode;
			}
		}

		return parent::AuthorizeUser($socservUserFields, $bSave);
	}
}
