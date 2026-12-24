<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Provider;

use Bitrix\Intranet\Internal\Access\UpdaterCouponAccess;
use Bitrix\Intranet\Internal\Integration\Bitrix24;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;

class CouponOptionsProvider
{
	/** @return array{allowed: bool, marketName: string}|null */
	public function getOptions(): ?array
	{
		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			$cloud = new Bitrix24\License\Coupon();

			return $cloud->isAvailable() ? $cloud->getOptions() : null;
		}

		return [
			'allowed' => (new UpdaterCouponAccess())->canActivate(),
			'marketName' => (string)(Application::getInstance()->getLicense()->getRegion() === 'ru'
				? Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_MARKET_TEXT_MSGVER_1')
				: Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_MARKET_TEXT')),
		];
	}
}
