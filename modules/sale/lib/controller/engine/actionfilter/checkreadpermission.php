<?php

declare(strict_types=1);

namespace Bitrix\Sale\Controller\Engine\ActionFilter;

use Bitrix\Main;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Sale\Public\Service\ModuleAccess;

final class CheckReadPermission extends Main\Engine\ActionFilter\Base
{
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';

	public function onBeforeAction(Main\Event $event): ?Main\EventResult
	{
		if (!$this->getModuleAccess()->canRead())
		{
			$this->addError(new Main\Error('Access Denied', self::ERROR_ACCESS_DENIED));

			return new Main\EventResult(Main\EventResult::ERROR, null, null, $this);
		}

		return null;
	}

	private function getModuleAccess(): ModuleAccess
	{
		return ServiceLocator::getInstance()->get('sale.moduleAccess');
	}
}
