<?php

namespace Bitrix\Mail\Helper;

use Bitrix\Main\Mail\Sender;
use Bitrix\Main\Mail\Smtp\AuthCheckResult;

final class SmtpAdminCapability
{
	public static function isAvailable(): bool
	{
		$methods = [
			Sender\AdministrativeProvider::class => ['iterate', 'getById', 'getLinkedToMailboxes'],
			Sender\AdministrativeEditor::class => ['getForm', 'save'],
			Sender\AdministrativeDeleter::class => ['delete'],
			Sender\AuthStateProvider::class => ['getBySenderIds'],
			Sender\AuthStateService::class => ['captureNativeSaveBaseline', 'recordNativeSave'],
		];
		foreach ($methods as $class => $requiredMethods)
		{
			foreach ($requiredMethods as $method)
			{
				if (!method_exists($class, $method))
				{
					return false;
				}
			}
		}

		return enum_exists(AuthCheckResult::class);
	}
}
