<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Service\Coupon;

use Bitrix\Intranet\Internal\Integration\Bitrix24;
use Bitrix\Intranet\Public\Command\Coupon\ActivateCommand;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\ModuleManager;

class ActivationCommandFactory
{
	public function create(string $coupon): ?AbstractCommand
	{
		if (!ModuleManager::isModuleInstalled('bitrix24'))
		{
			return new ActivateCommand($coupon);
		}

		$cloud = new Bitrix24\License\Coupon();

		return $cloud->isAvailable() ? $cloud->createActivationCommand($coupon) : null;
	}
}
