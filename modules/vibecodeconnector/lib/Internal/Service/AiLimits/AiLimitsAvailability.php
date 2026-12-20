<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\PersonalAiLimits;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\CompanyAiLimits;

final class AiLimitsAvailability
{
	public static function isEnabled(string $scope, ?int $actorId = null): bool
	{
		$flag = match ($scope)
		{
			'personal' => PersonalAiLimits::class,
			'company' => CompanyAiLimits::class,
			default => null,
		};

		return $flag !== null && Feature::isEnabled($flag, $actorId === null ? null : new Context($actorId));
	}

	public static function isAnyEnabled(?int $actorId = null): bool
	{
		return self::isEnabled('personal', $actorId) || self::isEnabled('company', $actorId);
	}
}
