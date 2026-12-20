<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider\AiLimits;

use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsAvailability;

final class AiLimitsUrlProvider
{
	public function getCompanyUrl(): string
	{
		return AiLimitsAvailability::isEnabled('company') ? '/ai-limits/company/' : '';
	}

	public function getPersonalUrl(): string
	{
		return AiLimitsAvailability::isEnabled('personal') ? '/?AI_LIMITS_POPUP=Y' : '';
	}
}
