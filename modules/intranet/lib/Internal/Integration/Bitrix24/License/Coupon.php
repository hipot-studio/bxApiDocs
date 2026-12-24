<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Bitrix24\License;

use Bitrix\Bitrix24\Public\Command\Coupon\ActivateCommand;
use Bitrix\Bitrix24\Public\Provider\CouponOptionsProvider;
use Bitrix\Main\Loader;

class Coupon
{
	public function isAvailable(): bool
	{
		return Loader::includeModule('bitrix24') && class_exists(CouponOptionsProvider::class);
	}

	public function createActivationCommand(string $coupon): ActivateCommand
	{
		return new ActivateCommand($coupon);
	}

	/** @return array{allowed: bool, marketName: string} */
	public function getOptions(): array
	{
		return (new CouponOptionsProvider())->getOptions();
	}
}
