<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

use Bitrix\Main\Loader;

final class BuyPlanStep extends Step
{
	public const CODE = 'buy_plan';

	public function getAction(): ?Action
	{
		return Action::slider('/settings/license_all.php');
	}

	public function isAlreadyDone(?int $responsibleId): bool
	{
		return Loader::includeModule('bitrix24') && \CBitrix24::isLicensePaid();
	}
}
