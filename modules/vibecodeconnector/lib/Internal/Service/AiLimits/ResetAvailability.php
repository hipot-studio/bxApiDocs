<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Validator\ResetOfferValidator;

final class ResetAvailability
{
	public function canReset(string $availability, ?array $reset): bool
	{
		$offer = $reset['offer'] ?? null;
		if ($availability !== 'fresh' || ($reset['available'] ?? false) !== true
			|| !array_key_exists('reason', $reset) || $reset['reason'] !== null || !is_array($offer))
		{
			return false;
		}
		if (!ResetOfferValidator::isValid($offer['resetWindows'] ?? null, $offer['revision'] ?? null))
		{
			return false;
		}

		$now = new DateTime();
		try
		{
			foreach ([$reset['validUntil'] ?? null, $offer['expiresAt'] ?? null] as $until)
			{
				if ($until !== null && (($date = PlatformDate::parse($until)) === null
					|| PlatformDate::compare($date, $now) <= 0))
				{
					return false;
				}
			}
		}
		catch (\Throwable)
		{
			return false;
		}

		return true;
	}
}
