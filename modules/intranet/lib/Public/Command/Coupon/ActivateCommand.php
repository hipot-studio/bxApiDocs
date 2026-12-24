<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\Coupon;

use Bitrix\Intranet\Internal\Access\UpdaterCouponAccess;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class ActivateCommand extends AbstractCommand
{
	public readonly string $coupon;

	public function __construct(string $coupon)
	{
		$this->coupon = trim($coupon);
	}

	protected function beforeRun(): ?Result
	{
		if (!(new UpdaterCouponAccess())->canActivate())
		{
			return (new Result())->addError(
				new Error(Loc::getMessage('INTRANET_COUPON_ACCESS_DENIED'), 'ACCESS_DENIED'),
			);
		}

		if ($this->coupon === '')
		{
			return (new Result())->addError(
				new Error(Loc::getMessage('INTRANET_COUPON_EMPTY'), 'COUPON_EMPTY'),
			);
		}

		return null;
	}

	protected function execute(): Result
	{
		return (new ActivateHandler())($this);
	}
}
