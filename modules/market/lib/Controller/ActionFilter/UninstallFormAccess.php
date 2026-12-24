<?php

declare(strict_types=1);

namespace Bitrix\Market\Controller\ActionFilter;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Market\Application\InstalledListAccess;
use Bitrix\Market\Internal\Config\Feature\UninstallFormFlag;

final class UninstallFormAccess extends Base
{
	public function onBeforeAction(Event $event): ?EventResult
	{
		$errorCode = match (true) {
			!InstalledListAccess::isAdmin() => 'ACCESS_DENIED',
			!Feature::isEnabled(UninstallFormFlag::class) => 'MARKET_UNINSTALL_FORM_DISABLED',
			default => null,
		};

		if ($errorCode === null)
		{
			return null;
		}

		$this->addError(new Error('', $errorCode));

		return new EventResult(EventResult::ERROR, null, null, $this);
	}
}
