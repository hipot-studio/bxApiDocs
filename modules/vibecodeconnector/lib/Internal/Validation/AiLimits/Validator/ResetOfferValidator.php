<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Validator;

final class ResetOfferValidator
{
	public const WINDOWS = ['5h', 'day', 'week', 'month'];

	public static function isValid(mixed $windows, mixed $revision): bool
	{
		if (!is_string($revision) || trim($revision) === '' || mb_strlen($revision) > 512)
		{
			return false;
		}
		if (!is_array($windows) || !array_is_list($windows) || $windows === [])
		{
			return false;
		}

		$seen = [];
		foreach ($windows as $window)
		{
			if (!in_array($window, self::WINDOWS, true) || isset($seen[$window]))
			{
				return false;
			}
			$seen[$window] = true;
		}

		return true;
	}
}
