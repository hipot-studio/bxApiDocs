<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\Coupon;

use Bitrix\Intranet\Internal\Integration\Main\UpdaterCouponActivator;
use Bitrix\Main\Result;

class ActivateHandler
{
	public function __construct(private readonly UpdaterCouponActivator $activator = new UpdaterCouponActivator())
	{
	}

	public function __invoke(ActivateCommand $command): Result
	{
		return $this->activator->activate($command->coupon);
	}
}
