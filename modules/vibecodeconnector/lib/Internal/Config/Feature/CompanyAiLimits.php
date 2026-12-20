<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Config\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsSwitchService;

final class CompanyAiLimits extends AbstractFlag
{
	protected function onEnable(): void
	{
		ServiceLocator::getInstance()->get(AiLimitsSwitchService::class)->setCompany(true);
	}

	protected function onDisable(): void
	{
		ServiceLocator::getInstance()->get(AiLimitsSwitchService::class)->setCompany(false);
	}
}
